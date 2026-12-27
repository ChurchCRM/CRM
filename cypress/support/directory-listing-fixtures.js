// A directory note's stored English, which no HTTP route returns (every route shows notes in the
// reader's language).

const FILE = "cypress/support/directory-listing-fixtures.js";

const db = (sql, params = []) =>
    cy.dbQuery(sql, params, { fixture: FILE }).then((result) => {
        expect(result.error, sql).to.be.null;
        return result.rows;
    });

/**
 * The person's directory notes as stored, oldest first. Every route that returns a note shows it
 * in the reader's language, never the stored English.
 */
export const storedDirectoryNotes = (personId) =>
    db("SELECT nte_Text FROM note_nte WHERE nte_per_ID = ? AND nte_Type = 'directory' ORDER BY nte_ID", [personId]).then((rows) =>
        rows.map((row) => JSON.parse(row.nte_Text)),
    );
