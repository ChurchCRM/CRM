/// <reference types="cypress" />

describe("Directory report member flag (#4615)", () => {
    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("defaults the member flag to ' *' and accepts a custom marker", () => {
        cy.visit("/people/reports/directory");
        cy.get("#sDirMemberFlag").should("have.value", " *");

        cy.intercept("POST", "**/people/reports/directory").as("generatePdf");
        cy.get("#sDirMemberFlag").clear().type(" (M)");
        cy.get("#sDirMemberFlag").should("have.value", " (M)");
        cy.get('input[type="submit"][name="Submit"]').click();

        cy.wait("@generatePdf").then(({ request, response }) => {
            expect(request.body).to.include("sDirMemberFlag=+%28M%29");
            expect(response.statusCode).to.eq(200);
            expect(response.headers["content-type"]).to.include("application/pdf");
        });
    });
});
