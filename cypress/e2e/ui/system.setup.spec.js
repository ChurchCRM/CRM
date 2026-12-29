/// <reference types="cypress" />

import { absoluteUrl } from "../../support/urls";

describe("Test Post Setup block", () => {
    const saved = {};

    before(() => {
        ["bMemberSignIn", "bEnableSelfRegistration"].forEach((name) => {
            cy.getSystemConfig(name).then((value) => {
                saved[name] = value;
            });
            cy.setSystemConfig(name, "0");
        });
    });

    after(() => {
        Object.entries(saved).forEach(([name, value]) => cy.restoreSystemConfig(name, value));
    });

    it("Redirects a signed-out visitor through the web root to the staff sign-in while member sign-in is off", () => {
        cy.clearCookies();
        cy.clearLocalStorage();
        cy.visit("/setup");
        cy.location("pathname", { timeout: 10000 }).should("match", /\/session\/begin$/);
    });

    it("Answers an install submit with JSON saying setup is already complete", () => {
        cy.request({
            method: "POST",
            url: absoluteUrl("/setup/"),
            body: { DB_NAME: "x" },
            failOnStatusCode: false,
        }).then((response) => {
            expect(response.status).to.eq(403);
            expect(response.headers["content-type"]).to.include("application/json");
            expect(response.body).to.deep.include({ success: false, reason: "setup_already_complete" });
        });
    });
});
