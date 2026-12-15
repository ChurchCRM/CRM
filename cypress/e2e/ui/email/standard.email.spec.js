/// <reference types="cypress" />

describe("Email Pages", () => {
    beforeEach(() => cy.setupStandardSession());

    it("Duplicate Emails", () => {
        cy.visit("/people/email/duplicate");
        cy.contains("Duplicate Emails");
        // Wait for the DataTable AJAX call to complete before asserting row content
        cy.get("#dupEmails tbody tr", { timeout: 10000 }).should("have.length.greaterThan", 0);
        cy.contains("boby@example.com");
        cy.get(".merge-people").should("not.exist");
    });

    it("Duplicate Emails lets an admin merge the people sharing an address", () => {
        cy.setupAdminSession();
        cy.visit("/people/email/duplicate");
        cy.contains("#dupEmails tbody tr", "tony.wade@example.com", { timeout: 10000 }).find(".merge-people").click();
        cy.location("pathname").should("match", /\/admin\/people\/merge$/);
        cy.location("search").should("eq", "?winner=3&duplicate=35");
        cy.get("#merge-summary-duplicate").should("be.visible");
    });

    it("Duplicate Emails merges a larger group two ticked records at a time", () => {
        cy.setupAdminSession();
        cy.visit("/people/email/duplicate");
        cy.contains("#dupEmails tbody tr", "boby@example.com", { timeout: 10000 }).within(() => {
            cy.get("button.merge-people").should("be.disabled");
            cy.get(".merge-pick").eq(0).check();
            cy.get("button.merge-people").should("be.disabled");
            cy.get(".merge-pick").eq(1).check();
            cy.get(".merge-pick").eq(2).should("be.disabled");
            cy.get("button.merge-people").click();
        });
        cy.location("search").should("match", /^\?winner=\d+&duplicate=\d+$/);
        cy.get("#merge-summary-duplicate").should("be.visible");
    });

    it("Duplicate Emails warns that sharers cannot sign in to the member portal", () => {
        cy.setupAdminSession();
        cy.getSystemConfig("bMemberSignIn").then((saved) => {
            cy.setSystemConfig("bMemberSignIn", "1");
            cy.visit("/people/email/duplicate");
            cy.get("#dupEmailsSignInWarning").should("be.visible").find('a[href$="/people/sign-in-email"]').should("exist");
            cy.restoreSystemConfig("bMemberSignIn", saved);
        });
    });

    it("People Without Emails lists people and filters them by age", () => {
        cy.visit("/people/email/missing");
        cy.contains("h2", "People Without Emails").should("exist");
        cy.contains("People with no personal or work email on record").should("exist");
        cy.get(".breadcrumb").within(() => {
            cy.contains("People Reports").should("exist");
            cy.contains("People Without Emails").should("exist");
        });
        cy.get("#noEmails tbody tr", { timeout: 10000 }).should("have.length.greaterThan", 0);
        cy.get("#personCount").should("not.have.class", "d-none").and("not.be.empty");

        // Adults filter
        cy.get("#ageFilter").contains("Adults").click();
        cy.get("#ageFilter").contains("Adults").should("have.class", "active");

        // Children filter
        cy.get("#ageFilter").contains("Children").click();
        cy.get("#ageFilter").contains("Children").should("have.class", "active");

        // Everyone resets to full list
        cy.get("#ageFilter").contains("Everyone").click();
        cy.get("#ageFilter").contains("Everyone").should("have.class", "active");
        cy.get("#noEmails tbody tr").should("have.length.greaterThan", 0);
    });
});
