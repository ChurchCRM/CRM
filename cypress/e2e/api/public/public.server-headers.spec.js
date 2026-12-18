/// <reference types="cypress" />

describe("Public server headers (#13489)", () => {
    it("does not tell visitors which PHP version runs the site", () => {
        cy.request("/session/begin").then((response) => {
            expect(response.status).to.eq(200);
            expect(response.headers).not.to.have.property("x-powered-by");
        });
    });
});
