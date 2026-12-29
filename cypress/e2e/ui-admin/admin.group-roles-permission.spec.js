/// <reference types="cypress" />

import { saveEditorRoles } from "../../support/user-access";

// noperm.user (901) holds nothing, so each block gives it exactly one kind of access.
const STAFF = "zero-permission-staff";
const STAFF_ID = 901;
const ROLE = "Cy group roles role";
const EDITOR = "/admin/system/options?mode=grproles";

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

// Opens the editor as the staff login and checks the page it lands on.
const openEditor = (allowed) => {
    cy.setupPersonaSession(STAFF);
    cy.request({ url: EDITOR, followRedirect: false }).then(({ status: code, headers }) => {
        if (allowed) {
            expect(code).to.eq(302);
            expect(headers.location).to.contain("mode=grproles").and.contain("ListID=");
        } else {
            expect(code).to.eq(302);
            expect(headers.location).to.contain("/v2/access-denied");
        }
    });
    if (allowed) {
        cy.visit(EDITOR);
        cy.location("search").should("contain", "ListID=");
        cy.contains("Group Member Roles Editor").should("be.visible");
    } else {
        cy.visit(EDITOR, { failOnStatusCode: false });
        cy.location("pathname").should("contain", "/v2/access-denied");
    }
};

describe("Who can open the Group Member Roles Editor", () => {
    after(removeRole);

    it("lets an administrator open it", () => {
        cy.setupAdminSession();
        cy.visit(EDITOR);
        cy.location("search").should("contain", "mode=grproles");
        cy.contains("Group Member Roles Editor").should("be.visible");
    });

    it("opens it with only Groups: Member Roles, and nothing else under /admin", () => {
        giveCustomRole("groups.roles");
        openEditor(true);
        cy.setupPersonaSession(STAFF);
        // Other option lists stay with administrators.
        cy.request({ url: "/admin/system/options?mode=grptypes", followRedirect: false }).then(({ status: code, headers }) => {
            expect(code).to.eq(302);
            expect(headers.location).to.contain("/v2/access-denied");
        });
        status({ url: "/admin/system/users" }).should("eq", 302);
        cy.visit("/dashboard");
        cy.get('.navbar-vertical a[href$="/admin/system/options?mode=grproles"]').should("exist");
    });

    it("refuses it to a role without groups.roles.manage", () => {
        giveCustomRole("people.edit");
        openEditor(false);
    });

    it("refuses it to Groups: Manage alone", () => {
        giveCustomRole("groups.manage");
        openEditor(false);
    });

    it("refuses it to a login with no role", () => {
        removeRole();
        openEditor(false);
    });
});
