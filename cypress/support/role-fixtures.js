const FILE = "cypress/support/role-fixtures.js";

function db(sql, params) {
    return cy.dbQuery(sql, params, { fixture: FILE }).then(({ error }) => {
        expect(error, sql).to.be.null;
    });
}

/** Grant or remove one built-in role. The permission columns these flags used to live on are gone. */
export function setBuiltinRole(personId, roleKey, enabled) {
    const sql = enabled
        ? "INSERT IGNORE INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT ?, rol_ID, NOW() FROM role_rol WHERE rol_Key = ? AND rol_Kind = 'builtin'"
        : "DELETE uro FROM user_role_uro AS uro INNER JOIN role_rol AS r ON r.rol_ID = uro.uro_rol_ID WHERE uro.uro_usr_ID = ? AND r.rol_Key = ?";
    return db(sql, [personId, roleKey]);
}
