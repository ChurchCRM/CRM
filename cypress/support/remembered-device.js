// Remembered-device state no route shows (#10463, #10878, design §6.2).
const FILE = "cypress/support/remembered-device.js";

const rows = (sql, params, what) =>
    cy.dbQuery(sql, params, { fixture: FILE }).then(({ error, rows: result }) => {
        expect(error, what).to.eq(null);
        return result;
    });

// Ends the grace of the tokens a person's remembered devices replaced, so a
// spec need not wait out the minute. It moves the replacement back a day; the
// server still decides what an ended grace means.
Cypress.Commands.add("endDeviceTokenGrace", (personId) =>
    rows(
        `UPDATE person_device_token_pdt pdt
           JOIN person_device_pdv pdv ON pdv.pdv_ID = pdt.pdt_pdv_ID
            SET pdt.pdt_ReplacedAt = pdt.pdt_ReplacedAt - INTERVAL 1 DAY
          WHERE pdv.pdv_per_ID = ?`,
        [personId],
        "ending the device token grace",
    ).then(() => undefined),
);

Cypress.Commands.add("rememberedDevices", (personId) =>
    rows("SELECT * FROM person_device_pdv WHERE pdv_per_ID = ? ORDER BY pdv_ID", [personId], "reading the remembered devices"),
);

Cypress.Commands.add("replacedDeviceTokens", (personId) =>
    rows(
        `SELECT pdt.* FROM person_device_token_pdt pdt
           JOIN person_device_pdv pdv ON pdv.pdv_ID = pdt.pdt_pdv_ID
          WHERE pdv.pdv_per_ID = ?
          ORDER BY pdt.pdt_ReplacedAt`,
        [personId],
        "reading the replaced device tokens",
    ),
);
