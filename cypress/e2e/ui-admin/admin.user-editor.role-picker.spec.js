/// <reference types="cypress" />

import { inOwnCookieJar } from "../../support/cookie-jar";
import { editorAccess, saveEditorRoles, setLegacySwitches } from "../../support/user-access";

// noperm.user (901) holds nothing. cory.coreadmin (917) holds only the core
// Administrator role, so Administrator and Manage places are all Cory can give.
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
        card("groups.manage").click();
        cy.wait("@preview");
        previewRow("groups.manage").should("have.attr", "data-allowed", "true");

        cy.intercept("POST", `**${editor(NOPERM)}`).as("save");
        cy.get("#SaveButton").click();
        cy.wait("@save").its("response.statusCode").should("eq", 302);
        cy.get("#user-listing-table").should("be.visible");

        editorAccess(NOPERM).its("roles").should("deep.equal", ["groups.manage"]);
        kioskDevices(200);

        cy.visit(editor(NOPERM));
        cy.get("#role-groups-manage").should("be.checked");
        previewRow("groups.manage").should("have.attr", "data-allowed", "true");

        card("groups.manage").click();
        cy.get("#SaveButton").click();
        cy.get(".bootbox").should("contain", "Remove every role?").find(".btn-warning").click();
        cy.wait("@save").its("response.statusCode").should("eq", 302);
        cy.get("#user-listing-table").should("be.visible");

        editorAccess(NOPERM).its("roles").should("deep.equal", []);
        kioskDevices(403);
    });

    it("disables a role the assigner does not hold, and the server refuses it", () => {
        cy.setupPersonaSession("core-administrator");
        cy.visit(editor(NOPERM));
        cy.get("#role-groups-manage").should("be.disabled");
        card("groups.manage").find('[data-cy="role-reason"]').should("contain", "You do not hold Groups: Manage yourself.");
        cy.get("#role-places-manager").should("not.be.disabled");

        postRoles(NOPERM, ["groups.manage"]).then(({ status, body }) => {
            expect(status).to.eq(200);
            expect(body).to.contain("You do not hold Groups: Manage yourself.");
        });
        editorAccess(NOPERM).its("roles").should("deep.equal", []);
    });

    it("disables a legacy switch the assigner may not remove, and the server refuses it", () => {
        setLegacySwitches(NOPERM, { notes: true });
        cy.setupPersonaSession("core-administrator");
        cy.visit(editor(NOPERM));
        cy.get("#legacy-notes").should("be.checked").and("be.disabled");
        cy.get('[data-cy="legacy-reason"]').should("contain", "You do not hold Notes yourself.");

        postRoles(NOPERM, []).its("body").should("contain", "You do not hold Notes yourself.");
        editorAccess(NOPERM).its("legacy").should("deep.equal", ["notes"]);
        reset();
    });

    it("refuses to change your own roles", () => {
        cy.setupPersonaSession("core-administrator");
        cy.visit(editor(CORY));
        cy.get("#role-administrator").should("be.checked").and("be.disabled");
        card("places-manager").find('[data-cy="role-reason"]').should("contain", "You cannot change your own roles.");

        postRoles(CORY, ["administrator", "places-manager"]).then(({ status, body }) => {
            expect(status).to.eq(200);
            expect(body).to.contain("You cannot change your own roles.");
        });
        postRoles(CORY, ["administrator"]).its("status").should("eq", 302);
        editorAccess(CORY).its("roles").should("deep.equal", ["administrator"]);
    });

    it("marks sensitive roles and does not grant them here", () => {
        cy.setupAdminSession({ forceLogin: true });
        cy.visit(editor(NOPERM));
        card("finance").should("contain", "Needs approval");
        card("finance").find('[data-cy="role-reason"]').should("contain", "approvals are not available yet");
        cy.get("#role-finance").should("be.disabled");

        postRoles(NOPERM, ["finance"]).its("body").should("contain", "approvals are not available yet");
        editorAccess(NOPERM).its("roles").should("deep.equal", []);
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
