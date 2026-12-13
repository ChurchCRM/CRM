/// <reference types="cypress" />

describe("Standard Family", () => {
    beforeEach(() => cy.setupStandardSession());

    it("Delete Person", () => {
        // Create a temporary person with minimum required fields
        cy.visit("/people/person/new");
        cy.get("#FirstName").type("TempDel");
        cy.get("#LastName").type("TestPerson");
        cy.get("#Gender").select("1");
        cy.get("#Classification").select("1");
        cy.get('button[name="PersonSubmit"]').click();

        cy.location("pathname").should("include", "/people/view/").then((pathname) => {
            const personId = pathname.split("/").pop();

            // Open Actions dropdown, then click Delete (use first() to avoid duplicate IDs)
            cy.get("#person-actions-dropdown").first().click();
            cy.get("#deletePersonBtn").first().click();
            // Modal may be covered in headless runs; force the click to ensure deletion
            cy.get(".bootbox-accept").first().click({ force: true });
            cy.url({ timeout: 5000 }).should("contain", "people/list");

            cy.visit(`/people/view/${personId}`);
            cy.contains("Person not found");
        });
    });

    it("Delete Family", () => {
        // Create a temporary family with minimum required fields
        cy.visit("/people/family/new");
        cy.get("#FamilyName").type("TempDelFamily");
        cy.get('input[name="FirstName1"]').type("TempDel");
        cy.get('select[name="Classification1"]').select("1", { force: true });
        cy.get('button[name="FamilySubmit"]').click();

        cy.location("pathname").should("match", /\/people\/family\/\d+$/).then((pathname) => {
            const familyId = pathname.split("/").pop();

            // Open Actions dropdown, then click Delete
            cy.get("#family-actions-dropdown").first().click();
            cy.get("#deleteFamilyBtn").first().click();

            // Confirmation dialog (API-driven)
            cy.get(".bootbox").should("be.visible");
            cy.get("#deleteFamilyMembersToo").check({ force: true });

            // Intercept the API delete call so we can wait for it
            cy.intercept("DELETE", `**/api/family/${familyId}*`).as("deleteFamily");
            cy.get(".bootbox-accept").first().click({ force: true });
            cy.wait("@deleteFamily").its("response.statusCode").should("eq", 200);
            cy.url({ timeout: 10000 }).should("contain", "people/family");

            cy.visit(`people/family/${familyId}`);
            cy.contains("Family not found");
        });
    });
});
