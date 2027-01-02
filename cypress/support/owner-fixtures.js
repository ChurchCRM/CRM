const FILE = "cypress/support/owner-fixtures.js";

/** Makes this login the only Owner; 0 leaves the church with none. */
export const setOwner = (userId) =>
    cy.dbQuery("UPDATE user_usr SET usr_IsOwner = (usr_per_ID = ?)", [userId], { fixture: FILE }).its("error").should("eq", null);

export const makeAdmin = (userId) =>
    cy.dbQuery("UPDATE user_usr SET usr_Admin = 1 WHERE usr_per_ID = ?", [userId], { fixture: FILE }).its("error").should("eq", null);

/** The ID a CSV import matches an existing person by; only an import writes it. */
export const setImportId = (personId, importId) =>
    cy.dbQuery("UPDATE person_per SET per_ExternalID = ? WHERE per_ID = ?", [importId, personId], { fixture: FILE }).its("error").should("eq", null);

/** Gives this person's login back no roles and makes the person active, as the seed has them. */
export const resetToNoRoles = (userId) => {
    cy.dbQuery("DELETE FROM user_role_uro WHERE uro_usr_ID = ?", [userId], { fixture: FILE }).its("error").should("eq", null);
    cy.dbQuery("UPDATE person_per SET per_DateDeactivated = NULL WHERE per_ID = ?", [userId], { fixture: FILE }).its("error").should("eq", null);
};

/** Makes the person active and not deceased, as the seed has them. */
export const clearStatus = (personId) =>
    cy
        .dbQuery("UPDATE person_per SET per_DateDeactivated = NULL, per_DateDeceased = NULL WHERE per_ID = ?", [personId], { fixture: FILE })
        .its("error")
        .should("eq", null);
