const FILE = "cypress/support/event-reference-fixtures.js";

function query(sql, params) {
    return cy.dbQuery(sql, params, { fixture: FILE }).then(({ error, rows }) => {
        expect(error, error?.message).to.be.null;
        return rows;
    });
}

export function assignEventContacts(eventId, personId) {
    return query("UPDATE events_event SET primary_contact_person_id = ?, secondary_contact_person_id = ? WHERE event_id = ?", [personId, personId, eventId]);
}

export function createAssignedKiosk(eventId, name) {
    return query("INSERT INTO kioskdevice_kdev (kdev_Name) VALUES (?)", [name]).then(({ insertId }) =>
        query("INSERT INTO kioskassginment_kasm (kasm_kdevId, kasm_AssignmentType, kasm_EventId) VALUES (?, 1, ?)", [insertId, eventId]),
    );
}

export function removeAssignedKiosk(name) {
    return query("DELETE FROM kioskdevice_kdev WHERE kdev_Name = ?", [name]);
}
