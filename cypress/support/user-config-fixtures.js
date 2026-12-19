const FILE = "cypress/support/user-config-fixtures.js";

function db(sql) {
    return cy.dbQuery(sql, [], { fixture: FILE }).then(({ error }) => {
        expect(error, sql).to.be.null;
    });
}

/** Default rows for the user-config permission spec. bAddEvent and bEmailMailto left with the role cutover. */
export function installUserConfigPermissionFixtures() {
    return db("DELETE FROM userconfig_ucfg WHERE ucfg_name IN ('cypressProtectedSetting', 'cypressEditableSetting')").then(() =>
        db(
            "INSERT INTO userconfig_ucfg (ucfg_per_id, ucfg_id, ucfg_name, ucfg_value, ucfg_type, ucfg_tooltip, ucfg_permission, ucfg_cat) " +
                "VALUES (0, 9001, 'cypressProtectedSetting', '', 'text', '', 'FALSE', ''), " +
                "(0, 9002, 'cypressEditableSetting', '1', 'text', '', 'TRUE', '')",
        ),
    );
}

export function removeUserConfigPermissionFixtures() {
    return db("DELETE FROM userconfig_ucfg WHERE ucfg_name IN ('cypressProtectedSetting', 'cypressEditableSetting')");
}
