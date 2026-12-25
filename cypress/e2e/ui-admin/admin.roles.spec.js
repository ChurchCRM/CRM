/// <reference types="cypress" />

import { inOwnCookieJar } from "../../support/cookie-jar";
import { editorAccess, saveEditorRoles } from "../../support/user-access";

// noperm.user (901) holds nothing. cory.coreadmin (917) holds only the core
// Administrator role, and can still put any access area in a role.
const NOPERM = 901;
const CORY = 917;
const PREFIX = "Cy role";
const roleCard = (name) => cy.contains('[data-cy="role"]', name);
const area = (key) => cy.get(`[data-cy="role-card"][data-role="${key}"]`);
const kioskDevices = (status) =>
    inOwnCookieJar(() => cy.personaAPICall("zero-permission-staff", "GET", "/kiosk/api/devices", null, status));

const postForm = (page, action, pairs) =>
    cy.request(page).then(({ body }) => {
        const token = Cypress.$(new DOMParser().parseFromString(body, "text/html"))
            .find("#roleEditorForm input[name=csrf_token]")
            .val();
        return cy.request({
            method: "POST",
            url: action,
            form: false,
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: new URLSearchParams([["csrf_token", token], ...pairs]).toString(),
            followRedirect: false,
            failOnStatusCode: false,
        });
    });

const enablePastor = () => {
    cy.setupAdminSession({ forceLogin: true });
    cy.request("/admin/system/roles").then(({ body }) => {
        const form = Cypress.$(new DOMParser().parseFromString(body, "text/html")).find('#disabledRoles [data-role="pastor"] form');
        if (form.length > 0) {
            cy.request({ method: "POST", url: "/admin/system/roles/pastor/enable", form: true, body: { csrf_token: form.find("input[name=csrf_token]").val() } });
        }
    });
};

const removeTestRoles = () => {
    enablePastor();
    saveEditorRoles(NOPERM, []);
    cy.setupAdminSession({ forceLogin: true });
    cy.request("/admin/system/roles").then(({ body }) => {
        Cypress.$(new DOMParser().parseFromString(body, "text/html"))
            .find('[data-cy="role"]')
            .filter((_, card) => card.textContent.includes(PREFIX))
            .map((_, card) => card.dataset.role)
            .get()
            .forEach((key) => {
                postForm(`/admin/system/roles/${key}/edit`, `/admin/system/roles/${key}/delete`, []).its("status").should("eq", 302);
            });
    });
};

