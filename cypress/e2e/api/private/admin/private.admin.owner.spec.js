/// <reference types="cypress" />

// Person 1 (Church Admin) is the Owner in the seed. A second administrator
// (person 913) tries to remove or weaken the Owner and is refused.
describe("Owner account is protected", () => {
    it("refuses to delete the Owner", () => {
        cy.personaAPICall("admin-finance-disabled", "DELETE", "/admin/api/user/1/", null, 403).then((resp) => {
            expect(resp.body.message).to.eq("The Owner cannot be deleted. Transfer ownership first.");
        });
    });

    it("refuses to reset the Owner password by email", () => {
        cy.personaAPICall("admin-finance-disabled", "POST", "/admin/api/user/1/password/reset", null, 403);
    });

    it("asks for the administrator's password before disabling Owner 2FA", () => {
        cy.personaAPICall("admin-finance-disabled", "POST", "/admin/api/user/1/disableTwoFactor", {}, 403);
        cy.personaAPICall("admin-finance-disabled", "POST", "/admin/api/user/1/disableTwoFactor", { password: "wrong" }, 403);
    });
});
