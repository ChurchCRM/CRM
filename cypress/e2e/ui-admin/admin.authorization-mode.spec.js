/// <reference types="cypress" />

import { finishRolesUpgrade, restoreRolesUpgrade } from "../../support/user-access";

describe("Administrator selects the permission model", () => {
    const endpoint = "/admin/api/system/config/sAuthorizationMode";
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

    it("refuses roles-only while active logins rely on legacy permissions, and offers no switch", () => {
        coreAdmin("POST", { value: "roles-only" }, 400)
            .its("body.message")
            .should("contain", "Logins that would lose access")
            .and("contain", "ada.admin.nofinance");
        expectBoth();
        cy.setupPersonaSession("core-administrator");
        cy.visit("/admin/system/access");
        cy.get('[data-cy="legacy-card"]').should("contain", "Move them to roles").find('[data-cy="move-to-roles"]').should("be.visible");
        cy.get("#useRolesOnly").should("not.exist");
    });

    describe("once every login uses roles", () => {
        let before;

        beforeEach(() => {
            finishRolesUpgrade().then((state) => {
                before = state;
            });
        });

        afterEach(() => {
            cy.then(() => before && restoreRolesUpgrade(before));
        });

        it("switches to roles only, for good", () => {
            coreAdmin("POST", { value: "roles-only" });
            coreAdmin("GET", null).its("body.value").should("eq", "roles-only");
            coreAdmin("POST", { value: "both" }, 400).its("body.message").should("contain", "cannot go back");
            cy.personaAPICall("core-administrator", "GET", "/admin/api/system/config/iSMTPTimeout", null, 200);
            cy.makePrivateFinanceOnlyAPICall("GET", "/api/donation-funds", null, 403);
        });
    });
});
