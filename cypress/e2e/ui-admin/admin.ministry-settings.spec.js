/// <reference types="cypress" />

import { saveEditorRoles, useBothPermissionModels, useRolesOnly } from "../../support/user-access";

/**
 * Admin → Ministry Settings (epic #9701; product-owner decision 2026-09-18).
 *
 * The reminder lead time has ONE home, this page. Proved here:
 *
 *   1. the page is in the Admin menu and renders its settings and delivery
 *      health;
 *   2. the settings are no longer on the System Settings page;
 *   3. the Ministry Dashboard has no settings strip any more, only the
 *      notification card with a link back here;
 *   4. staff without permission are turned away;
 *   5. D31: the scheduling horizon and the default event type are set here,
 *      and the last schedule top-up is shown with what it made;
 *   6. the unfilled-position alert has a lead time of its own (#10526) and a
 *      daily batch time (#10529).
 *
 * Order inside every hook is API setup → fresh login → cy.visit(), because
 * cy.request() rotates the PHP session cookie (cypress-testing.md).
 */

const LEAD_URL = "/admin/api/system/config/iVolunteerReminderLeadHours";
const GAP_LEAD_URL = "/admin/api/system/config/iVolunteerGapAlertLeadHours";
const BATCH_TIME_URL = "/admin/api/system/config/sVolunteerGapAlertBatchTime";
const HORIZON_URL = "/admin/api/system/config/iVolunteerSchedulingHorizonWeeks";
const DEFAULT_TYPE_URL = "/admin/api/system/config/iVolunteerDefaultEventTypeId";
const PAGE_URL = "/admin/ministry-settings";

let originalLead = "48";
let originalGapLead = "48";
let originalBatchTime = "07:00";

function freshAdminLogin() {
    cy.clearCookies();
    cy.visit("/session/begin");
    cy.get("input[name=User]").type(Cypress.testEnv("admin.username"));
    cy.get("input[name=Password]").type(Cypress.testEnv("admin.password") + "{enter}");
    // One retry: under CI load the submit occasionally lands back on the login
    // page although the server logged the login (a lost cookie on the redirect).
    cy.url().then((url) => {
        if (/\/admin\/$|\/session\/begin$/.test(new URL(url).pathname)) {
            cy.get("input[name=User]").clear().type(Cypress.testEnv("admin.username"));
            cy.get("input[name=Password]").clear().type(Cypress.testEnv("admin.password") + "{enter}");
        }
    });
    cy.location("pathname").should("not.match", /\/admin\/$/);
}

function freshStandardLogin() {
    cy.clearCookies();
    cy.visit("/session/begin");
    cy.get("input[name=User]").type(Cypress.testEnv("standard.username"));
    cy.get("input[name=Password]").type(Cypress.testEnv("standard.password") + "{enter}");
    // One retry: under CI load the submit occasionally lands back on the login
    // page although the server logged the login (a lost cookie on the redirect).
    cy.url().then((url) => {
        if (/\/admin\/$|\/session\/begin$/.test(new URL(url).pathname)) {
            cy.get("input[name=User]").clear().type(Cypress.testEnv("standard.username"));
            cy.get("input[name=Password]").clear().type(Cypress.testEnv("standard.password") + "{enter}");
        }
    });
    cy.location("pathname").should("not.match", /\/admin\/$/);
}

function adminApi(method, url, body, expectedStatus = 200) {
    return cy.makePrivateAdminAPICall(method, url, body, expectedStatus);
}

before(() => {
    cy.rememberTestEnv(["admin.username", "admin.password", "standard.username", "standard.password"]);
});

