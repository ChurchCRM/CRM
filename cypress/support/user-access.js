import { inOwnCookieJar } from "./cookie-jar";
import { absoluteUrl } from "./urls";

const FILE = "cypress/support/user-access.js";

const COLUMNS = {
    admin: "usr_Admin",
    addRecords: "usr_AddRecords",
    editRecords: "usr_EditRecords",
    notes: "usr_Notes",
    finance: "usr_Finance",
    manageMinistries: "usr_ManageMinistries",
    manageMyMinistries: "usr_ManageMyMinistries",
};

/**
 * Turns legacy permission switches on or off. The user editor only removes a
 * switch, so no route turns one on.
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
    return { userName: String(form.find("#UserName").val()), roles: held("roles[]"), legacy: held("legacy[]") };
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
 * Saves the user editor as the church administrator with these roles. Legacy
 * switches stay as they are unless `legacy` lists the ones to keep.
 */
export function saveEditorRoles(personId, roles, legacy = null) {
    return inOwnCookieJar(() =>
        editorRequest(personId).then(({ body }) => {
            const current = parseAccess(body);
            const fields = new URLSearchParams([["UserName", current.userName]]);
            roles.forEach((role) => fields.append("roles[]", role));
            (legacy ?? current.legacy).forEach((key) => fields.append("legacy[]", key));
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
