/// <reference types="cypress" />

/**
 * 01c - The welcome tour on an empty install, for the administrator who signed
 * in for the first time in 01.
 */
describe("01c - Welcome tour on an empty install", () => {
    it("waits off the import screen, shows on an ordinary page and is skipped from step one", () => {
        cy.visit("/session/begin");
        cy.get("input[name=User]").type("admin");
        cy.get("input[name=Password]").type("changeme{enter}");
        cy.expectStaffSignedIn({ timeout: 15000 });

        cy.visit("/admin/import/people");
        cy.get("#main-content").should("exist");
        cy.get("#firstWalk").should("not.exist");

        cy.visit("/people/dashboard");
        cy.get("#firstWalk").should("have.attr", "data-step", "0").and("have.class", "show");
        // The footer documentation link is a plain link to the user guide,
        // with no button styling and no tracking parameters.
        cy.get("#firstWalk a[href='https://docs.churchcrm.io/user-guide']")
            .should("have.attr", "href", "https://docs.churchcrm.io/user-guide")
            .and("not.have.class", "btn");
        cy.get("#firstWalk").then(($panel) => {
            const topbar = $panel[0].ownerDocument.getElementById("topbar");
            expect($panel[0].getBoundingClientRect().top).to.be.at.least(topbar.getBoundingClientRect().bottom - 1);
            expect(Number(getComputedStyle($panel[0]).zIndex)).to.be.lessThan(Number(getComputedStyle(topbar).zIndex));
        });

        cy.intercept("POST", "**/api/user/*/setting/ui.first.walk").as("saveTour");
        cy.get("#firstWalk [data-first-walk-end='skipped']").click();
        cy.wait("@saveTour").its("response.statusCode").should("eq", 200);

        cy.reload();
        cy.get("#main-content").should("exist");
        cy.get("#firstWalk").should("not.exist");
    });
});