describe("Users & Roles dashboard and role editor", () => {
    before(removeTestRoles);
    after(removeTestRoles);

    it("opens from the menu and leads to the users who hold a role", () => {
        cy.setupAdminSession({ forceLogin: true });
        cy.visit("/admin/system/access");
        cy.get('a[href$="/admin/system/access"]').should("contain", "Users & Roles");
        cy.get("#permissionModel select[name='sAuthorizationMode']").should("have.value", "both");
        cy.get('[data-cy="legacy-card"]').should("contain", "would lose access");

        cy.get('[data-cy="roles-card"] tr[data-role="owner"]').should("exist");
        cy.get('[data-cy="roles-card"] tr[data-role="places-manager"] a[href*="?role="]').click();
        cy.location("search").should("eq", "?role=places-manager");
        cy.get('[data-cy="role-filter"]').should("contain", "Manage places");
        cy.get('#user-listing-table tbody [data-cy="user-roles"]').each((cell) => {
            expect(cell.text()).to.contain("Manage places");
        });
    });

    it("creates a role, gives it to a user, edits what it allows, and deletes it", () => {
        kioskDevices(403);
        cy.setupAdminSession({ forceLogin: true });
        cy.visit("/admin/system/roles");
        cy.get('.btn-list a[href$="/admin/system/users"]').should("contain", "Users");
        cy.get('[data-role="owner"]').should("contain", "Everything").find('[data-cy="role-copy"], [data-cy="role-edit"]').should("not.exist");
        cy.get('[data-role="office-staff"] [data-cy="role-copy"]').click();
        cy.get("#role-groups-manage").should("be.checked");
        cy.get("#role-people-delete").should("not.be.checked");
        cy.visit("/admin/system/roles/new");
        area("groups.manage").click();

        cy.get("#roleName").type(`${PREFIX} office`);
        cy.get("#role-groups-manage").should("be.checked");
        cy.get("#role-finance").should("not.be.disabled");
        cy.intercept("GET", "**/admin/api/users/access-preview*").as("preview");
        area("places-manager").click();
        cy.wait("@preview");
        cy.get('#accessPreviewBody [data-permission="places.manage"]').should("have.attr", "data-allowed", "true");
        cy.get("#saveRole").click();

        roleCard(`${PREFIX} office`)
            .should("contain", "Manage groups")
            .and("contain", "Manage places")
            .invoke("attr", "data-role")
            .then((key) => {
                saveEditorRoles(NOPERM, [key]);
                editorAccess(NOPERM).its("roles").should("deep.equal", [key]);
                kioskDevices(200);

                cy.setupAdminSession({ forceLogin: true });
                cy.visit(`/admin/system/roles/${key}/edit`);
                cy.get('[data-cy="role-in-use"]').should("contain", "1 login holds this role");
                area("groups.manage").click();
                cy.get("#saveRole").click();
                roleCard(`${PREFIX} office`).should("not.contain", "Manage groups");
                kioskDevices(403);

                cy.visit(`/admin/system/roles/${key}/edit`);
                cy.get("#deleteRole").click();
                cy.get(".bootbox").should("contain", "Delete this role?").find(".btn-danger").click();
                cy.get(".alert-danger").should("contain", "1 login holds this role");

                saveEditorRoles(NOPERM, []);
                cy.setupAdminSession({ forceLogin: true });
                cy.visit(`/admin/system/roles/${key}/edit`);
                cy.get("#deleteRole").click();
                cy.get(".bootbox .btn-danger").click();
                cy.location("pathname").should("match", /\/admin\/system\/roles$/);
                cy.contains(`${PREFIX} office`).should("not.exist");
            });
    });

    it("disables a role: it moves to the bottom, gives nothing and can only be taken away", () => {
        const pastor = () => cy.get('[data-cy="role"][data-role="pastor"]');
        saveEditorRoles(NOPERM, ["pastor"]);
        kioskDevices(200);

        cy.setupAdminSession({ forceLogin: true });
        cy.visit("/admin/system/roles");
        cy.get('[data-role="owner"] [data-cy="role-disable"]').should("not.exist");
        pastor().find('[data-cy="role-disable"]').click();
        cy.get(".bootbox").should("contain", "Disable this role?").find(".btn-warning").click();
        cy.get("#disabledRoles").find('[data-role="pastor"]').should("exist");
        kioskDevices(403);

        cy.setupAdminSession({ forceLogin: true });
        cy.visit(`/admin/system/users/${CORY}/edit`);
        cy.get("#role-office-staff").should("exist");
        cy.get("#role-pastor").should("not.exist");
        cy.visit(`/admin/system/users/${NOPERM}/edit`);
        area("pastor").click();
        cy.get("#role-pastor").should("not.be.checked").and("be.disabled");

        cy.visit("/admin/system/roles");
        pastor().find('[data-cy="role-enable"]').click();
        cy.get("#builtinRoles").find('[data-role="pastor"]').should("exist");
        kioskDevices(200);
        saveEditorRoles(NOPERM, []);
    });

    it("lets any administrator build a role, and refuses administrator access and bad names", () => {
        const page = "/admin/system/roles/new";
        cy.setupPersonaSession("core-administrator");
        cy.visit(page);
        cy.get("#roleName").type(`${PREFIX} treasurer`);
        area("finance").click();
        cy.get("#saveRole").click();
        roleCard(`${PREFIX} treasurer`).should("contain", "Manage deposits and payments");

        postForm(page, page, [["name", `${PREFIX} forged`], ["roles[]", "administrator"]])
            .its("body")
            .should("contain", "Choose at least one thing this role can do.");
        postForm(page, page, [["name", "pastor"], ["roles[]", "places-manager"]])
            .its("body")
            .should("contain", "Another role already has this name.");
        cy.request({ method: "POST", url: page, failOnStatusCode: false }).its("status").should("eq", 403);
        cy.visit("/admin/system/roles");
        cy.contains(`${PREFIX} forged`).should("not.exist");
    });
});
