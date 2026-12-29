/// <reference types="cypress" />

/**
 * 01c - The welcome tour on an empty install, for the administrator who signed
 * in for the first time in 01.
 */
describe("01c - Welcome tour on an empty install", () => {
    it("waits off the import screen, shows on an ordinary page and is skipped from step one", () => {
        cy.visit("/session/begin");
        cy.get("input[name=User]").type("owner@testchurch.org");
        cy.get("input[name=Password]").type("OwnerP@ss1234!{enter}", { log: false });
        cy.expectStaffSignedIn({ timeout: 15000 });

        cy.visit("/admin/import/people");
        cy.get("#main-content").should("exist");
        cy.get("#firstWalk").should("not.exist");

        cy.visit("/people/dashboard");
        cy.get("#firstWalk").should("have.attr", "data-step", "0").and("be.visible");
        cy.get("#firstWalk").then(($panel) => {
            const card = $panel[0].getBoundingClientRect();
            const sidebar = $panel[0].ownerDocument.getElementById("sidebar").getBoundingClientRect();
            expect(card.right, "docked over the sidebar").to.be.at.most(sidebar.right);
        });

        cy.intercept("POST", "**/api/user/*/setting/ui.first.walk").as("saveTour");
        cy.get("#firstWalk [data-first-walk-end='skipped']").click();
        cy.wait("@saveTour").its("response.statusCode").should("eq", 200);

        cy.reload();
        cy.get("#main-content").should("exist");
        cy.get("#firstWalk").should("not.exist");
    });
});
