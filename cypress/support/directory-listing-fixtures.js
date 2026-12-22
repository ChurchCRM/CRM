// A person whose row names a family that no longer exists. Every family delete route unlinks or
// deletes the members first, so only data from before those routes, or written past them, holds
// one; no HTTP route writes it.

const FILE = "cypress/support/directory-listing-fixtures.js";

const db = (sql, params = []) =>
    cy.dbQuery(sql, params, { fixture: FILE }).then((result) => {
        expect(result.error, sql).to.be.null;
        return result.rows;
    });

/** Points the person at a family id that no family row holds. */
export const pointAtMissingFamily = (personId) =>
    db("UPDATE person_per SET per_fam_ID = (SELECT MAX(fam_ID) + 1000 FROM family_fam) WHERE per_ID = ?", [personId]);
