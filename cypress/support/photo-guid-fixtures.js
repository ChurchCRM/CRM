const FIXTURE = "cypress/support/photo-guid-fixtures.js";

const GUID_COLUMNS = {
    Person: { table: "person_per", id: "per_ID", guid: "per_Guid" },
    Family: { table: "family_fam", id: "fam_ID", guid: "fam_Guid" },
};

/**
 * The stored GUID that names a person's or family's photo file (#10195). No HTTP route
 * returns it: #12117 keeps the GUID out of API responses.
 */
export const recordGuid = (type, id) => {
    const { table, id: idColumn, guid } = GUID_COLUMNS[type];
    return cy.dbQuery(`SELECT ${guid} AS guid FROM ${table} WHERE ${idColumn} = ?`, [id], { fixture: FIXTURE }).then((result) => {
        expect(result.error, result.error?.message).to.equal(null);
        expect(result.rows, `${type} ${id}`).to.have.length(1);
        expect(result.rows[0].guid).to.match(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
        return result.rows[0].guid;
    });
};
