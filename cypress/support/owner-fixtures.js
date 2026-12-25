const FILE = "cypress/support/owner-fixtures.js";

/** Makes this login the only Owner; 0 leaves the church with none. */
export const setOwner = (userId) =>
    cy.dbQuery("UPDATE user_usr SET usr_IsOwner = (usr_per_ID = ?)", [userId], { fixture: FILE }).its("error").should("eq", null);
