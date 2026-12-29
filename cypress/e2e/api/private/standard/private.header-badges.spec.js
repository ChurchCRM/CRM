/// <reference types="cypress" />

describe("API: /api/header/badges", () => {
    it("returns every header count for an admin", () => {
        cy.makePrivateAdminAPICall("GET", "/api/header/badges?date=2026-01-15", null, 200).then((resp) => {
            expect(resp.body.cart).to.be.an("array");
            expect(resp.body.events).to.have.all.keys("Birthdays", "Anniversaries", "Events");
            expect(resp.body.openDeposits).to.be.a("number");
            expect(resp.body.selfRegister).to.have.all.keys("count", "approved", "total");
            expect(resp.body.communityFeedback).to.be.a("number");
            expect(resp.body.timerJobsMinIntervalMinutes).to.be.a("number");
        });
    });

    it("matches the single-purpose count endpoints", () => {
        cy.makePrivateAdminAPICall("GET", "/api/header/badges", null, 200).then((badges) => {
            cy.makePrivateAdminAPICall("GET", "/api/deposits/open-count", null, 200)
                .its("body.count")
                .should("eq", badges.body.openDeposits);
            cy.makePrivateAdminAPICall("GET", "/api/persons/self-register/count", null, 200)
                .its("body")
                .should("deep.equal", badges.body.selfRegister);
        });
    });
});
