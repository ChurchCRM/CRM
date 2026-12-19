/// <reference types="cypress" />

// The dashboard's "Add New Class" modal calls createGroup (POST /api/groups/)
// with the Sunday School flag and opens the new class by the id it returns.
describe("Add a class from the Sunday School dashboard", () => {
    // The class name input has maxlength 20.
    const className = `SS Add ${Date.now() % 1e8}`;
    let groupId;

    beforeEach(() => cy.setupStandardSession());

    after(() => {
        if (groupId) cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, 200);
    });

    it("creates a Sunday School group and opens its class page", () => {
        cy.intercept("POST", "**/api/groups/").as("createGroup");
        cy.visit("groups/sundayschool/dashboard");
        cy.get('[data-bs-target="#add-class"]').click();
        cy.get("#new-class-name").should("be.visible").type(className);
        cy.get("#addNewClassBtn").click();

        cy.wait("@createGroup").then(({ request, response }) => {
            // Kept first so after() deletes the class even when an assertion fails.
            groupId = response.body.Id;
            expect(request.body).to.deep.include({ groupName: className, isSundaySchool: true });
            expect(response.statusCode).to.eq(200);
            expect(response.body.Type).to.eq(4);
            cy.location("pathname").should("match", new RegExp(`/groups/sundayschool/class/${groupId}$`));
        });
        cy.contains(className);
    });
});
