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
    db("SELECT tev_Text FROM timeline_event WHERE tev_per_ID = ? AND tev_Type = 'directory' ORDER BY tev_ID", [personId]).then((rows) =>
        rows.map((row) => JSON.parse(row.tev_Text)),
    );