describe("Admin → Ministry Settings", () => {
    before(() => {
        adminApi("GET", LEAD_URL, null, 200).then((resp) => {
            originalLead = String(resp.body.value ?? resp.body.Value ?? "48");
        });
        adminApi("GET", GAP_LEAD_URL, null, 200).then((resp) => {
            originalGapLead = String(resp.body.value ?? resp.body.Value ?? "48");
        });
        adminApi("GET", BATCH_TIME_URL, null, 200).then((resp) => {
            originalBatchTime = String(resp.body.value ?? resp.body.Value ?? "07:00");
        });
    });

    after(() => {
        adminApi("POST", LEAD_URL, { value: originalLead }, 200);
        adminApi("POST", GAP_LEAD_URL, { value: originalGapLead }, 200);
        adminApi("POST", BATCH_TIME_URL, { value: originalBatchTime }, 200);
        adminApi("POST", HORIZON_URL, { value: "8" }, 200);
        adminApi("POST", DEFAULT_TYPE_URL, { value: "" }, 200);
    });

    it("is in the Admin menu and renders the settings and delivery health", () => {
        freshAdminLogin();
        cy.visit(PAGE_URL);

        cy.get('a[href$="/admin/ministry-settings"]').should("exist");
        cy.get(".page-title, h2").should("contain", "Ministry Settings");
        cy.get("#ministrySettingsPanel input[name='iVolunteerReminderLeadHours']").should("have.value", originalLead);
        cy.get("#ministrySettingsPanel input[name='iVolunteerGapAlertLeadHours']").should("have.value", originalGapLead);

        cy.get("#ministry-delivery-card").should("be.visible");
        cy.get("#ministry-failed-count").should("exist");
        cy.get("#ministry-pending-count").should("exist");
        cy.get("#ministry-cron-hint").should("contain", "timerjobs");
        // "Run background jobs now" forces a run past the minimum interval and
        // reloads with a fresh "last ran" time (2026-09-18).
        cy.intercept("POST", "**/api/background/timerjobs").as("run");
        cy.get("#ministry-run-jobs-btn").should("be.visible").click();
        cy.wait("@run").its("response.body.ran").should("eq", true);
        cy.get("#ministry-last-run", { timeout: 10000 }).should("not.contain", "never");
        // The header offers the dashboard.
        cy.get('a[href$="/ministries/dashboard"]').should("exist");
    });

    it("sets the scheduling horizon and the default event type, and shows the last top-up (D31)", () => {
        adminApi("POST", HORIZON_URL, { value: "8" }, 200);
        adminApi("POST", DEFAULT_TYPE_URL, { value: "" }, 200);
        cy.dbQuery("DELETE FROM config_cfg WHERE cfg_name IN ('sLastVolunteerTopUpRunDate', 'sLastVolunteerTopUpResult')");
        freshAdminLogin();
        cy.visit(PAGE_URL);

        cy.get("#ministrySettingsPanel input[name='iVolunteerSchedulingHorizonWeeks']")
            .should("have.value", "8")
            .and("have.attr", "min", "1")
            .and("have.attr", "max", "52");
        cy.get("#ministrySettingsPanel select[name='iVolunteerDefaultEventTypeId']").should("have.value", "");
        cy.get("#ministrySettingsPanel select[name='iVolunteerDefaultEventTypeId'] option").first().should("have.text", 'Not set: use "Other"');
        cy.get("#ministrySettingsPanel select[name='iVolunteerDefaultEventTypeId']")
            .should("contain", "Church Service")
            .and("contain", "Other")
            .and("contain", "Sunday School");
        cy.get("#ministry-topup-last-run").should("have.text", "never");
        cy.get("#ministry-topup-hint").should("contain", "up to 8 weeks ahead").and("contain", "default volunteer");

        cy.get("#ministrySettingsPanel input[name='iVolunteerSchedulingHorizonWeeks']").should("be.enabled").clear().type("10");
        cy.get("#ministrySettingsPanel select[name='iVolunteerDefaultEventTypeId']").select("Church Service");
        cy.get("#ministrySettingsPanel .settings-panel-save").click();
        cy.get("#ministry-topup-hint", { timeout: 10000 }).should("contain", "up to 10 weeks ahead");
        adminApi("GET", HORIZON_URL, null, 200).its("body.value").should("eq", "10");
        adminApi("GET", DEFAULT_TYPE_URL, null, 200).its("body.value").should("eq", "1");

        freshAdminLogin();
        // The page's own footer posts the same endpoint on load, rate limited; wait for the button's.
        cy.intercept("POST", "**/api/background/timerjobs", (req) => {
            if (JSON.stringify(req.body ?? "").includes("force")) {
                req.alias = "forcedRun";
            }
        });
        cy.visit(PAGE_URL);
        cy.get("#ministry-run-jobs-btn").click();
        cy.wait("@forcedRun").its("response.body.ran").should("eq", true);
        cy.get("#ministry-topup-last-run", { timeout: 10000 }).should("not.have.text", "never");
        cy.get("#ministry-topup-created").invoke("text").should("match", /— \d+ new occurrences?$/);
    });

    it("sets the unfilled-position alert lead time apart from the reminder lead (#10526)", () => {
        adminApi("POST", LEAD_URL, { value: "48" }, 200);
        adminApi("POST", GAP_LEAD_URL, { value: "48" }, 200);
        freshAdminLogin();
        cy.visit(PAGE_URL);

        cy.get("#ministrySettingsPanel input[name='iVolunteerGapAlertLeadHours']")
            .should("have.value", "48")
            .and("have.attr", "min", "0")
            .closest(".mb-3")
            .should("contain", "Unfilled-position alert lead time (hours)")
            .find(".setting-hint")
            .invoke("attr", "aria-label")
            .should("contain", "reminders are not affected");

        cy.intercept("POST", "**/admin/api/system/config/iVolunteerGapAlertLeadHours").as("saveGapLead");
        cy.get("#ministrySettingsPanel input[name='iVolunteerGapAlertLeadHours']").should("be.enabled").clear().type("168");
        cy.get("#ministrySettingsPanel .settings-panel-save").click();
        cy.wait("@saveGapLead").its("response.statusCode").should("eq", 200);
        adminApi("GET", GAP_LEAD_URL, null, 200).its("body.value").should("eq", "168");
        adminApi("GET", LEAD_URL, null, 200).its("body.value").should("eq", "48");
    });

    it("sets the time of the daily unfilled-position email (#10529)", () => {
        adminApi("POST", BATCH_TIME_URL, { value: "07:00" }, 200);
        freshAdminLogin();
        cy.visit(PAGE_URL);

        cy.get("#ministrySettingsPanel input[name='sVolunteerGapAlertBatchTime']")
            .should("have.attr", "type", "time")
            .and("have.value", "07:00")
            .closest(".mb-3")
            .should("contain", "Daily unfilled-position email time")
            .find(".setting-hint")
            .invoke("attr", "aria-label")
            .should("contain", "lead time plus 24 hours");

        cy.intercept("POST", "**/admin/api/system/config/sVolunteerGapAlertBatchTime").as("saveBatchTime");
        cy.get("#ministrySettingsPanel input[name='sVolunteerGapAlertBatchTime']").should("be.enabled").clear().type("06:30");
        cy.get("#ministrySettingsPanel .settings-panel-save").click();
        cy.wait("@saveBatchTime").its("request.body.value").should("eq", "06:30");
        adminApi("GET", BATCH_TIME_URL, null, 200).its("body.value").should("eq", "06:30");
    });

    /** The reminder lead time arrives late, as on a slow connection. */
    function slowLeadTime() {
        cy.intercept("GET", "**/admin/api/system/config/iVolunteerReminderLeadHours", (req) => {
            req.on("response", (res) => {
                res.setDelay(2500);
            });
        }).as("leadValue");
    }

    it("offers no Save before the current values have loaded, so nothing is sent (D32)", () => {
        adminApi("POST", LEAD_URL, { value: "36" }, 200);
        freshAdminLogin();
        slowLeadTime();
        cy.intercept("POST", "**/admin/api/system/config/*").as("saveSetting");
        cy.visit(PAGE_URL);

        cy.get("#ministrySettingsPanel input[name='iVolunteerReminderLeadHours']").should("have.value", "");
        cy.get("#ministrySettingsPanel .settings-panel-save").should("be.disabled");

        cy.wait("@leadValue");
        cy.get("#ministrySettingsPanel input[name='iVolunteerReminderLeadHours']").should("have.value", "36");
        cy.then(() => {
            adminApi("GET", LEAD_URL, null, 200).its("body.value").should("eq", "36");
        });
        cy.get("@saveSetting.all").should("have.length", 0);
    });

    it("keeps Save disabled until the current values have loaded (D32)", () => {
        freshAdminLogin();
        slowLeadTime();
        cy.visit(PAGE_URL);

        cy.get("#ministrySettingsPanel .settings-panel-save").should("be.disabled");
        // A field changed now would be overwritten by the value on its way.
        cy.get("#ministrySettingsPanel input[name='iVolunteerSchedulingHorizonWeeks']").should("be.disabled");
        cy.wait("@leadValue");
        cy.get("#ministrySettingsPanel .settings-panel-save").should("be.enabled");
        cy.get("#ministrySettingsPanel input[name='iVolunteerSchedulingHorizonWeeks']").should("be.enabled");
    });

    it("keeps Save disabled and says so when a current value cannot be loaded (D32)", () => {
        freshAdminLogin();
        cy.intercept("GET", "**/admin/api/system/config/iVolunteerSchedulingHorizonWeeks", {
            statusCode: 500,
            body: { message: "boom" },
        }).as("horizonValue");
        cy.visit(PAGE_URL);

        cy.wait("@horizonValue");
        cy.get("#ministrySettingsPanel .settings-panel-load-error").should("be.visible");
        cy.get("#ministrySettingsPanel .settings-panel-save").should("be.disabled");
    });

    it("shows what the last top-up assigned and the defaults it skipped (D32)", () => {
        cy.dbQuery("REPLACE INTO config_cfg (cfg_name, cfg_value) VALUES ('sLastVolunteerTopUpResult', ?)", [
            JSON.stringify({ ranAt: "2026-09-30 06:00:00", schedules: 3, created: 5, failed: 0, assigned: 4, skipped: 1, unqualified: 2 }),
        ]);
        freshAdminLogin();
        cy.visit(PAGE_URL);

        // Shown in ChurchCRM's locale; the stored value stays on the <time> element.
        cy.get("#ministry-topup-last-run time")
            .should("have.attr", "datetime", "2026-09-30 06:00:00")
            .and("contain", "6:00")
            .and("not.contain", "2026-09-30");
        cy.get("#ministry-topup-created").should("contain", "5 new occurrences");
        cy.get("#ministry-topup-assigned").should("contain", "4 default volunteers assigned");
        cy.get("#ministry-topup-unqualified").should("contain", "2 defaults skipped: qualification revoked");
        cy.get("#ministry-topup-skipped").should("contain", "1 default skipped for another reason");
        cy.get("#ministry-topup-hint").should("contain", "default volunteer");
        cy.dbQuery("DELETE FROM config_cfg WHERE cfg_name = 'sLastVolunteerTopUpResult'");
    });

    it("leaves the Ministry Dashboard with the notification card and a link here, not a settings strip", () => {
        freshAdminLogin();
        cy.visit("/ministries/dashboard");
        cy.get("#volunteer-failed-card").should("be.visible");
        cy.get("#volunteer-settings-link").should("have.attr", "href").and("match", /\/admin\/ministry-settings$/);
    });

    it("turns staff without permission away", () => {
        freshStandardLogin();
        cy.request({ url: PAGE_URL, followRedirect: false, failOnStatusCode: false }).then((resp) => {
            expect(resp.status).to.be.oneOf([302, 403]);
            if (resp.status === 302) {
                expect(resp.headers.location).to.include("access-denied");
            }
        });
    });
});

