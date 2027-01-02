/// <reference types="cypress" />

import { inOwnCookieJar } from "../../support/cookie-jar";
import { absoluteUrl } from "../../support/urls";
import { finishRolesUpgrade, restoreRolesUpgrade, saveEditorRoles, setLegacySwitches } from "../../support/user-access";

// noperm.user (901) holds nothing, so each block gives it exactly one kind of access.
const STAFF = "zero-permission-staff";
const STAFF_ID = 901;
const ROLE = "Cy email settings role";
const MODE = "/admin/api/system/config/sAuthorizationMode";
const PREHEADER = "/admin/api/system/config/sEmailPreheader";

// The role's settings. Everything else on the page is administrator-only.
const DELEGATED_KEYS = ["bEnabledEmail", "iDoNotEmailPropertyId", "sEmailPreheader"];
const ADMIN_KEYS = [
    "sSMTPHost",
    "iSMTPTimeout",
    "sPHPMailerSMTPSecure",
    "bPHPMailerAutoTLS",
    "bSMTPAuth",
    "sSMTPUser",
    "sToEmailAddress",
    "bEnableDepositPostedNotification",
];

const CLOSED_KEYS = ["sChurchName", "sAuthorizationMode", "bEnableBirthdayEmails", "sChurchEmail", "sLastBirthdayEmailRunDate"];

const CLOSED_PAGES = [
    "/admin/system/users",
    "/admin/system/roles",
    "/admin/system/access/history",
    "/admin/system/backup",
    "/admin/import",
    "/admin/finance",
    "/admin/email/debug",
];

const config = (name) => `/admin/api/system/config/${name}`;

const submitForm = (page, action, fields) =>
    cy.request(page).then(({ body }) => {
        const token = Cypress.$(new DOMParser().parseFromString(body, "text/html")).find("#roleEditorForm input[name=csrf_token]").val();
        cy.request({
            method: "POST",
            url: action,
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: new URLSearchParams([["csrf_token", token], ...fields]).toString(),
            followRedirect: false,
        })
            .its("status")
            .should("eq", 302);
    });

const roleKeys = () => {
    cy.setupAdminSession({ forceLogin: true });
    return cy.request("/admin/system/roles").then(({ body }) =>
        Cypress.$(new DOMParser().parseFromString(body, "text/html"))
            .find('[data-cy="role"]')
            .filter((_, card) => card.textContent.includes(ROLE))
            .map((_, card) => card.dataset.role)
            .get(),
    );
};

const removeRole = () => {
    saveEditorRoles(STAFF_ID, []);
    roleKeys().then((keys) => {
        for (const key of keys) {
            submitForm(`/admin/system/roles/${key}/edit`, `/admin/system/roles/${key}/delete`, []);
        }
    });
};

const giveCustomRole = (area) => {
    removeRole();
    submitForm("/admin/system/roles/new", "/admin/system/roles/new", [
        ["name", ROLE],
        ["roles[]", area],
    ]);
    roleKeys().then(([key]) => saveEditorRoles(STAFF_ID, [key]));
};

// The church administrator's API key still has system.admin after the legacy switches are off.
// Headers are applied after the other options so a POST content type cannot drop the API key:
// without it the save is a 302 to the login page and the roles never change.
const saveRoles = (apiKeyName, personId, roles) =>
    inOwnCookieJar(() =>
        cy.readEnv(apiKeyName).then((apiKey) => {
            const request = ({ headers = {}, ...options } = {}) =>
                cy.request({
                    url: absoluteUrl(`/admin/system/users/${personId}/edit`),
                    withCredentials: false,
                    followRedirect: false,
                    ...options,
                    headers: { "x-api-key": apiKey, ...headers },
                });

            return request().then(({ status, body }) => {
                expect(status).to.eq(200);
                const userName = String(
                    Cypress.$(new DOMParser().parseFromString(body, "text/html")).find("#userEditorForm #UserName").val(),
                );
                const fields = new URLSearchParams([["UserName", userName]]);
                roles.forEach((role) => fields.append("roles[]", role));
                return request({
                    method: "POST",
                    headers: { "Content-Type": "application/x-www-form-urlencoded" },
                    body: fields.toString(),
                }).then(({ status: saved, headers: savedHeaders }) => {
                    expect(saved, "user editor save").to.eq(302);
                    expect(savedHeaders.location, "user editor save").to.include("/admin/system/users");
                });
            });
        }),
    );

const roundTrip = (persona, keys = DELEGATED_KEYS) => {
    for (const name of keys) {
        cy.personaAPICall(persona, "GET", config(name), null, 200).then(({ body }) => {
            cy.personaAPICall(persona, "POST", config(name), { value: String(body.value) }, 200);
        });
    }
};

