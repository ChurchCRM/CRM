/// <reference types="cypress" />

// Seed family 1 holds Mathew Campbell (person 2) and the staff account noperm.user (person 901).
describe("API Private - family status cascade by an editor who is not an administrator", () => {
    const familyId = 1;
    const memberId = 2;
    const staffId = 901;

    const deactivatedOn = (personId) =>
        cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).its("body.DateDeactivated");

    after(() => {
        cy.makePrivateAdminAPICall("POST", `/api/family/${familyId}/activate/true`, null, 200);
    });

    it("leaves a staff account active and says only an administrator can change it", () => {
        cy.makePrivateUserAPICall("POST", `/api/family/${familyId}/activate/false`, null, 200)
            .its("body.message")
            .should("include", "only an administrator can deactivate");
        deactivatedOn(memberId).should("be.ok");
        deactivatedOn(staffId).should("not.be.ok");

        cy.makePrivateUserAPICall("POST", `/api/family/${familyId}/activate/true`, null, 200);
        deactivatedOn(memberId).should("not.be.ok");
    });
});
