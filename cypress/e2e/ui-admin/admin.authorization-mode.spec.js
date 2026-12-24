/// <reference types="cypress" />

describe("Administrator selects the permission model", () => {
    const endpoint = "/admin/api/system/config/sAuthorizationMode";
    const selector = "#securitySettings select[name='sAuthorizationMode']";
    const coreAdmin = (method, body, status = 200) =>
        cy.personaAPICall("core-administrator", method, endpoint, body, status);
    const expectBoth = () => coreAdmin("GET", null).its("body.value").should("eq", "both");

    it("uses both roles and legacy permissions by default and protects the mode setting", () => {
        expectBoth();
        cy.makePrivateFinanceOnlyAPICall("GET", "/api/donation-funds", null, 200);
        cy.makePrivateNoPermAPICall("POST", endpoint, { value: "roles-only" }, 403);
        cy.makePrivateAdminAPICall("POST", endpoint, { value: "roles-only" }, 400)
            .its("body.message")
            .should("contain", "Sign in with an administrator role");
        coreAdmin("POST", { value: "invalid" }, 400);
        expectBoth();
    });

    it("rejects a session write without a CSRF token", () => {
        cy.setupPersonaSession("core-administrator");
        for (const url of [endpoint, `${endpoint}/`]) {
            cy.request({ method: "POST", url, body: { value: "both" }, failOnStatusCode: false }).its("status").should("eq", 403);
        }
    });

    it("refuses roles-only while active logins rely on legacy permissions, and saves the default", () => {
        cy.setupPersonaSession("core-administrator");
        cy.intercept("POST", `**${endpoint}`).as("saveMode");
        cy.visit("/admin/settings#securitySettings");
        cy.get("#securitySettings .settings-panel-fields", { timeout: 10000 }).should("not.be.disabled");
        cy.get(selector).should("have.value", "both").select("roles-only");
        cy.wait("@saveMode").then(({ response }) => {
            expect(response.statusCode).to.eq(400);
            expect(response.body.message).to.contain("Logins that would lose access").and.contain("ada.admin.nofinance");
        });
        cy.contains("Logins that would lose access").should("be.visible");
        cy.get(selector).should("have.value", "both");
        expectBoth();

        cy.get(selector).trigger("change");
        cy.wait("@saveMode").its("response.statusCode").should("eq", 200);
        expectBoth();
    });
});
