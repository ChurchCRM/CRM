import { inOwnCookieJar } from "./cookie-jar";
import { absoluteUrl } from "./urls";

const FILE = "cypress/support/user-access.js";

const COLUMNS = {
    admin: "usr_Admin",
    addRecords: "usr_AddRecords",
    editRecords: "usr_EditRecords",
    manageGroups: "usr_ManageGroups",
    notes: "usr_Notes",
    finance: "usr_Finance",
    manageMinistries: "usr_ManageMinistries",
    manageMyMinistries: "usr_ManageMyMinistries",
};

/**
 * Turns legacy permission switches on or off. The user editor only replaces
 * them with roles, so no route turns one on.
 *
 * @param {number} personId
 * @param {Partial<Record<keyof typeof COLUMNS, boolean>>} switches
 */
export function setLegacySwitches(personId, switches) {
    const names = Object.keys(switches);
    const sql = `UPDATE user_usr SET ${names.map((name) => `${COLUMNS[name]} = ?`).join(", ")} WHERE usr_per_ID = ?`;
    return cy
        .dbQuery(sql, [...names.map((name) => (switches[name] ? 1 : 0)), personId], { fixture: FILE })
        .then(({ error }) => expect(error, sql).to.eq(null));
}

const SWITCH_COLUMNS = [...Object.values(COLUMNS), "usr_DeleteRecords", "usr_ManageFundraisers"];
const CONFIG_SWITCHES = "ucfg_name IN ('bAddEvent', 'bEmailMailto')";
const run = (sql, params = []) =>
    cy.dbQuery(sql, params, { fixture: FILE }).then(({ error, rows }) => {
        expect(error, sql).to.eq(null);
        return rows;
    });

/** Sets Roles Only while preserving the seeded V1 switches for authorization tests. */
export function useRolesOnly() {
    return run("REPLACE INTO config_cfg (cfg_name, cfg_value) VALUES ('sAuthorizationMode', 'roles-only')");
}

export function useBothPermissionModels() {
    return run("DELETE FROM config_cfg WHERE cfg_name = 'sAuthorizationMode'");
}

/** Turns every login's legacy switches off, and yields what restoreRolesUpgrade() needs. */
export function finishRolesUpgrade() {
    return run(`SELECT usr_per_ID, ${SWITCH_COLUMNS.join(", ")} FROM user_usr`).then((users) =>
        run(`SELECT ucfg_per_id, ucfg_name, ucfg_permission FROM userconfig_ucfg WHERE ${CONFIG_SWITCHES}`).then((config) => {
            run(`UPDATE user_usr SET ${SWITCH_COLUMNS.map((column) => `${column} = 0`).join(", ")}`);
            run(`UPDATE userconfig_ucfg SET ucfg_permission = 'FALSE' WHERE ${CONFIG_SWITCHES}`);
            return cy.then(() => ({ users, config }));
        }),
    );
}

/** Puts the switches back and returns the church to both permission models, which the app refuses to do. */
export function restoreRolesUpgrade({ users, config }) {
    useBothPermissionModels();
    for (const user of users) {
        run(`UPDATE user_usr SET ${SWITCH_COLUMNS.map((column) => `${column} = ?`).join(", ")} WHERE usr_per_ID = ?`, [
            ...SWITCH_COLUMNS.map((column) => user[column]),
            user.usr_per_ID,
        ]);
    }
    for (const row of config) {
        run("UPDATE userconfig_ucfg SET ucfg_permission = ? WHERE ucfg_per_id = ? AND ucfg_name = ?", [row.ucfg_permission, row.ucfg_per_id, row.ucfg_name]);
    }
}

const editorRequest = (personId, { headers = {}, ...options } = {}) =>
    cy.rememberTestEnv(["admin.api.key"]).then(() =>
        cy.request({
            url: absoluteUrl(`/admin/system/users/${personId}/edit`),
            headers: { "x-api-key": Cypress.testEnv("admin.api.key"), ...headers },
            withCredentials: false,
            followRedirect: false,
            ...options,
        }),
    );

const parseAccess = (body) => {
    const form = Cypress.$(new DOMParser().parseFromString(body, "text/html")).find("#userEditorForm");
    const held = (name) =>
        form
            .find(`input[name="${name}"]`)
            .filter((_, input) => input.type === "hidden" || input.checked)
            .map((_, input) => input.value)
            .get()
            .sort();
    const legacy = form
        .find("[data-legacy]")
        .map((_, badge) => badge.dataset.legacy)
        .get()
        .sort();
    return { userName: String(form.find("#UserName").val()), roles: held("roles[]"), legacy };
};

/**
 * The roles and legacy switches the user editor shows as held, read as the
 * church administrator in a cookie jar of its own.
 *
 * @returns {Cypress.Chainable<{ userName: string, roles: string[], legacy: string[] }>}
 */
export function editorAccess(personId) {
    let access;
    inOwnCookieJar(() =>
        editorRequest(personId).then(({ status, body }) => {
            expect(status).to.eq(200);
            access = parseAccess(body);
        }),
    );
    return cy.then(() => access);
}

/**
 * Saves the user editor as the church administrator with these roles, which
 * turns every legacy switch off.
 */
export function saveEditorRoles(personId, roles) {
    return inOwnCookieJar(() =>
        editorRequest(personId).then(({ body }) => {
            const fields = new URLSearchParams([["UserName", parseAccess(body).userName]]);
            roles.forEach((role) => fields.append("roles[]", role));
            editorRequest(personId, {
                method: "POST",
                headers: { "Content-Type": "application/x-www-form-urlencoded" },
                body: fields.toString(),
            })
                .its("status")
                .should("eq", 302);
        }),
    );
}
