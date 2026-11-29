import { clearStaffLanguage } from "../../../support/member-sign-in-fixtures";
import { setConfig } from "../../../support/member-sign-in";

const STAFF_ID = 3;
const SETTING = `/api/user/${STAFF_ID}/setting/ui.locale`;

const signIn = (acceptLanguage) => {
    cy.clearCookies();
    cy.request({
        method: "POST",
        url: "/session/begin",
        headers: { "Accept-Language": acceptLanguage },
        form: true,
        body: { User: Cypress.testEnv("standard.username"), Password: Cypress.testEnv("standard.password") },
        followRedirect: false,
    }).its("status").should("eq", 302);
    cy.visit("/account#tab-localization");
};

const expectLocale = (locale, label) => {
    cy.window().its("CRM.locale").should("eq", locale);
    cy.get("#tab-localization h3").should("have.text", label);
};

describe("Staff sign-in browser language", () => {
    let savedSystemLanguage;

    before(() => {
        cy.rememberTestEnv(["standard.username", "standard.password"]);
        cy.getSystemConfig("sLanguage").then((value) => {
            savedSystemLanguage = value;
        });
    });

    beforeEach(() => {
        clearStaffLanguage(STAFF_ID);
        setConfig("sLanguage", "fr_FR");
    });

    after(() => {
        cy.restoreSystemConfig("sLanguage", savedSystemLanguage);
        cy.makePrivateUserAPICall("POST", SETTING, { value: "en_US" }, 200);
    });

    it("persists the best supported browser language and honors an explicit English choice", () => {
        signIn("en;q=0.2,pt-BR;q=0.9");
        expectLocale("pt_BR", "Localização");

        signIn("es-MX");
        expectLocale("pt_BR", "Localização");

        cy.intercept("POST", "**/api/user/3/setting/ui.locale").as("saveLanguage");
        cy.get("#user-locale-setting").should("have.value", "pt_BR").select("en_US");
        cy.wait("@saveLanguage").its("response.statusCode").should("eq", 200);
        cy.window().its("CRM.locale", { timeout: 10000 }).should("eq", "en_US");

        signIn("pt_BR");
        expectLocale("en_US", "Localization");
    });

    it("uses the system language when the browser language is unsupported", () => {
        signIn("zz-ZZ");
        expectLocale("fr_FR", "Localisation");
        cy.request(SETTING).its("body.value").should("eq", "");

        signIn("pt_BR");
        expectLocale("pt_BR", "Localização");
    });

    it("keeps an explicit system-default choice when the browser and system language change", () => {
        cy.makePrivateUserAPICall("POST", SETTING, { value: "" }, 200);
        signIn("pt-BR");
        expectLocale("fr_FR", "Localisation");

        setConfig("sLanguage", "en_US");
        signIn("es-MX");
        expectLocale("en_US", "Localization");
    });
});
