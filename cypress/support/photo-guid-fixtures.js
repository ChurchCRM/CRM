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
 * responses. Under the lazy model a record only gains a GUID when the ORM creates it
 * or when its photo is first touched, so null is an expected state, not an error.
 */
export const storedGuid = (type, id) => queryGuid(type, id);

/** The record's stored GUID, asserting one exists and is a UUIDv4. */
export const recordGuid = (type, id) =>
    queryGuid(type, id).then((guid) => {
        expect(guid, `${type} ${id} GUID`).to.match(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
        return guid;
    });

/**
 * Stage a record the lazy heal has not reached: no GUID, as every record looks between
 * the 7.9.0 upgrade (which backfills nothing) and its first photo touch.
 */
export const clearRecordGuid = (type, id) => {
    const { table, id: idColumn, guid } = GUID_COLUMNS[type];
    return cy.dbQuery(`UPDATE ${table} SET ${guid} = NULL WHERE ${idColumn} = ?`, [id], { fixture: FIXTURE }).then((result) => {
        expect(result.error, result.error?.message).to.equal(null);
    });
};
