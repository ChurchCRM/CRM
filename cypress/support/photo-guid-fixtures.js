const FIXTURE = "cypress/support/photo-guid-fixtures.js";

const GUID_COLUMNS = {
    Person: { table: "person_per", id: "per_ID", guid: "per_Guid" },
    Family: { table: "family_fam", id: "fam_ID", guid: "fam_Guid" },
};

const queryGuid = (type, id) => {
    const { table, id: idColumn, guid } = GUID_COLUMNS[type];
    return cy.dbQuery(`SELECT ${guid} AS guid FROM ${table} WHERE ${idColumn} = ?`, [id], { fixture: FIXTURE }).then((result) => {
        expect(result.error, result.error?.message).to.equal(null);
        expect(result.rows, `${type} ${id}`).to.have.length(1);
        return result.rows[0].guid;
    });
};

/**
 * The stored GUID that names a person's or family's photo file (#10195), or null when
 * the record has none. No HTTP route returns it: #12117 keeps the GUID out of API
 * responses. The 7.9.0 upgrade and the ORM give records their GUIDs; a record inserted by
 * raw SQL gains one when its photo is first touched, so null is a valid state, not an error.
 */
export const storedGuid = (type, id) => queryGuid(type, id);

/** The record's stored GUID, asserting one exists and is a UUIDv4. */
export const recordGuid = (type, id) =>
    queryGuid(type, id).then((guid) => {
        expect(guid, `${type} ${id} GUID`).to.match(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
        return guid;
    });

/**
 * Stage a record with no GUID, as a raw SQL insert leaves one, so the first photo touch
 * has to create the GUID as well as move the file.
 */
export const clearRecordGuid = (type, id) => {
    const { table, id: idColumn, guid } = GUID_COLUMNS[type];
    return cy.dbQuery(`UPDATE ${table} SET ${guid} = NULL WHERE ${idColumn} = ?`, [id], { fixture: FIXTURE }).then((result) => {
        expect(result.error, result.error?.message).to.equal(null);
    });
};
