/// <reference types="cypress" />

import { saveEditorRoles } from "../../support/user-access";

/**
 * Email Log (#10601): an administrator finds a failed send and why it failed, follows the
 * queue, narrows the table by type and sender, and deletes the queue (#10356).
 */

const tag = `crm-10601-admin-${Date.now()}`;

const CHAOS_OFF = {
    Sender: { ErrorCode: 451, Probability: 0 },
    Recipient: { ErrorCode: 451, Probability: 0 },
    Authentication: { ErrorCode: 535, Probability: 0 },
};

const setChaos = (triggers = {}) =>
    cy
        .request({ method: "PUT", url: `${Cypress.mailpitUrl()}/api/v1/chaos`, body: { ...CHAOS_OFF, ...triggers } })
        .its("status")
        .should("eq", 200);

before(() => {
    setChaos({ Recipient: { ErrorCode: 550, Probability: 100 } });
    cy.makePrivateAdminAPICall("POST", "/api/email/send", { personIds: [2], subject: `${tag} failed`, body: "Log" }, 200)
        .then((resp) => cy.makePrivateAdminAPICall("POST", `/api/email/batches/${resp.body.batch}/send`, null, 200))
        .its("body.failed")
        .should("eq", 1);
    setChaos();
    cy.makePrivateUserAPICall("POST", "/api/email/send", { familyIds: [23], subject: `${tag} queued`, body: "Log" }, 200);
});

after(() => {
    setChaos();
    cy.makePrivateAdminAPICall("DELETE", "/admin/api/email/queue", null, 200);
});

