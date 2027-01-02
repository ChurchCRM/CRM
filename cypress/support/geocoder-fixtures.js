const FIXTURE = "cypress/support/geocoder-fixtures.js";
const SETTINGS = ["plugin.optional-geocoders.enabled", "plugin.optional-geocoders.locationIqApiKey"];

export function snapshotGeocodingPlugin() {
    return cy
        .dbQuery("SELECT cfg_name, cfg_value FROM config_cfg WHERE cfg_name IN (?, ?)", SETTINGS, { fixture: FIXTURE })
        .then(({ error, rows }) => {
            expect(error).to.be.null;
            return Object.fromEntries(rows.map(({ cfg_name, cfg_value }) => [cfg_name, cfg_value]));
        });
}

export function restoreGeocodingPlugin(saved) {
    cy.dbQuery("DELETE FROM config_cfg WHERE cfg_name IN (?, ?)", SETTINGS, { fixture: FIXTURE })
        .its("error")
        .should("be.null");
    Object.entries(saved).forEach(([name, value]) => {
        cy.dbQuery("INSERT INTO config_cfg (cfg_name, cfg_value) VALUES (?, ?)", [name, value], { fixture: FIXTURE })
            .its("error")
            .should("be.null");
    });
}