const adminRoundTrip = (persona) => {
    roundTrip(persona, [...DELEGATED_KEYS, ...ADMIN_KEYS]);
    cy.personaAPICall(persona, "POST", config("sSMTPPass"), { value: "" }, 200).its("body.value").should("eq", "");
};

// A form post from the role cannot change the SMTP server, whatever the body says. It sends the
// values the page would send, so the settings it may change keep their stored values.
const ignoresAdminOnlyFields = (persona) => {
    const read = (name) => cy.personaAPICall("core-administrator", "GET", config(name), null, 200).its("body.value");
    read("sSMTPHost").then((host) =>
        read("bEnabledEmail").then((enabled) =>
            read("iDoNotEmailPropertyId").then((property) =>
                read("sEmailPreheader").then((preheader) => {
                    const body = {
                        sSMTPHost: "mail.example.test",
                        sEmailPreheader: String(preheader ?? ""),
                        iDoNotEmailPropertyId: String(property ?? ""),
                    };
                    if (String(enabled) === "1") {
                        body.bEnabledEmail = "1";
                    }
                    cy.setupPersonaSession(persona, { forceLogin: true });
                    cy.request({ url: "/admin/email", method: "POST", form: true, body, followRedirect: false }).its("status").should("eq", 303);
                    read("sSMTPHost").should("eq", host);
                    read("bEnabledEmail").should("eq", enabled);
                    read("iDoNotEmailPropertyId").should("eq", property);
                }),
            ),
        ),
    );
};

const refusedApis = (persona) => {
    for (const name of ADMIN_KEYS) {
        cy.personaAPICall(persona, "GET", config(name), null, 403);
        cy.personaAPICall(persona, "POST", config(name), { value: "mail.example.test" }, 403);
    }
    cy.personaAPICall(persona, "POST", PREHEADER, { value: "closed" }, 403);
    closedApis(persona);
};

const menu = ({ settings, log = false }) => {
    cy.visit("/people/dashboard");
    if (settings) {
        cy.get("#sidebar-menu a[href$='admin/email']").should("have.length", 1);
    } else {
        cy.get("#sidebar-menu a[href$='admin/email']").should("not.exist");
    }
    if (log) {
        cy.get("#sidebar-menu a[href$='admin/email/log']").should("have.length", 1);
    } else {
        cy.get("#sidebar-menu a[href$='admin/email/log']").should("not.exist");
    }
    cy.get("#sidebar-menu a[href$='admin/email/debug']").should("not.exist");
};

const savePage = ({ limited = false } = {}) => {
    cy.visit("/admin/email");
    cy.get("#email-settings-form").should("exist");
    if (limited) {
        cy.get(".page-header a[href$='/admin/email/log'], .page-header a[href$='/admin/email/debug']").should("not.exist");
        cy.get("#sSMTPHost, #bSMTPAuth, #sToEmailAddress, #bEnableDepositPostedNotification").should("not.exist");
    } else {
        cy.get(".page-header a[href$='/admin/email/debug']").should("exist");
        cy.get("#sSMTPHost").should("exist");
    }
    cy.get("#sEmailPreheader")
        .invoke("val")
        .then((current) => {
            const next = current === "Office inbox preview" ? "Inbox preview for the office" : "Office inbox preview";
            cy.get("#sEmailPreheader").clear().type(next);
            cy.get("#email-settings-form").submit();
            cy.contains("Email settings saved successfully", { timeout: 10000 }).should("be.visible");
            cy.reload();
            cy.get("#sEmailPreheader").should("have.value", next);
            if (current === "") {
                cy.get("#sEmailPreheader").clear();
            } else {
                cy.get("#sEmailPreheader").clear().type(String(current));
            }
            cy.get("#email-settings-form").submit();
            cy.contains("Email settings saved successfully", { timeout: 10000 }).should("be.visible");
            cy.get("#sEmailPreheader").should("have.value", current);
        });
};

const refusedPages = (persona, pages) => {
    cy.setupPersonaSession(persona, { forceLogin: true });
    cy.request({ url: "/admin/email", method: "POST", form: true, body: { sEmailPreheader: "should-not-save", iSMTPTimeout: "10" }, followRedirect: false })
        .its("headers.location")
        .should("include", "/v2/access-denied");
    for (const path of pages) {
        cy.visit(path);
        cy.location("pathname").should("match", /\/v2\/access-denied$/);
    }
};

const settingsOnly = (persona) => {
    roundTrip(persona);
    closedApis(persona);
    cy.setupPersonaSession(persona, { forceLogin: true });
    menu({ settings: true });
    savePage({ limited: true });
    ignoresAdminOnlyFields(persona);
    for (const path of [...CLOSED_PAGES, "/admin/email/log"]) {
        cy.visit(path);
        cy.location("pathname").should("match", /\/v2\/access-denied$/);
    }
};

