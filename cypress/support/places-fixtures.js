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

export function clearPlaceEventReferences() {
    return db("DELETE FROM events_event WHERE event_title LIKE ?", [`${PLACE_PREFIX}%`]);
}

export function setPlacesTestEventPermission(enabled) {
    const sql = enabled
        ? "INSERT IGNORE INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 95, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'events.add' AND rol_Kind = 'builtin'"
        : "DELETE uro FROM user_role_uro AS uro INNER JOIN role_rol AS r ON r.rol_ID = uro.uro_rol_ID WHERE uro.uro_usr_ID = 95 AND r.rol_Key = 'events.add'";
    return db(sql);
}
