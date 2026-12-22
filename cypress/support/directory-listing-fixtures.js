// Directory listing states no HTTP route writes or returns: a person whose row names a family that
// no longer exists (every family delete route unlinks or deletes the members first), and a
// directory note's stored English (every route shows notes in the reader's language).

const FILE = "cypress/support/directory-listing-fixtures.js";

const db = (sql, params = []) =>
    cy.dbQuery(sql, params, { fixture: FILE }).then((result) => {
        expect(result.error, sql).to.be.null;
        return result.rows;
    });

/** Points the person at a family id that no family row holds. */
export const pointAtMissingFamily = (personId) =>
    db("UPDATE person_per SET per_fam_ID = (SELECT MAX(fam_ID) + 1000 FROM family_fam) WHERE per_ID = ?", [personId]);

/**
 * The person's directory notes as stored, oldest first. Every route that returns a note shows it
 * in the reader's language, never the stored English.
 */
export const storedDirectoryNotes = (personId) =>
    db("SELECT nte_Text FROM note_nte WHERE nte_per_ID = ? AND nte_Type = 'directory' ORDER BY nte_ID", [personId]).then((rows) =>
        rows.map((row) => JSON.parse(row.nte_Text)),
    );
