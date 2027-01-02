/// <reference types="cypress" />

import { finishRolesUpgrade, restoreRolesUpgrade, saveEditorRoles, setLegacySwitches } from "../../support/user-access";

// noperm.user (901) holds nothing, so each block gives it exactly one kind of access.
const STAFF = "zero-permission-staff";
const STAFF_ID = 901;
const ROLE = "Cy export role";
const REPORT_CSV = "/people/reports/birthdays/csv?month=7";
const LABELS_CSV =
    "/people/labels?report=birthdays&month=7&labeltype=5160&labelfont=Helvetica&labelfontsize=10&startrow=1&startcol=1&filetype=CSV";

const checkLists = (allowed) => {
    cy.setupPersonaSession(STAFF);
    for (const [page, table] of [
        ["/people/list", "#members"],
        ["/people/family", "#families"],
    ]) {
        cy.visit(page);
        cy.get(`${table} tbody tr`).should("have.length.greaterThan", 1);
        cy.get(".dt-buttons .fa-table").should(allowed ? "be.visible" : "not.exist");
        cy.get(".dt-buttons .fa-print").should(allowed ? "be.visible" : "not.exist");
    }
    cy.visit("/people/reports/birthdays?month=7");
    cy.get("#reportResults tbody tr[data-person-id]").should("have.length.greaterThan", 0);
    cy.get("#downloadCsv").should(allowed ? "be.visible" : "not.exist");
    cy.get("#filetype option[value=PDF]").should("exist");
    cy.get("#filetype option[value=CSV]").should(allowed ? "exist" : "not.exist");
    const fileOrDenied = (options, contentType) => {
        cy.downloadExport({ failOnStatusCode: false, ...options }).then((response) => {
            if (allowed) {
                expect(response.status).to.eq(200);
                expect(response.headers["content-type"]).to.include(contentType);
            } else {
                expect(response.status).to.eq(403);
            }
        });
    };
    fileOrDenied({ url: REPORT_CSV }, "text/csv");
    fileOrDenied({ url: LABELS_CSV }, "text/csv");
    cy.downloadExport({ url: LABELS_CSV.replace("CSV", "PDF"), encoding: "binary" }).then((response) => {
        expect(response.status).to.eq(200);
        expect(response.headers["content-type"]).to.include("application/pdf");
    });
};

const checkBulkExport = (allowed) => {
    cy.setupPersonaSession(STAFF);
    cy.request({
        method: "POST",
        url: "/admin/export/csv",
        form: true,
        body: { Source: "filters", Format: "Default" },
        followRedirect: false,
        failOnStatusCode: false,
    }).then((response) => {
        expect(response.status).to.eq(302);
        expect(response.headers.location || "").to.include(allowed ? "/account/exports" : "access-denied");
    });
    cy.personaAPICall(STAFF, "GET", "/admin/api/database/people/export/chmeetings", null, allowed ? 200 : 403);
    // The export permission opens the exports and nothing else under /admin.
    cy.personaAPICall(STAFF, "GET", "/admin/api/system/config/sChurchName", null, 403);
    cy.setupPersonaSession(STAFF);
    cy.visit("/people/dashboard");
    cy.get('.navbar-vertical a[href$="/admin/export/csv"]').should(allowed ? "exist" : "not.exist");
};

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

describe("Who can export people", () => {
    after(removeRole);

    it("lets a login still on its permission switches keep its list exports, and no bulk export", () => {
        removeRole();
        setLegacySwitches(STAFF_ID, { addRecords: true });
        checkLists(true);
        checkBulkExport(false);
    });

    it("takes list exports from a login whose last role is removed", () => {
        giveCustomRole("people.export");
        checkLists(true);
        saveEditorRoles(STAFF_ID, []);
        checkLists(false);
        checkBulkExport(false);
    });

    it("lets Office Staff export lists and the whole directory", () => {
        saveEditorRoles(STAFF_ID, ["office-staff"]);
        checkLists(true);
        checkBulkExport(true);
        cy.visit("/admin/export/csv");
        cy.contains("Field Selection").should("be.visible");
        cy.get(".breadcrumb").should("contain", "People").and("not.contain", "Admin");
    });

    it("refuses every export to a role without it", () => {
        giveCustomRole("people.edit");
        checkLists(false);
        checkBulkExport(false);
    });

    it("opens the exports with only People: Export", () => {
        giveCustomRole("people.export");
        checkLists(true);
        checkBulkExport(true);
        cy.visit("/admin/system/access/history");
        cy.location("pathname").should("match", /\/system\/access-denied$/);
    });

    it("keeps group rosters exportable by group managers", () => {
        giveCustomRole("groups.manage");
        cy.setupPersonaSession(STAFF);
        cy.visit("/groups/view/1");
        cy.get("#membersTable").should("exist");
        cy.get(".dt-buttons .fa-table").should("exist");
    });

    it("leaves fields the exporter cannot see out of headers and values", () => {
        cy.setupPersonaSession("core-administrator");
        const fields = { Source: "filters", c5: "1", c8: "1" };
        for (const Format of ["Default", "Rollup"]) {
            cy.downloadExport({ method: "POST", url: "/admin/export/csv", form: true, body: { ...fields, Format } }).then(({ body }) => {
                expect(body).to.contain("Family Since Year");
                expect(body).not.to.contain("Envelope Audit Note");
                expect(body).not.to.contain("Envelope audit 2026");
            });
        }
    });

    describe("on roles only", () => {
        let switches;

        beforeEach(() => finishRolesUpgrade().then((state) => (switches = state)));
        afterEach(() => cy.then(() => switches && restoreRolesUpgrade(switches)));

        it("stops exports for a login without a role", () => {
            saveEditorRoles(STAFF_ID, []);
            cy.personaAPICall("core-administrator", "POST", "/admin/api/system/config/sAuthorizationMode", { value: "roles-only" });
            checkLists(false);
            checkBulkExport(false);
        });

        describe("with Finance off", () => {
            const FINANCE = "/admin/api/system/config/bEnabledFinance";
            let finance;

            // Before finishRolesUpgrade, which turns off the switches of the administrator who saves the editor.
            before(removeRole);
            beforeEach(() =>
                cy
                    .personaAPICall("core-administrator", "GET", FINANCE, null)
                    .its("body.value")
                    .then((value) => (finance = String(value))),
            );
            afterEach(() => cy.then(() => finance && cy.personaAPICall("core-administrator", "POST", FINANCE, { value: finance })));

            it("names a login whose list export would stop before switching", () => {
                setLegacySwitches(STAFF_ID, { finance: true });
                cy.personaAPICall("core-administrator", "POST", FINANCE, { value: "0" });
                checkLists(true);
                cy.personaAPICall("core-administrator", "POST", "/admin/api/system/config/sAuthorizationMode", { value: "roles-only" }, 400)
                    .its("body.message")
                    .should("contain", "Logins that would lose access")
                    .and("contain", "noperm.user");
            });
        });
    });
});
