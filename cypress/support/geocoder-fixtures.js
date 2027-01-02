const FIXTURE = "cypress/support/geocoder-fixtures.js";
const KEY = "sLocationIQApiKey";

/**
 * Snapshot the raw config_cfg row for sLocationIQApiKey. Returns the stored
 * cfg_value string, or null when no row exists. GET /admin/api/system/config
 * masks password settings, so tests snapshot and restore through SQL.
 */
export function snapshotLocationIQApiKey() {
    return cy
        .dbQuery("SELECT cfg_value FROM config_cfg WHERE cfg_name = ?", [KEY], { fixture: FIXTURE })
        .then(({ error, rows }) => {
            expect(error).to.be.null;
            return rows.length > 0 ? rows[0].cfg_value : null;
        });
}

/**
 * Check whether sLocationIQApiKey holds a non-empty stored value without
 * returning or exposing the secret itself.
 */
export function hasStoredLocationIQApiKey() {
    return cy
        .dbQuery("SELECT (cfg_value <> '') AS has_key FROM config_cfg WHERE cfg_name = ?", [KEY], { fixture: FIXTURE })
        .then(({ error, rows }) => {
            expect(error).to.be.null;
            return rows.length > 0 && Number(rows[0].has_key) === 1;
        });
}

/**
 * Restore sLocationIQApiKey to the value returned by snapshotLocationIQApiKey().
 */
export function restoreLocationIQApiKey(previousValue) {
    if (previousValue === null) {
        return cy
            .dbQuery("DELETE FROM config_cfg WHERE cfg_name = ?", [KEY], { fixture: FIXTURE })
            .its("error")
            .should("be.null");
    }

    return cy
        .dbQuery(
            "INSERT INTO config_cfg (cfg_name, cfg_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE cfg_value = VALUES(cfg_value)",
            [KEY, previousValue],
            { fixture: FIXTURE },
        )
        .its("error")
        .should("be.null");
}
