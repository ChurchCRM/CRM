/// <reference types="cypress" />

import { saveEditorRoles } from "../../support/user-access";

// noperm.user (901) holds nothing, so each block gives it exactly one kind of access.
const STAFF = "zero-permission-staff";
const STAFF_ID = 901;
const ROLE = "Cy group settings role";
const EDITOR = "/admin/system/options?mode=grptypes";

const status = (options) => cy.request({ followRedirect: false, failOnStatusCode: false, ...options }).its("status");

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
            .filter((_, card) => card.textContent.includes(ROLE))
            .map((_, card) => card.dataset.role)
            .get(),
    );
};

const removeRole = () => {
    saveEditorRoles(STAFF_ID, []);
    roleKeys().then((keys) => {
        for (const key of keys) {
            submitForm(`/admin/system/roles/${key}/edit`, `/admin/system/roles/${key}/delete`, []);
        }
    });
};

const giveCustomRole = (area) => {
    removeRole();
    submitForm("/admin/system/roles/new", "/admin/system/roles/new", [
        ["name", ROLE],
        ["roles[]", area],
    ]);
    roleKeys().then(([key]) => saveEditorRoles(STAFF_ID, [key]));
};

const denied = (options) =>
    cy.request({ followRedirect: false, failOnStatusCode: false, ...options }).then(({ status: code, headers }) => {
        if (code === 302) {
            expect(headers.location).to.contain("/system/access-denied");
        } else {
            expect(code).to.eq(403);
        }
    });

describe("Who can manage Group Types", () => {
    after(removeRole);

    it("lets an administrator open it", () => {
        cy.setupAdminSession();
        cy.visit(EDITOR);
        cy.contains("Group Types Editor").should("be.visible");
    });

    it("opens it with only Groups: Settings, and nothing else under /admin", () => {
        giveCustomRole("groups.settings");
        cy.setupPersonaSession(STAFF);
        cy.visit(EDITOR);
        cy.contains("Group Types Editor").should("be.visible");
        cy.visit("/dashboard");
        cy.get('.navbar-vertical a[href$="/admin/system/options?mode=grptypes"]').should("exist");
        cy.get('.navbar-vertical a[href$="/admin/system/options?mode=grproles"]').should("not.exist");
        // Other option lists and admin pages stay with administrators.
        denied({ url: "/admin/system/options?mode=grproles" });
        denied({ url: "/admin/system/options?mode=famroles" });
        status({ url: "/admin/system/users" }).should("eq", 302);
    });

    it("saves the group types list and no other list", () => {
        giveCustomRole("groups.settings");
        cy.setupPersonaSession(STAFF);
        cy.request({ method: "POST", url: "/admin/api/options/3", body: { name: `Cy type ${Date.now()}` }, failOnStatusCode: false }).then(
            ({ status: code, body }) => {
                expect(code).to.eq(200);
                cy.request({ method: "DELETE", url: `/admin/api/options/3/${body.optionId}`, failOnStatusCode: false })
                    .its("status")
                    .should("eq", 200);
            },
        );
        denied({ method: "POST", url: "/admin/api/options/2", body: { name: "Cy not allowed" } });
        denied({ method: "POST", url: "/admin/api/options/1", body: { name: "Cy not allowed" } });
    });

    it("refuses it to a role without groups.settings.manage", () => {
        giveCustomRole("groups.manage");
        cy.setupPersonaSession(STAFF);
        denied({ url: EDITOR });
        denied({ method: "POST", url: "/admin/api/options/3", body: { name: "Cy not allowed" } });
        cy.visit("/dashboard");
        cy.get('.navbar-vertical a[href$="/admin/system/options?mode=grptypes"]').should("not.exist");
    });

    it("refuses it to a login with no role", () => {
        removeRole();
        cy.setupPersonaSession(STAFF);
        denied({ url: EDITOR });
        denied({ method: "POST", url: "/admin/api/options/3", body: { name: "Cy not allowed" } });
    });
});
