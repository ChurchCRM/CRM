// Family and person statuses that disagree: data from older releases that the report exists to find,
// written directly so the status routes cannot reconcile it. Each spec removes what it adds.

const FILE = "cypress/support/people-status-fixtures.js";

const db = (sql, params) =>
    cy.dbQuery(sql, params, { fixture: FILE }).then((result) => {
        expect(result.error, sql).to.be.null;
    });

/** Deactivates the person and leaves their family as it is. */
export const deactivatePersonOnly = (personId) =>
    db("UPDATE person_per SET per_DateDeactivated = CURDATE() WHERE per_ID = ?", [personId]);

/** Deactivates the family and leaves its people as they are. */
export const deactivateFamilyOnly = (familyId) =>
    db("UPDATE family_fam SET fam_DateDeactivated = CURDATE() WHERE fam_ID = ?", [familyId]);

/** Reactivates the family and leaves its people as they are. */
export const reactivateFamilyOnly = (familyId) =>
    db("UPDATE family_fam SET fam_DateDeactivated = NULL WHERE fam_ID = ?", [familyId]);
