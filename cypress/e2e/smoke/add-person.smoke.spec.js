/// <reference types="cypress" />

describe("Smoke: staff adds a person", () => {
    const created = [];

    after(() => cy.cleanupPeople(created));

    it("saves the new-person form and opens the new person", () => {
        cy.setupPersonaSession("staff-all-but-admin");
        cy.visit("/people/person/new");
        cy.get("#FirstName").type("Smoke");
        cy.get("#LastName").type(`Person${Date.now()}`);
        cy.get("#Gender").select("1");
        cy.get('button[name="PersonSubmit"]').click();
        cy.location("pathname")
            .should("match", /\/people\/view\/\d+$/)
            .then((pathname) => created.push(Number(pathname.split("/").pop())));
        cy.get("#main-content").should("contain", "Smoke");
    });
});
