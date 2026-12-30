/// <reference types="cypress" />

import { finishRolesUpgrade, restoreRolesUpgrade, saveEditorRoles } from "../../support/user-access";

// noperm.user (901) holds nothing, so each block gives it exactly one kind of access.
const STAFF = "zero-permission-staff";
const STAFF_ID = 901;
const ROLE = "Cy export role";
const REPORT_CSV = "/people/reports/birthdays/csv?month=7";
const LABELS_CSV =
    "/people/labels?report=birthdays&month=7&labeltype=5160&labelfont=Helvetica&labelfontsize=10&startrow=1&startcol=1&filetype=CSV";

const status = (options) => cy.request({ followRedirect: false, failOnStatusCode: false, ...options }).its("status");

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
    status({ url: REPORT_CSV }).should("eq", allowed ? 200 : 403);
    status({ url: LABELS_CSV }).should("eq", allowed ? 200 : 403);
    status({ url: LABELS_CSV.replace("CSV", "PDF") }).should("eq", 200);
};

const checkBulkExport = (allowed) => {
    cy.setupPersonaSession(STAFF);
    status({ method: "POST", url: "/admin/export/csv", form: true, body: { Source: "filters", Format: "Default" } }).should("eq", allowed ? 200 : 302);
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

    it("lets a login not yet moved to roles keep its list exports, and no bulk export", () => {
        removeRole();
        checkLists(true);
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
        cy.location("pathname").should("match", /\/v2\/access-denied$/);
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
            cy.request({ method: "POST", url: "/admin/export/csv", form: true, body: { ...fields, Format } }).then(({ body }) => {
                expect(body).to.contain("Family Since Year");
                expect(body).not.to.contain("Envelope Audit Note");
                expect(body).not.to.contain("Envelope audit 2026");
            });
        }
    });

    describe("on roles only", () => {
        let before;

        beforeEach(() => finishRolesUpgrade().then((state) => (before = state)));
        afterEach(() => cy.then(() => before && restoreRolesUpgrade(before)));

        it("stops exports for a login without a role", () => {
            saveEditorRoles(STAFF_ID, []);
            cy.personaAPICall("core-administrator", "POST", "/admin/api/system/config/sAuthorizationMode", { value: "roles-only" });
            checkLists(false);
            checkBulkExport(false);
        });
    });
});
