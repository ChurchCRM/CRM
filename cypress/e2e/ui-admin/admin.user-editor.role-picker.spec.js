/// <reference types="cypress" />

import { inOwnCookieJar } from "../../support/cookie-jar";
import { editorAccess, saveEditorRoles, setLegacySwitches } from "../../support/user-access";

// noperm.user (901) holds nothing. cory.coreadmin (917) holds only the core
// Administrator role, and can still give every role.
const NOPERM = 901;
const CORY = 917;
const editor = (personId) => `/admin/system/users/${personId}/edit`;
const card = (role) => cy.get(`[data-cy="role-card"][data-role="${role}"]`);
const previewRow = (permission) => cy.get(`#accessPreviewBody [data-cy="preview-row"][data-permission="${permission}"]`);
const kioskDevices = (status) =>
    inOwnCookieJar(() => cy.personaAPICall("zero-permission-staff", "GET", "/kiosk/api/devices", null, status));

// Posts the editor from the signed-in session with only these fields besides the login name.
const postEditor = (personId, pairs) =>
    cy.request(editor(personId)).then(({ body }) => {
        const form = Cypress.$(new DOMParser().parseFromString(body, "text/html")).find("#userEditorForm");
        const fields = new URLSearchParams([
            ["csrf_token", form.find("input[name=csrf_token]").val()],
            ["UserName", form.find("#UserName").val()],
            ...pairs,
        ]);
        return cy.request({
            method: "POST",
            url: editor(personId),
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: fields.toString(),
            followRedirect: false,
            failOnStatusCode: false,
        });
    });

const postRoles = (personId, roles) => postEditor(personId, roles.map((role) => ["roles[]", role]));

describe("User editor role picker", () => {
    const reset = () => saveEditorRoles(NOPERM, [], []);

    before(reset);
    after(reset);

    it("previews an ordinary role, saves it, and the person can use it", () => {
        kioskDevices(403);

        cy.setupAdminSession({ forceLogin: true });
        cy.visit(editor(NOPERM));
        previewRow("directory.read").should("have.attr", "data-allowed", "true");
        previewRow("groups.manage").should("not.exist");

        cy.intercept("GET", "**/admin/api/users/access-preview*").as("preview");
        card("office-staff").click();
        cy.wait("@preview");
        previewRow("groups.manage").should("have.attr", "data-allowed", "true");

        cy.intercept("POST", `**${editor(NOPERM)}`).as("save");
        cy.get("#SaveButton").click();
        cy.wait("@save").its("response.statusCode").should("eq", 302);
        cy.get("#user-listing-table").should("be.visible");

        editorAccess(NOPERM).its("roles").should("deep.equal", ["office-staff"]);
        kioskDevices(200);

        cy.visit(editor(NOPERM));
        cy.get("#role-office-staff").should("be.checked");
        previewRow("groups.manage").should("have.attr", "data-allowed", "true");

        card("office-staff").click();
        cy.get("#SaveButton").click();
        cy.get(".bootbox").should("contain", "Remove every role?").find(".btn-warning").click();
        cy.wait("@save").its("response.statusCode").should("eq", 302);
        cy.get("#user-listing-table").should("be.visible");

        editorAccess(NOPERM).its("roles").should("deep.equal", []);
        kioskDevices(403);
    });

    it("lets any administrator give every role, and remove a legacy switch they do not hold", () => {
        setLegacySwitches(NOPERM, { notes: true });
        cy.setupPersonaSession("core-administrator");
        cy.visit(editor(NOPERM));
        cy.get('[data-cy="role-card"] input').should("have.length.at.least", 5).and("not.be.disabled");
        cy.get("#legacy-notes").should("not.be.disabled").uncheck();
        ["finance-manager", "administrator"].forEach((role) => card(role).click());
        cy.get("#SaveButton").click();
        cy.get("#user-listing-table").should("be.visible");

        editorAccess(NOPERM).should((access) => {
            expect(access.roles).to.have.members(["finance-manager", "administrator"]);
            expect(access.legacy).to.deep.equal([]);
        });
        reset();
    });

    it("offers only roles, and refuses a permission given on its own", () => {
        cy.setupAdminSession({ forceLogin: true });
        cy.visit(editor(NOPERM));
        ["people.delete", "notes", "groups.manage", "legacy-administrator"].forEach((piece) => card(piece).should("not.exist"));
        postRoles(NOPERM, ["groups.manage"]).then(({ status, body }) => {
            expect(status).to.eq(200);
            expect(body).to.contain("This cannot be given on its own.");
        });
        editorAccess(NOPERM).its("roles").should("deep.equal", []);
    });

    it("refuses to change your own roles", () => {
        cy.setupPersonaSession("core-administrator");
        cy.visit(editor(CORY));
        cy.get("#role-administrator").should("be.checked").and("be.disabled");
        card("office-staff").find('[data-cy="role-reason"]').should("contain", "You cannot change your own roles.");

        postRoles(CORY, ["administrator", "office-staff"]).then(({ status, body }) => {
            expect(status).to.eq(200);
            expect(body).to.contain("You cannot change your own roles.");
        });
        postRoles(CORY, ["administrator"]).its("status").should("eq", 302);
        editorAccess(CORY).its("roles").should("deep.equal", ["administrator"]);
    });

    it("removes a legacy switch and never turns one on", () => {
        setLegacySwitches(NOPERM, { notes: true });
        cy.setupAdminSession({ forceLogin: true });
        cy.visit(editor(NOPERM));
        cy.get("#legacy-notes").should("be.checked");
        cy.get("#legacy-people-add").should("not.exist");
        previewRow("notes.read").should("have.attr", "data-allowed", "true");

        cy.intercept("GET", "**/admin/api/users/access-preview*").as("preview");
        cy.get("#legacy-notes").uncheck();
        cy.wait("@preview");
        previewRow("notes.read").should("not.exist");

        cy.intercept("POST", `**${editor(NOPERM)}`).as("save");
        cy.get("#SaveButton").click();
        cy.wait("@save").its("response.statusCode").should("eq", 302);
        cy.get("#user-listing-table").should("be.visible");
        editorAccess(NOPERM).its("legacy").should("deep.equal", []);

        postEditor(NOPERM, [
            ["legacy[]", "notes"],
            ["legacy[]", "people.add"],
            ["AddRecords", "1"],
            ["accessMode", "admin"],
        ])
            .its("status")
            .should("eq", 302);
        editorAccess(NOPERM).should((access) => {
            expect(access.legacy).to.deep.equal([]);
            expect(access.roles).to.deep.equal([]);
        });
    });
});
