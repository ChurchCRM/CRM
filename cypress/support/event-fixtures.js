const FILE = "cypress/support/event-fixtures.js";

/** Grants or removes bAddEvent for judith.matthews (95), who has no Finance permission. */
export const setNoFinanceAddEvent = (enabled) =>
    cy
        .dbQuery("UPDATE userconfig_ucfg SET ucfg_permission = ? WHERE ucfg_per_id = 95 AND ucfg_name = 'bAddEvent'", [enabled ? "TRUE" : "FALSE"], { fixture: FILE })
        .its("error")
        .should("eq", null);
