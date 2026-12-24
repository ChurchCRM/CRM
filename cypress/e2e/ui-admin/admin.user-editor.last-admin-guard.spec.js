/// <reference types="cypress" />

/**
 * The user editor refuses to remove administrator access from the Owner
 * (person 1 in the seed), who is always an administrator who can sign in.
 * Another administrator can be demoted while the Owner remains (#10926).
 */
describe("User Editor - last administrator guard", () => {
    const seededAdminId = 1;
    const otherAdminId = 906;

    const setActive = (personId, active) =>
        cy.makePrivateUserAPICall("POST", `/api/person/${personId}/activate/${active}`, null, 200);

    const saveAccessMode = (personId, mode) => {
        cy.then(() => Cypress.session.clearAllSavedSessions());
        cy.setupAdminSession();
        cy.intercept("POST", `**/admin/system/users/${personId}/edit*`).as("saveUser");
        cy.visit(`admin/system/users/${personId}/edit`);
        cy.contains("User Editor");
        cy.get(`input[name="accessMode"][value="${mode}"]`).check({ force: true });
        cy.get("#SaveButton").click();
        cy.wait("@saveUser");
    };

    after(() => setActive(otherAdminId, true));

    it("refuses to demote the Owner", () => {
        saveAccessMode(seededAdminId, "custom");
        cy.get(".alert-danger").should("contain", "administrator access from the Owner");

        cy.visit(`admin/system/users/${seededAdminId}/edit`);
        cy.get('input[name="accessMode"][value="admin"]').should("be.checked");
    });

    it("allows demoting an administrator while another one can still sign in", () => {
        setActive(otherAdminId, true);

        saveAccessMode(otherAdminId, "custom");
        cy.visit(`admin/system/users/${otherAdminId}/edit`);
        cy.get('input[name="accessMode"][value="custom"]').should("be.checked");

        saveAccessMode(otherAdminId, "admin");
        cy.visit(`admin/system/users/${otherAdminId}/edit`);
        cy.get('input[name="accessMode"][value="admin"]').should("be.checked");
    });
});
