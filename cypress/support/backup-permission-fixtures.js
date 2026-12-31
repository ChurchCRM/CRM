const FILE = "cypress/support/backup-permission-fixtures.js";
const ROLE = "custom-cy-admin-without-backup";

const run = (sql, params = []) => cy.dbQuery(sql, params, { fixture: FILE }).its("error").should("eq", null);

/** Gives a login a custom role that administers without backup and restore, which no role form offers yet. */
export const giveAdminWithoutBackup = (userId) => {
    removeAdminWithoutBackup();
    run("INSERT INTO role_rol (rol_Key, rol_Name, rol_Kind) VALUES (?, 'Cy admin without backup', 'custom')", [ROLE]);
    run("INSERT INTO role_grant_rgr (rgr_rol_ID, rgr_Permission, rgr_Scope) SELECT rol_ID, 'system.admin', 'all' FROM role_rol WHERE rol_Key = ?", [ROLE]);
    run("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT ?, rol_ID, NOW() FROM role_rol WHERE rol_Key = ?", [userId, ROLE]);
};

export const removeAdminWithoutBackup = () => {
    run("DELETE uro FROM user_role_uro uro JOIN role_rol ON uro_rol_ID = rol_ID WHERE rol_Key = ?", [ROLE]);
    run("DELETE rgr FROM role_grant_rgr rgr JOIN role_rol ON rgr_rol_ID = rol_ID WHERE rol_Key = ?", [ROLE]);
    run("DELETE FROM role_rol WHERE rol_Key = ?", [ROLE]);
};