describe("Administrator works through the email log", () => {
    beforeEach(() => {
        cy.setupAdminSession();
        // The page footer runs the timer jobs; keep it from sending the queued rows.
        cy.intercept("POST", "**/api/background/timerjobs", { statusCode: 200, body: { ran: false } });
        cy.intercept("GET", "**/api/email/log?*").as("log");
    });

    it("opens the failed sends from the badge and reads why one failed", () => {
        cy.visit("/admin/email/log");
        cy.wait("@log");
        cy.get("[data-email-failed-badge]").click();
        cy.wait("@log").its("request.url").should("include", "status=failed");
        cy.location("search").should("eq", "?status=failed");
        cy.get("#email-log-status").should("have.value", "failed");
        cy.get("#email-log-table tbody tr").each(($row) => expect($row).to.have.attr("data-email-status", "failed"));

        cy.get("#email-log-card .dt-search input").type(tag);
        cy.get("#email-log-table tbody tr").should("have.length", 1);
        cy.contains("#email-log-table tbody tr", `${tag} failed`).within(() => {
            cy.get("[data-email-failure-error]").should("contain.text", "recipients failed");
            cy.get("[data-email-recipient-link]")
                .should("have.text", "Mathew Campbell")
                .and("have.attr", "href")
                .and("match", /\/people\/view\/2$/);
            cy.get(".email-history-open").click();
        });
        cy.get("#email-history-modal").should("be.visible");
        cy.get("#email-history-modal [data-field='status']").should("contain.text", "recipients failed");

        cy.reload();
        cy.get("#email-log-status").should("have.value", "failed");
        cy.get("#email-log-card .dt-search input").should("have.value", tag);
        cy.contains("#email-log-table tbody tr", `${tag} failed`).should("be.visible");
    });

    it("follows the queue from its badge and narrows it by sender and type", () => {
        cy.visit("/admin/email/log");
        cy.wait("@log");
        cy.get("#email-queued-count").click();
        cy.wait("@log");
        cy.get("#email-log-status").should("have.value", "queued");
        cy.contains("#email-log-table tbody tr", `${tag} queued`)
            .should("have.attr", "data-email-status", "queued")
            .within(() => {
                cy.get("[data-email-recipient-link]")
                    .should("have.text", "Turner")
                    .and("have.attr", "href")
                    .and("match", /\/people\/family\/23$/);
                cy.contains("td", "Tony Campbell");
            });

        cy.get("#email-log-sent-by").select("Tony Campbell");
        cy.wait("@log").then(({ response }) => {
            expect(response.body.rows.length).to.be.at.least(1);
            for (const row of response.body.rows) expect(row).to.include({ sentByUserId: 3, status: "queued" });
        });
        cy.contains("#email-log-table tbody tr", `${tag} queued`).should("be.visible");

        cy.get("#email-log-kind").select("Birthday greeting");
        cy.wait("@log").its("response.body.total").should("eq", 0);
        cy.get("#email-log-table tbody").should("not.contain.text", `${tag} queued`);
        cy.location("search").should("include", "status=queued").and("include", "kind=birthday").and("include", "sentBy=3");
    });

    it("opens the linked entry from ?id=, as the import blocker links do (#14726)", () => {
        cy.makePrivateAdminAPICall("GET", `/api/email/log?q=${encodeURIComponent(`${tag} queued`)}`, null, 200).then(({ body }) => {
            const entry = body.rows.find((row) => row.subject === `${tag} queued`);
            expect(entry, "queued entry").to.exist;
            cy.visit(`/admin/email/log?id=${entry.id}`);
            cy.get("#email-history-modal").should("be.visible");
            cy.get("#email-history-modal-title").should("have.text", `${tag} queued`);
            cy.get("#email-history-modal [data-field='status']").should("contain.text", "Queued");
            // The table keeps the linked entry in the address, so a reload opens it again.
            cy.wait("@log");
            cy.location("search").should("include", `id=${entry.id}`);
            cy.reload();
            cy.get("#email-history-modal").should("be.visible");
            cy.get("#email-history-modal-title").should("have.text", `${tag} queued`);
        });

        // Without a numeric id the page opens as usual, with no modal.
        cy.visit("/admin/email/log?id=abc");
        cy.wait("@log");
        cy.get("#email-log-table tbody tr").should("have.length.at.least", 1);
        cy.get("#email-history-modal").should("not.be.visible");
    });

    it("Delete Queue deletes the queued messages after a confirmation that names the count", () => {
        const subject = `Delete crm-10356-${Date.now()}`;
        cy.request("POST", "/api/email/send", { personIds: [2], subject, body: "Never sent" })
            .its("body.counts.queued")
            .should("eq", 1);

        cy.visit("/admin/email/log");
        cy.contains("#email-log-table tbody tr", subject).should("have.attr", "data-email-status", "queued");
        cy.get("#email-delete-queue")
            .should("be.visible")
            .invoke("attr", "data-queued-count")
            .then((count) => {
                cy.intercept("DELETE", "**/admin/api/email/queue").as("deleteQueue");
                cy.get("#email-delete-queue").click();
                cy.get(".bootbox.modal")
                    .should("be.visible")
                    .and("contain.text", `Delete every queued message? They will not be sent. Queued messages: ${count}`);
                cy.get(".bootbox.modal .bootbox-accept").click();
                cy.wait("@deleteQueue").its("response.body.deleted").should("eq", Number(count));
            });

        cy.get("#email-delete-queue").should("not.exist");
        cy.get("#email-queued-count").should("not.exist");
        cy.get("#email-log-card .dt-search input").type(subject);
        cy.get("#email-log-table tbody .dt-empty").should("be.visible");
    });

    it("lets system.admin delete the email queue from /admin/email without opening the all-sender log (#14325)", () => {
        const subject = `AdminSettingsQueue-${Date.now()}`;
        cy.request("POST", "/api/email/send", {
            personIds: [2],
            subject,
            body: "Queued from /admin/email test.",
        })
            .its("body.counts.queued")
            .should("eq", 1);

        cy.visit("/admin/email");
        cy.get("#email-log-table").should("not.exist");
        cy.get("#email-delete-queue")
            .should("be.visible")
            .invoke("attr", "data-queued-count")
            .then((count) => {
                cy.intercept("DELETE", "**/admin/api/email/queue").as("deleteQueueFromSettings");
                cy.get("#email-delete-queue").click();
                cy.get(".bootbox.modal")
                    .should("be.visible")
                    .and("contain.text", `Delete every queued message? They will not be sent. Queued messages: ${count}`);
                cy.get(".bootbox.modal .bootbox-accept").click();
                cy.wait("@deleteQueueFromSettings").its("response.body.deleted").should("eq", Number(count));
            });

        cy.get("#email-delete-queue").should("not.exist");
    });
});

