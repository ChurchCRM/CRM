/// <reference types="cypress" />

import { captureInstallStart, restoreInstallStart, setInstallAgeDays } from "../../support/install-age";
import { absoluteUrl } from "../../support/urls";

const DAYS = "iSetupDashboardDays";
const FINISHED = "bSetupFinished";
const PROFILE = "sInstallDataProfile";
const CHURCH = "sChurchName";
const LANGUAGE = "sLanguage";
const EMAIL = "bEnabledEmail";
const MEMBER_SIGN_IN = "bMemberSignIn";
const SETUP = /\/admin\/setup$/;
const STANDARD = /\/people\/dashboard$/;
const saved = {};

const staffSignIn = () =>
    cy.readEnv("standard.username").then((username) =>
        cy.readEnv("standard.password").then((password) => {
            cy.clearCookies();
            cy.visit("/session/begin");
            cy.get("input[name=User]").type(username);
            cy.get("input[name=Password]").type(`${password}{enter}`, { log: false });
            cy.expectStaffSignedIn();
        }),
    );

describe("Admin of a new install signs in to the Setup Dashboard", () => {
    before(() => {
        captureInstallStart().then((start) => {
            saved.start = start;
        });
        [DAYS, FINISHED, PROFILE, CHURCH, LANGUAGE, EMAIL, MEMBER_SIGN_IN].forEach((key) => {
            cy.getSystemConfig(key).then((value) => {
                saved[key] = value;
            });
        });
    });

    beforeEach(() => {
        cy.setSystemConfig(DAYS, 30);
        cy.setSystemConfig(FINISHED, 0);
        cy.setSystemConfig(PROFILE, saved[PROFILE]);
        cy.setSystemConfig(CHURCH, saved[CHURCH]);
        cy.setSystemConfig(LANGUAGE, saved[LANGUAGE]);
        setInstallAgeDays(1);
    });

    after(() => {
        restoreInstallStart(saved.start);
        [DAYS, FINISHED, PROFILE, CHURCH, LANGUAGE, EMAIL, MEMBER_SIGN_IN].forEach((key) => cy.restoreSystemConfig(key, saved[key]));
    });

    it("keeps an admin with no church name on the three setup paths, until church information is saved", () => {
        cy.setSystemConfig(CHURCH, "");
        cy.freshAdminFormLogin();
        cy.location("pathname").should("match", SETUP);
        cy.get("#sidebar").should("not.exist");
        cy.get("#globalSearch").should("not.exist");
        cy.get("#finishSetup").should("not.exist");

        cy.visit("/people/dashboard");
        cy.location("pathname").should("match", SETUP);
        cy.visit("/people/person/new");
        cy.location("pathname").should("match", SETUP);
        cy.visit("/admin/system/restore");
        cy.location("pathname").should("match", /\/admin\/system\/restore$/);

        cy.visit("/admin/setup");
        cy.get("#startChurchSetup").click();
        cy.location("pathname").should("match", /\/admin\/system\/church-info$/);
        cy.get("#sChurchName").clear().type(saved[CHURCH]);
        cy.get("#church-info-form button[type=submit]").click();

        cy.location("pathname").should("match", SETUP);
        cy.get("#globalSearch").should("exist");
    });

    it("tells an admin with church data that it is here, without offering demo data", () => {
        cy.adminRequestLogin();
        cy.visit("/admin/setup");
        cy.get("#setupState").should("have.attr", "data-state", "data").and("contain.text", "Your church data is here");
        cy.get("#importDemoDataSetup").should("not.exist");
        cy.get("#setupChoiceImport").should("have.attr", "data-done", "true");
        cy.get('#setupChoiceImport a[href$="/admin/import"]').should("be.visible");
    });

    it("helps an admin prepare migration files in order before starting an import", () => {
        cy.adminRequestLogin();
        cy.visit("/admin/import");
        cy.get('[aria-labelledby="importPlan"] ol a').then(($steps) => {
            expect(Array.from($steps, (step) => step.hash)).to.deep.equal(["#importSpreadsheet", "#importRosters", "#importFinance"]);
        });
        cy.contains("Keep a separate copy of your attendance history. This screen cannot import it.").should("be.visible");
        const guides = [
            ["planning-center", "Start Export", "member list", "By Donation"],
            ["breeze", "Manage Account", "Open the tag", "Contributions"],
            ["churchtrac", "Export to CSV", "Group Reports", "Category Detail by Date"],
            ["church-community-builder", "Export Individuals", "Export All Groups", "Transaction Detail"],
        ];
        for (const [source, people, roster, giving] of guides) {
            cy.get("#import-source").select(source);
            cy.get("#import-source-guide [data-source]:visible")
                .should("have.length", 1)
                .and("contain.text", people)
                .and("contain.text", roster)
                .and("contain.text", giving);
        }
        ["people", "giving-detail", "pledges"].forEach((file) => {
            cy.get(`#importSources a[href$="/admin/demo/import-pack/${file}.csv"]`).should("be.visible");
            cy.request(absoluteUrl(`/admin/demo/import-pack/${file}.csv`)).its("status").should("eq", 200);
        });
        cy.get('#importSources a[href$="/admin/import/people"]').should("be.visible");
    });

    it("shows no remote announcements before setup is done", () => {
        cy.setSystemConfig(CHURCH, "");
        // Raw form login: freshAdminFormLogin would dismiss any notifications,
        // which is exactly what this test needs to observe.
        cy.env(["admin.username", "admin.password"]).then((env) => {
            cy.clearCookies();
            cy.visit("/session/begin");
            cy.get("input[name=User]").type(env["admin.username"]);
            cy.get("input[name=Password]").type(`${env["admin.password"]}{enter}`, { log: false });
        });
        cy.location("pathname").should("match", SETUP);
        // Announcements presume an install in daily use; in setup mode they
        // never load, so the notification center stays away entirely.
        cy.get("#notificationCenterMenuItem").should("not.exist");
    });

    it("applies the browser language only to the current user, while the picker changes it explicitly", () => {
        cy.setSystemConfig(CHURCH, "");
        cy.setSystemConfig("sLanguage", "en_US");
        cy.adminRequestLogin();
        cy.visit("/admin/setup", {
            onBeforeLoad(win) {
                win.localStorage.removeItem("churchcrm.setupLanguageDetected");
                Object.defineProperty(win.navigator, "languages", { value: ["es-MX", "es"] });
            },
        });
        cy.window().its("CRM.locale").should("match", /^es_/);
        cy.getSystemConfig("sLanguage").should("eq", "en_US");

        cy.get("#setupLanguage").select("en_US");
        cy.window().its("CRM.locale").should("eq", "en_US");
    });

    it("lists the next steps once the church is set up, and finishes setup for good", () => {
        cy.freshAdminFormLogin();
        cy.location("pathname").should("match", SETUP);
        cy.visit("/dashboard");
        cy.location("pathname").should("match", STANDARD);

        cy.visit("/admin/setup");
        cy.get("#finishSetup").click();
        cy.get(".bootbox .btn-primary").click();
        cy.location("pathname").should("match", STANDARD);

        cy.freshAdminFormLogin();
        cy.location("pathname").should("match", STANDARD);
        cy.getSystemConfig(FINISHED).should("eq", "1");
    });

    it("turns member sign-in on the first time a new install's email works", () => {
        cy.setSystemConfig(MEMBER_SIGN_IN, 0);
        cy.setSystemConfig(EMAIL, 0);
        cy.adminRequestLogin();
        cy.visit("/admin/email");
        cy.get("#bEnabledEmail").check();
        cy.get("#bEnabledEmail").closest("form").find("button[type=submit]").click();
        cy.contains("Member sign-in is now on").should("be.visible");
        cy.getSystemConfig(MEMBER_SIGN_IN).should("eq", "1");
    });

    it("leaves a staff user's sign-in on the standard dashboard", () => {
        staffSignIn();
        cy.location("pathname").should("match", STANDARD);
    });

    it("marks demo mode on every page and offers the admin Start Fresh", () => {
        cy.setSystemConfig(PROFILE, "demo");
        cy.freshAdminFormLogin();
        cy.location("pathname").should("match", SETUP);
        cy.get("#notificationCenterMenu").click();
        cy.get('[data-notification-id="demo-mode"] .js-start-fresh').should("be.visible");
        cy.get("#setupChoiceDemo")
            .should("contain.text", "You're exploring demo data")
            .find(".js-start-fresh")
            .should("be.visible");
        cy.get("#startChurchSetup").should("be.visible");

        cy.visit("/people/dashboard");
        cy.get("#notificationCenterMenuItem").should("be.visible");

        staffSignIn();
        cy.get("#notificationCenterMenu").click();
        cy.get('[data-notification-id="demo-mode"]').should("be.visible").find(".js-start-fresh").should("not.exist");
    });

    it("explains the confinement while the church is unnamed, and root lands on setup", () => {
        cy.setSystemConfig(CHURCH, "");
        cy.adminRequestLogin();
        cy.visit("/");
        cy.location("pathname").should("match", SETUP);
        cy.get("#setupConfinementNote").should("be.visible").and("contain.text", "stays locked until your church is named");
        cy.get("#setupChoiceImport a[href$='/admin/import']").should("be.visible");
    });

    it("keeps Start Fresh reachable on demo data after the setup window closes", () => {
        cy.setSystemConfig(PROFILE, "demo");
        cy.setSystemConfig(FINISHED, 1);
        cy.adminRequestLogin();
        cy.visit("/admin/setup");
        cy.get("#setupState").should("have.attr", "data-state", "demo");
        cy.get("#setupChoiceDemo .js-start-fresh").should("be.visible");
        cy.get("#finishSetup").should("not.exist");

        // The confirmation names everything the reset deletes, then cancel.
        cy.get("#setupChoiceDemo .js-start-fresh").click();
        cy.get(".bootbox").should("be.visible")
            .and("contain.text", "deletes all church data")
            .and("contain.text", "uploaded person and family photos")
            .and("contain.text", "cannot be undone");
        cy.get(".bootbox .btn-secondary").click();
        cy.get(".bootbox").should("not.be.visible");
    });

    it("walks a church through numbered steps, then optional tuning, in demo mode too", () => {
        cy.freshAdminFormLogin();
        cy.location("pathname").should("match", SETUP);
        cy.get("#setupSteps .list-group-item").should("have.length", 6);
        cy.get("#stepChurch a").should("have.attr", "href").and("include", "/admin/system/church-info");
        cy.get("#stepLocalization a").should("have.attr", "href").and("include", "/admin/system/localization");
        cy.get('#setupChoiceImport a[href$="/people/family/new"]').should("be.visible");
        cy.get('#stepTeam a[href$="/people/person/1/edit"]').should("be.visible");
        cy.get("#stepBackup a").should("have.attr", "href").and("include", "/admin/system/backup");
        cy.get("#stepImportFields a").last().should("have.attr", "href").and("include", "/people/properties/p");
        cy.get("#guideGroupTypes a").last().should("have.attr", "href").and("include", "/event/types");

        cy.setSystemConfig(PROFILE, "demo");
        cy.visit("/admin/setup");
        cy.get("#setupState").should("have.attr", "data-state", "demo");
        cy.get("#startChurchSetup").should("be.visible");
        cy.get("#setupSteps .list-group-item a.disabled").should("not.exist");
        cy.get("#stepImportFields a").first().should("have.attr", "href").and("include", "/admin/people/custom-fields");
        cy.get("#guideGroupTypes a").should("be.visible");
        cy.get("#guidePlugins a").should("have.attr", "href").and("include", "/plugins/management");
    });
});
