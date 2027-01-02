/// <reference types="cypress" />

describe("Access Denied Page", () => {
    beforeEach(() => {
        cy.setupAdminSession();
    });

    describe("Direct Access", () => {
        it("Should display access denied page with default elements", () => {
            cy.visit("/system/access-denied");
            cy.contains("Permission Required").should("be.visible");
            cy.contains("The page you tried to visit requires special permissions").should("be.visible");
            cy.get("a").contains("Go to Dashboard").should("be.visible");
            // Report button should exist and open Issue modal with page path
            cy.get('#errorReportBtn').should('exist').click();
            cy.get('#IssueReportModal').should('be.visible');
            cy.get('input[name="pageName"]').invoke('val').should('include', '/system/access-denied');
            cy.get('#issueDescription').should('exist');
            cy.get('#submitIssue').contains('Open GitHub Issue').should('be.visible');
        });

        it("Should display access denied page without role callout when no role parameter", () => {
            cy.visit("/system/access-denied");
            cy.contains("Permission Required").should("be.visible");
            // The callout should not be visible when no role is specified
            cy.get(".callout-warning").should("not.exist");
        });
    });

    describe("Role Parameter Display", () => {
        it("Should display Admin role description", () => {
            cy.visit("/system/access-denied?role=Admin");
            cy.contains("Permission Required").should("be.visible");
            cy.get(".callout-warning").should("be.visible");
            cy.contains("Required Permission").should("be.visible");
            cy.contains("Administrator privileges").should("be.visible");
            // Report button should include role in pageName
            cy.get('#errorReportBtn').click();
            cy.get('#IssueReportModal').should('be.visible');
            cy.get('input[name="pageName"]').invoke('val').should('include', 'role=Admin');
        });

        it("Should display Finance role description", () => {
            cy.visit("/system/access-denied?role=Finance");
            cy.contains("Permission Required").should("be.visible");
            cy.get(".callout-warning").should("be.visible");
            cy.contains("Finance access").should("be.visible");
        });

        it("Should display ManageGroups role description", () => {
            cy.visit("/system/access-denied?role=ManageGroups");
            cy.contains("Permission Required").should("be.visible");
            cy.get(".callout-warning").should("be.visible");
            cy.contains("Group management access").should("be.visible");
        });

        it("Should display EditRecords role description", () => {
            cy.visit("/system/access-denied?role=EditRecords");
            cy.contains("Permission Required").should("be.visible");
            cy.get(".callout-warning").should("be.visible");
            cy.contains("Edit records permission").should("be.visible");
        });

        it("Should display DeleteRecords role description", () => {
            cy.visit("/system/access-denied?role=DeleteRecords");
            cy.contains("Permission Required").should("be.visible");
            cy.get(".callout-warning").should("be.visible");
            cy.contains("Delete records permission").should("be.visible");
        });

        it("Should display AddRecords role description", () => {
            cy.visit("/system/access-denied?role=AddRecords");
            cy.contains("Permission Required").should("be.visible");
            cy.get(".callout-warning").should("be.visible");
            cy.contains("Add records permission").should("be.visible");
        });

        it("Should display Notes role description", () => {
            cy.visit("/system/access-denied?role=Notes");
            cy.contains("Permission Required").should("be.visible");
            cy.get(".callout-warning").should("be.visible");
            cy.contains("Notes access").should("be.visible");
        });

        it("Should display AddEvent role description", () => {
            cy.visit("/system/access-denied?role=AddEvent");
            cy.contains("Permission Required").should("be.visible");
            cy.get(".callout-warning").should("be.visible");
            cy.contains("Add event permission").should("be.visible");
        });

        it("Shows the role-screen description for a registered permission key", () => {
            cy.visit("/system/access-denied?role=communication.log.read");
            cy.get(".callout-warning").should("be.visible").and("contain.text", "Read other users' email and text logs");
        });

        it("Shows the permission description for the legacy Email name", () => {
            cy.visit("/system/access-denied?role=Email");
            cy.get(".callout-warning").should("be.visible").and("contain.text", "Email people and groups");
        });

        it("Omits an unknown role from the page and issue report", () => {
            cy.visit("/system/access-denied?role=UnknownRole");
            cy.contains("Permission Required").should("be.visible");
            cy.get(".callout-warning").should("not.exist");
            cy.get("body").should("not.contain.text", "UnknownRole");
            cy.get("#errorReportBtn").click();
            cy.get("#IssueReportModal").should("be.visible");
            cy.get('input[name="pageName"]').invoke("val").should("match", /\/system\/access-denied$/);
        });
    });

    describe("Dashboard Navigation", () => {
        it("Should redirect to dashboard when clicking Go to Dashboard button", () => {
            cy.visit("/system/access-denied?role=Admin");
            cy.get("a").contains("Go to Dashboard").click();
            cy.url().should("include", "/people/dashboard");
            cy.contains("Dashboard").should("be.visible");
        });
    });

    describe("Page Styling", () => {
        it("Should display card with alert icon", () => {
            cy.visit("/system/access-denied?role=Admin");
            cy.get(".card.shadow-sm").should("exist");
            cy.get(".card.shadow-sm").contains("Permission Required").should("be.visible");
            cy.get('.card.shadow-sm i.fa-solid.fa-circle-exclamation').should("exist");
        });

        it("Should display warning callout for role information", () => {
            cy.visit("/system/access-denied?role=Finance");
            // Callout may use legacy `callout-warning` or Bootstrap `alert-warning`
            cy.get('.callout-warning, .callout.callout-warning, .alert-warning').should("exist");
            cy.get('.callout-warning i.fa-key, .callout-warning i.fa-key, .alert-warning i.fa-key, .alert-warning i.fa-key').should("exist");
        });
    });
});

describe("Access Denied Redirect for Standard User", () => {
    beforeEach(() => {
        cy.setupStandardSession();
    });

    it("Standard user accessing admin page should be redirected to access-denied", () => {
        // Standard user tries to access admin-only page
        cy.visit("/admin/system/debug", { failOnStatusCode: false });
        // Should be redirected to access-denied page with Admin role
        cy.url().should("include", "/system/access-denied");
        cy.url().should("include", "role=Admin");
        cy.contains("Administrator privileges").should("be.visible");
    });
});
