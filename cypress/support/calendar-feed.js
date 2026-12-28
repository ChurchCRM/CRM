export function seedLegacyEventCap() {
    return cy.dbQuery(
        "REPLACE INTO config_cfg (cfg_name, cfg_value) VALUES ('iCalendarFeedMaxEvents', '1')",
        [],
        { fixture: "cypress/support/calendar-feed.js" },
    ).its("error").should("be.null");
}