describe("Who can change email settings", () => {
    let originalPreheader;

    before(() => {
        cy.personaAPICall("core-administrator", "GET", PREHEADER, null, 200).then(({ body }) => {
            originalPreheader = String(body.value);
        });
    });

    afterEach(() => {
        cy.then(() => {
            if (originalPreheader !== undefined) {
                cy.personaAPICall("core-administrator", "POST", PREHEADER, { value: originalPreheader }, 200);
            }
        });
    });

    after(removeRole);

    it("refuses a login with no role, on the server and in the menu", () => {
        removeRole();
        refusedApis(STAFF);
        refusedPages(STAFF, ["/admin/email", "/admin/email/log", ...CLOSED_PAGES]);
        menu({ settings: false });
    });

    it("lets a login still on the administrator switch open and save email settings", () => {
        removeRole();
        setLegacySwitches(STAFF_ID, { admin: true });
        adminRoundTrip(STAFF);
        cy.setupPersonaSession(STAFF, { forceLogin: true });
        cy.visit("/admin/email");
        cy.get("#email-settings-form").should("exist");
        cy.get("#sidebar-menu a[href$='admin/email']").should("exist");
        savePage();
        cy.visit("/admin/system/users");
        cy.location("pathname").should("match", /\/admin\/system\/users$/);
        setLegacySwitches(STAFF_ID, { admin: false });
        refusedApis(STAFF);
        refusedPages(STAFF, ["/admin/email"]);
    });

    it("opens and saves Email Settings with only that area, and nothing else in admin", () => {
        giveCustomRole("email.settings");
        settingsOnly(STAFF);
    });

    it("refuses a role that can email people", () => {
        giveCustomRole("email");
        refusedApis(STAFF);
        refusedPages(STAFF, ["/admin/email", "/admin/email/log", "/admin/email/debug"]);
        menu({ settings: false });
    });

    it("refuses a role that can read the email log", () => {
        giveCustomRole("email.log");
        refusedApis(STAFF);
        cy.setupPersonaSession(STAFF, { forceLogin: true });
        menu({ settings: false, log: true });
        cy.visit("/admin/email/log");
        cy.get("#email-log-table").should("exist");
        cy.visit("/admin/email");
        cy.location("pathname").should("match", /\/v2\/access-denied$/);
        cy.visit("/admin/email/debug");
        cy.location("pathname").should("match", /\/v2\/access-denied$/);
    });

    describe("on roles only", () => {
        let switches;
        let settingsRoleKey;

        // Create the role while the church administrator can still open the role editor.
        before(() => {
            removeRole();
            submitForm("/admin/system/roles/new", "/admin/system/roles/new", [
                ["name", ROLE],
                ["roles[]", "email.settings"],
            ]);
            roleKeys().then((keys) => {
                expect(keys, "email settings role").to.have.length(1);
                settingsRoleKey = keys[0];
            });
        });

        beforeEach(() => finishRolesUpgrade().then((state) => (switches = state)));
        afterEach(() => cy.then(() => switches && restoreRolesUpgrade(switches)));

        const rolesOnly = () => cy.personaAPICall("core-administrator", "POST", MODE, { value: "roles-only" });

        it("keeps Email Settings for that role, and for the Church Administrator", () => {
            rolesOnly();
            saveRoles("coreadmin.api.key", STAFF_ID, [settingsRoleKey]);
            settingsOnly(STAFF);
            adminRoundTrip("core-administrator");
            cy.setupPersonaSession("core-administrator", { forceLogin: true });
            cy.visit("/admin/email");
            cy.get("#email-settings-form").should("exist");
        });

        it("refuses the same login once that role is removed", () => {
            rolesOnly();
            saveRoles("coreadmin.api.key", STAFF_ID, []);
            refusedApis(STAFF);
            refusedPages(STAFF, ["/admin/email", "/admin/email/log", ...CLOSED_PAGES]);
            menu({ settings: false });
        });

        // The editor offers Church Administrator. Legacy Administrator stays on the old admin switch.
        it("lets Church Administrator change email settings and the rest of admin", () => {
            rolesOnly();
            saveRoles("coreadmin.api.key", STAFF_ID, ["administrator"]);
            adminRoundTrip(STAFF);
            cy.setupPersonaSession(STAFF, { forceLogin: true });
            savePage();
            cy.visit("/admin/system/users");
            cy.location("pathname").should("match", /\/admin\/system\/users$/);
            cy.visit("/admin/email/debug");
            cy.location("pathname").should("match", /\/admin\/email\/debug$/);
        });
    });
});
