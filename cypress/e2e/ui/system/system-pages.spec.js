/// <reference types="cypress" />

describe("System and search pages for a signed-in staff member", () => {
    beforeEach(() => cy.setupStandardSession());

    it("opens What's New without the admin role", () => {
        cy.visit("/system/releases");
        cy.get("#releases-page").should("contain", "What's New");
    });

    it("opens the community feedback page", () => {
        cy.visit("/system/community-feedback");
        cy.get("#communityFeedbackList").should("exist");
        cy.title().should("contain", "Review what we are considering");
    });

    it("opens the access-denied page", () => {
        cy.visit("/system/access-denied?role=Admin");
        cy.contains("Permission Required").should("be.visible");
    });

    it("searches at /search with and without the trailing slash", () => {
        ["/search?q=ab", "/search/?q=ab"].forEach((url) => {
            cy.visit(url);
            cy.location("pathname").should("match", /\/search\/?$/);
            cy.get('input[name="q"]').should("have.value", "ab");
        });
    });

    it("submits the search form to the search page", () => {
        cy.visit("/search/");
        cy.get('input[name="q"]').type("ab{enter}");
        cy.location("search").should("eq", "?q=ab");
        cy.location("pathname").should("match", /\/search\/$/);
    });

    it("no longer serves the /v2 pages", () => {
        ["/v2/releases", "/v2/community-feedback", "/v2/access-denied", "/v2/search?q=ab"].forEach((url) => {
            cy.request({ url, failOnStatusCode: false }).its("status").should("eq", 404);
        });
    });
});