const SETTINGS_ONLY_USER = 901;
const SETTINGS_ONLY_PERSONA = "zero-permission-staff";
const ROLE_NAME = "Cy Ministry Settings only";
const MENU_LINK = '.navbar-vertical a[href$="/admin/ministry-settings"]';
const SETTING_VALUES = new Map([
    [LEAD_URL, "24"],
    [GAP_LEAD_URL, "72"],
    [BATCH_TIME_URL, "06:30"],
    [HORIZON_URL, "10"],
    [DEFAULT_TYPE_URL, "1"],
]);

describe("Delegated Ministry Settings", () => {
    let roleKey;
    const originalSettings = new Map();

    before(() => {
        for (const url of SETTING_VALUES.keys()) {
            adminApi("GET", url, null).then(({ body }) => originalSettings.set(url, body.value));
        }
        cy.setupPersonaSession("core-administrator");
        cy.visit("/admin/system/roles/new");
        cy.get("#roleName").type(ROLE_NAME);
        cy.get('[data-cy="role-card"][data-role="ministries.settings"]').should("contain", "Ministry Settings").click();
        cy.get('[data-permission="ministries.settings.manage"][data-allowed="true"]').should("contain", "Change ministry settings");
        cy.get("#saveRole").click();
        cy.contains('[data-cy="role"]', ROLE_NAME).invoke("attr", "data-role").then((key) => {
            roleKey = key;
            saveEditorRoles(SETTINGS_ONLY_USER, [key]);
        });
    });

    after(() => {
        useBothPermissionModels();
        cy.then(() => {
            for (const [url, value] of originalSettings) {
                adminApi("POST", url, { value });
            }
            if (roleKey) {
                saveEditorRoles(SETTINGS_ONLY_USER, []);
                cy.setupPersonaSession("core-administrator");
                cy.visit(`/admin/system/roles/${roleKey}/edit`);
                cy.get('#roleDeleteForm input[name="csrf_token"]').invoke("val").then((token) =>
                    cy.request({ method: "POST", url: `/admin/system/roles/${roleKey}/delete`, form: true, body: { csrf_token: token } }),
                );
            }
        });
    });

    for (const mode of ["both", "roles-only"]) {
        describe(mode, () => {
            before(() => {
                saveEditorRoles(SETTINGS_ONLY_USER, [roleKey]);
                if (mode === "roles-only") {
                    useRolesOnly();
                }
            });

            after(() => {
                if (mode === "roles-only") {
                    useBothPermissionModels();
                }
            });

            it("keeps the page and every config write away from staff without permission", () => {
                cy.setupPersonaSession("office-staff");
                cy.visit("/dashboard");
                cy.get(MENU_LINK).should("not.exist");
                cy.visit(PAGE_URL, { failOnStatusCode: false });
                cy.location("pathname").should("include", "/system/access-denied");
                for (const [url, value] of SETTING_VALUES) {
                    cy.personaAPICall("office-staff", "GET", url, null, 403);
                    cy.personaAPICall("office-staff", "POST", url, { value }, 403);
                }
                cy.personaAPICall("admin-finance-disabled", "POST", LEAD_URL, { value: originalSettings.get(LEAD_URL) }, mode === "both" ? 200 : 403);
                cy.personaAPICall("church-admin", "GET", LEAD_URL, null, mode === "both" ? 200 : 403);
                cy.personaAPICall("core-administrator", "GET", LEAD_URL);
            });

            it("lets a settings-only login open the menu and save without gaining other admin access", () => {
                cy.setupPersonaSession(SETTINGS_ONLY_PERSONA);
                cy.intercept("POST", `**${LEAD_URL}`).as("saveLead");
                cy.visit("/dashboard");
                cy.get(MENU_LINK).should("exist");
                cy.visit(PAGE_URL);
                cy.get("#ministry-run-jobs-btn").should("not.exist");
                cy.get("#ministrySettingsPanel .settings-panel-save").should("be.enabled");
                const leadInput = "#ministrySettingsPanel input[name='iVolunteerReminderLeadHours']";
                const newLead = mode === "both" ? "25" : "26";
                cy.get(leadInput).clear().type(newLead);
                cy.get("#ministrySettingsPanel .settings-panel-save").click();
                cy.wait("@saveLead").its("response.statusCode").should("eq", 200);
                cy.reload();
                cy.get(leadInput).should("have.value", newLead);

                cy.visit("/admin/system/users", { failOnStatusCode: false });
                cy.location("pathname").should("include", "/system/access-denied");
                cy.visit("/admin/finance", { failOnStatusCode: false });
                cy.location("pathname").should("include", "/system/access-denied");
                cy.personaAPICall(SETTINGS_ONLY_PERSONA, "POST", "/admin/api/system/config/sChurchName", { value: "Forbidden" }, 403);
                cy.personaAPICall(SETTINGS_ONLY_PERSONA, "POST", "/admin/api/system/config/iFYMonth", { value: "1" }, 403);
                for (const [url, value] of SETTING_VALUES) {
                    cy.personaAPICall(SETTINGS_ONLY_PERSONA, "POST", url, { value }, 200).its("body.value").should("eq", value);
                    cy.personaAPICall(SETTINGS_ONLY_PERSONA, "GET", url).its("body.value").should("eq", value);
                }

            });
        });
    }

    it("gives Ministry Settings to the built-in Ministry Coordinator", () => {
        saveEditorRoles(SETTINGS_ONLY_USER, ["ministries.manage-mine"]);
        cy.setupPersonaSession(SETTINGS_ONLY_PERSONA);
        cy.visit("/dashboard");
        cy.get(MENU_LINK).should("exist");
        cy.visit(PAGE_URL);
        cy.get("#ministrySettingsPanel .settings-panel-save").should("be.enabled");
    });
});
