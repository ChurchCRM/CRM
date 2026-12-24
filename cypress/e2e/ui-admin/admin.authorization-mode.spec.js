/// <reference types="cypress" />

describe("Administrator selects the permission model", () => {
    const endpoint = "/admin/api/system/config/sAuthorizationMode";
    const selector = "#securitySettings select[name='sAuthorizationMode']";
    const coreAdmin = (method, body, status = 200) =>
        cy.personaAPICall("core-administrator", method, endpoint, body, status);
    const settingsLoaded = () =>
        cy.get("#securitySettings .settings-panel-fields", { timeout: 10000 }).should("not.be.disabled");
    let original;

    before(() => coreAdmin("GET", null).then(({ body }) => { original = body.value; }));
    after(() => coreAdmin("POST", { value: original }));

    it("uses both roles and legacy permissions by default and protects the mode setting", () => {
        expect(original).to.eq("both");
        cy.makePrivateFinanceOnlyAPICall("GET", "/api/donation-funds", null, 200);
        cy.makePrivateAdminAPICall("GET", endpoint, null, 200);
        cy.makePrivateNoPermAPICall("POST", endpoint, { value: "roles-only" }, 403);
        cy.makePrivateAdminAPICall("POST", endpoint, { value: "roles-only" }, 400);
        coreAdmin("POST", { value: "invalid" }, 400);
        coreAdmin("GET", null).its("body.value").should("eq", "both");
    });

    it("saves roles-only mode, restricts legacy accounts, and restores their access", () => {
        cy.setupPersonaSession("core-administrator");
        cy.intercept("POST", `**${endpoint}`).as("saveMode");
        cy.visit("/admin/settings#securitySettings");
        settingsLoaded();
        cy.get(selector).should("have.value", "both").select("roles-only");
        cy.wait("@saveMode").its("response.statusCode").should("eq", 200);
        cy.reload();
        settingsLoaded();
        cy.get(selector).should("have.value", "roles-only");
        cy.makePrivateFinanceOnlyAPICall("GET", "/api/donation-funds", null, 403);
        cy.makePrivateAdminAPICall("GET", endpoint, null, 403);
        coreAdmin("GET", null).its("body.value").should("eq", "roles-only");
        cy.get(selector).select("both");
        cy.wait("@saveMode").its("response.statusCode").should("eq", 200);
        cy.makePrivateFinanceOnlyAPICall("GET", "/api/donation-funds", null, 200);
        cy.makePrivateAdminAPICall("GET", endpoint, null, 200);
    });
});
