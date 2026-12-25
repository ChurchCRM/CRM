/// <reference types="cypress" />

import { inOwnCookieJar } from "../../support/cookie-jar";
import { editorAccess, saveEditorRoles } from "../../support/user-access";

// noperm.user (901) holds nothing. cory.coreadmin (917) holds only the core
// Administrator role, so Manage places is the only area Cory can put in a role.
const NOPERM = 901;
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

const removeTestRoles = () => {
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
        cy.get('[data-role="groups.manage"] [data-cy="role-copy"]').click();

        cy.get("#roleName").type(`${PREFIX} office`);
        cy.get("#role-groups-manage").should("be.checked");
        cy.get("#role-finance").should("be.disabled");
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

    it("lets an administrator build a role only from access they hold", () => {
        const page = "/admin/system/roles/new";
        cy.setupPersonaSession("core-administrator");
        cy.visit(page);
        area("groups.manage").find('[data-cy="role-reason"]').should("contain", "You do not hold Groups: Manage yourself.");

        postForm(page, page, [["name", `${PREFIX} forged`], ["roles[]", "groups.manage"]])
            .its("body")
            .should("contain", "You do not hold Groups: Manage yourself.");
        postForm(page, page, [["name", `${PREFIX} forged`], ["roles[]", "administrator"]])
            .its("body")
            .should("contain", "Choose at least one thing this role can do.");
        postForm(page, page, [["name", "notes"], ["roles[]", "places-manager"]])
            .its("body")
            .should("contain", "Another role already has this name.");
        cy.request({ method: "POST", url: page, failOnStatusCode: false }).its("status").should("eq", 403);
        cy.visit("/admin/system/roles");
        cy.contains(`${PREFIX} forged`).should("not.exist");
    });
});