describe("A role with only Email: Log", () => {
    const staff = "zero-permission-staff";
    const staffId = 901;
    const role = "Cy email log role";
    const log = `/api/email/log?q=${encodeURIComponent(`${tag} failed`)}`;

    const submitForm = (page, action, fields) =>
        cy.request(page).then(({ body }) => {
            const token = Cypress.$(new DOMParser().parseFromString(body, "text/html")).find("#roleEditorForm input[name=csrf_token]").val();
            cy.request({
                method: "POST",
                url: action,
                headers: { "Content-Type": "application/x-www-form-urlencoded" },
                body: new URLSearchParams([["csrf_token", token], ...fields]).toString(),
                followRedirect: false,
            })
                .its("status")
                .should("eq", 302);
        });
    const roleKeys = () => {
        cy.setupAdminSession({ forceLogin: true });
        return cy.request("/admin/system/roles").then(({ body }) =>
            Cypress.$(new DOMParser().parseFromString(body, "text/html"))
                .find('[data-cy="role"]')
                .filter((_, card) => card.textContent.includes(role))
                .map((_, card) => card.dataset.role)
                .get(),
        );
    };
    const removeRole = () => {
        saveEditorRoles(staffId, []);
        roleKeys().then((keys) => {
            for (const key of keys) {
                submitForm(`/admin/system/roles/${key}/edit`, `/admin/system/roles/${key}/delete`, []);
            }
        });
    };

    beforeEach(removeRole);
    after(removeRole);

    it("reads everyone's mail, without server errors, settings or the queue", () => {
        cy.personaAPICall(staff, "GET", log, null, 403);
        cy.setupPersonaSession(staff);
        cy.request({ url: "/admin/email/log", followRedirect: false }).its("status").should("eq", 302);

        roleKeys();
        submitForm("/admin/system/roles/new", "/admin/system/roles/new", [
            ["name", role],
            ["roles[]", "email.log"],
        ]);
        roleKeys().then(([key]) => saveEditorRoles(staffId, [key]));

        cy.personaAPICall(staff, "GET", log).then(({ body }) => {
            expect(body.rows).to.have.length(1);
            expect(body.rows[0]).to.include({ subject: `${tag} failed`, status: "failed", error: null });
            cy.personaAPICall(staff, "GET", `/api/email/log/${body.rows[0].id}`);
        });
        cy.personaAPICall(staff, "DELETE", "/admin/api/email/queue", null, 403);
        cy.personaAPICall(staff, "GET", "/admin/api/system/config/sSMTPHost", null, 403);

        cy.setupPersonaSession(staff);
        cy.visit("/people/dashboard");
        cy.get('.navbar-vertical a[href$="/admin/email/log"]').should("exist");
        cy.visit("/admin/email/log");
        cy.get("#email-log-card .dt-search input").type(`${tag} failed`);
        cy.get("#email-log-table tbody tr").should("have.length", 1);
        cy.get(".breadcrumb").should("contain", "Email Log").and("not.contain", "Admin");
        cy.get('.page-header a[href$="/admin/email"], .page-header a[href$="/admin/email/debug"]').should("not.exist");
        cy.visit("/admin/system/access/history");
        cy.location("pathname").should("match", /\/system\/access-denied$/);
    });
});
