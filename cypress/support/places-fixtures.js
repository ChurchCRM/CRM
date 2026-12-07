const FILE = "cypress/support/places-fixtures.js";
export const PLACE_PREFIX = "Places12148 ";
export const LAST_PLACE_EVENT_START = "2025-01-16 11:00:00";

function db(sql, params) {
    return cy.dbQuery(sql, params, { fixture: FILE }).then(({ error, rows }) => {
        expect(error).to.be.null;
        return rows;
    });
}

export function linkPlaceToEvents(placeId) {
    return db(
        `INSERT INTO events_event (event_title, event_start, event_end, inactive, location_id)
         VALUES (?, '2025-01-15 10:00:00', '2025-01-15 11:00:00', 0, ?),
                (?, ?, '2025-01-16 12:00:00', 1, ?)`,
        [`${PLACE_PREFIX}first event`, placeId, `${PLACE_PREFIX}inactive event`, LAST_PLACE_EVENT_START, placeId],
    ).then(({ insertId }) => insertId);
}

export function linkPlaceToEventType(placeId) {
    return db("INSERT INTO event_type_location_etl (etl_type_id, etl_location_id, etl_room) VALUES (1, ?, 'Sanctuary')", [
        placeId,
    ]);
}

export function clearPlaceEventReferences() {
    db(
        `DELETE etl FROM event_type_location_etl etl
         JOIN locations ON locations.location_id = etl.etl_location_id
         WHERE locations.location_name LIKE ?`,
        [`${PLACE_PREFIX}%`],
    );
    return db("DELETE FROM events_event WHERE event_title LIKE ?", [`${PLACE_PREFIX}%`]);
}

export function setPlacesTestEventPermission(enabled) {
    return db("UPDATE userconfig_ucfg SET ucfg_permission = ? WHERE ucfg_per_id = 95 AND ucfg_name = 'bAddEvent'", [
        enabled ? "TRUE" : "FALSE",
    ]);
}
