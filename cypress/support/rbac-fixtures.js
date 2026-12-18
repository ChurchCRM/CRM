const FILE = "cypress/support/rbac-fixtures.js";
const USER_ID = 901;
const createdRoleIds = [];

function db(sql, params = []) {
    return cy.dbQuery(sql, params, { fixture: FILE }).then(({ error, rows }) => {
        expect(error).to.be.null;
        return rows;
    });
}

export function assignCoreAdministratorWithNotes() {
    for (const role of ["administrator", "notes"]) {
        db("INSERT IGNORE INTO role_rol (rol_Key, rol_Name, rol_Kind) VALUES (?, ?, 'builtin')", [role, role]).then((result) => {
            if (result.affectedRows === 1) {
                createdRoleIds.push(result.insertId);
            }
        });
        db(
            "INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT ?, rol_ID, NOW() FROM role_rol WHERE rol_Key = ?",
            [USER_ID, role],
        ).its("affectedRows").should("eq", 1);
    }
}

export function removeCoreAdministratorWithNotes() {
    db(
        "DELETE FROM user_role_uro WHERE uro_usr_ID = ? AND uro_rol_ID IN (SELECT rol_ID FROM role_rol WHERE rol_Key IN ('administrator', 'notes'))",
        [USER_ID],
    );
    for (const id of createdRoleIds) {
        db("DELETE FROM role_rol WHERE rol_ID = ?", [id]);
    }
    createdRoleIds.length = 0;
}
