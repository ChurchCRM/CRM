/// <reference types="cypress" />

// Seed: thirteen anonymous $1,000 checks to fund 1 in fiscal year 25 (2021).
describe("Treasurer reviews anonymous gifts in the pledge summaries", () => {
    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("shows them as one Anonymous line on the Pledge Dashboard and the fund's contributors", () => {
        cy.visit("/finance/pledge/dashboard?fyid=25");
        cy.get("#familyPledges tbody tr")
            .filter(':contains("Anonymous")')
            .should("have.length", 1)
            .within(() => {
                cy.get("a").should("not.exist");
                cy.contains("13,000").should("exist");
            });

        cy.visit("/finance/fund/1/contributors?fyid=25");
        cy.get("#fundContributors tbody tr")
            .filter(':contains("Anonymous")')
            .should("have.length", 1)
            .within(() => {
                cy.get("td").first().find("a").should("not.exist");
                cy.contains("13,000").should("exist");
            });
    });
});
