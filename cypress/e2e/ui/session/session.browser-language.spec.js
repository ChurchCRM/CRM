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
};

const expectLocale = (locale, label) => {
    cy.request("/account/").its("body")
        .should("include", `"locale":"${locale}"`)
        .and("include", `<h3 class="card-title">${label}</h3>`);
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

        cy.makePrivateUserAPICall("POST", SETTING, { value: "en_US" }, 200).its("body.value").should("eq", "en_US");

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
