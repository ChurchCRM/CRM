const FILE = "cypress/support/rbac-fixtures.js";
const USER_ID = 901;
const ROLE_KEY = "custom-cypress-system-only";
const GRANTS = ["system.admin", "notes.read", "notes.create"];

function db(sql, params = []) {
    return cy.dbQuery(sql, params, { fixture: FILE }).then(({ error, rows }) => {
        expect(error).to.be.null;
        return rows;
    });
}

export function assignSystemAdministratorWithNotes() {
    removeSystemAdministratorWithNotes();
    db("INSERT INTO role_rol (rol_Key, rol_Name, rol_Kind) VALUES (?, 'Cypress system only', 'custom')", [ROLE_KEY]).then(({ insertId }) => {
        for (const permission of GRANTS) {
            db("INSERT INTO role_grant_rgr (rgr_rol_ID, rgr_Permission, rgr_Scope) VALUES (?, ?, 'all')", [insertId, permission]);
        }
        db("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) VALUES (?, ?, NOW())", [USER_ID, insertId]);
    });
}

export function removeSystemAdministratorWithNotes() {
    db("DELETE FROM user_role_uro WHERE uro_rol_ID IN (SELECT rol_ID FROM role_rol WHERE rol_Key = ?)", [ROLE_KEY]);
    db("DELETE FROM role_grant_rgr WHERE rgr_rol_ID IN (SELECT rol_ID FROM role_rol WHERE rol_Key = ?)", [ROLE_KEY]);
    db("DELETE FROM role_rol WHERE rol_Key = ?", [ROLE_KEY]);
}
