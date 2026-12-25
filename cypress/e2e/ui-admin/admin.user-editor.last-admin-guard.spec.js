/// <reference types="cypress" />

import { editorAccess, saveEditorRoles, setLegacySwitches } from "../../support/user-access";

/**
 * The user editor refuses to remove administrator access from the only
 * administrator who can sign in (#10926).
 *
 * Seeded sign-in-capable admins: Church Admin (1), locale-admin (906),
 * ada.admin.nofinance (913), and core Administrator (917). Deactivating every extra admin
 * makes person 1 the only one. They are reactivated through tony.wade's EditRecords key in after().
 */
describe("User Editor - last administrator guard", () => {
    const seededAdminId = 1;
    const otherAdminId = 906;
    const extraAdminIds = [906, 913, 917];

    const setActive = (personId, active) =>
        cy.makePrivateUserAPICall("POST", `/api/person/${personId}/activate/${active}`, null, 200);

    const openEditor = (personId) => {
        cy.then(() => Cypress.session.clearAllSavedSessions());
        cy.setupAdminSession();
        cy.intercept("POST", `**/admin/system/users/${personId}/edit*`).as("saveUser");
        cy.visit(`/admin/system/users/${personId}/edit`);
        cy.contains("User Editor");
    };

    const save = () => {
        cy.get("#SaveButton").click();
        cy.wait("@saveUser");
    };

    after(() => {
        setActive(seededAdminId, true);
        extraAdminIds.forEach((id) => setActive(id, true));
        saveEditorRoles(otherAdminId, []);
        setLegacySwitches(otherAdminId, { admin: true });
    });

    it("refuses to demote the only administrator who can sign in", () => {
        extraAdminIds.forEach((id) => setActive(id, false));

        openEditor(seededAdminId);
        cy.get("#legacy-legacy-administrator").uncheck();
        save();
        cy.get(".alert-danger").should("contain", "only administrator who can sign in");

        cy.visit(`/admin/system/users/${seededAdminId}/edit`);
        cy.get("#legacy-legacy-administrator").should("be.checked");
    });

    it("allows demoting an administrator while another one can still sign in, and the Administrator role promotes again", () => {
        setActive(otherAdminId, true);

        openEditor(otherAdminId);
        cy.get("#legacy-legacy-administrator").uncheck();
        save();
        editorAccess(otherAdminId).its("legacy").should("not.include", "legacy-administrator");

        openEditor(otherAdminId);
        cy.get("#legacy-legacy-administrator").should("not.exist");
        cy.get('[data-cy="role-card"][data-role="administrator"]').click();
        save();
        cy.visit(`/admin/system/users/${otherAdminId}/edit`);
        cy.get("#role-administrator").should("be.checked");
        cy.get('#accessPreviewBody [data-permission="system.admin"]').should("have.attr", "data-allowed", "true");
    });
});
