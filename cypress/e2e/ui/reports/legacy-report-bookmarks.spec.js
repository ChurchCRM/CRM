/// <reference types="cypress" />

// #12613: bookmarks to the two report pages removed in #12592
// (DirectoryReports.php and FinancialReports.php) must keep working.
describe("Legacy report bookmarks (#12613)", () => {
    context("signed in as an administrator", () => {
        beforeEach(() => {
            cy.setupAdminSession();
        });

        it("DirectoryReports.php lands on People Directory", () => {
            cy.visit("/DirectoryReports.php");
            cy.location("pathname").should("match", /\/people\/reports\/directory$/);
            cy.contains("Directory Reports");
        });

        it("DirectoryReports.php?cartdir=M keeps the cart directory case", () => {
            cy.visit("/DirectoryReports.php?cartdir=M");
            cy.location("pathname").should("match", /\/people\/reports\/directory$/);
            cy.location("search").should("include", "cartdir=M");
            cy.get('input[type="hidden"][name="cartdir"]').should("have.value", "M");
        });

        it("FinancialReports.php lands on Financial Reports", () => {
            cy.visit("/FinancialReports.php");
            cy.location("pathname").should("match", /\/finance\/reports\/?$/);
            cy.contains("Financial Reports");
        });

        it("FinancialReports.php?ReportType=Zero Givers lands on Zero Givers", () => {
            cy.visit("/FinancialReports.php?ReportType=Zero%20Givers&DateStart=1990-01-01&DateEnd=1990-12-31");
            cy.location("pathname").should("match", /\/finance\/reports\/zero-givers$/);
            cy.location("search").should("include", "DateStart=1990-01-01");
            cy.location("search").should("include", "DateEnd=1990-12-31");
            cy.contains("Zero Givers");
        });
    });

    context("signed in as a staff user with no permission flags", () => {
        beforeEach(() => cy.setupLoginSession("legacy-bookmarks-noperm", "noperm.user", "changeme"));

        it("can still follow the Directory Reports bookmark (staff page)", () => {
            cy.visit("/DirectoryReports.php");
            cy.location("pathname").should("match", /\/people\/reports\/directory$/);
        });

        it("cannot follow the Financial Reports bookmark (Finance permission kept)", () => {
            cy.visit("/FinancialReports.php", { failOnStatusCode: false });
            cy.location("pathname").should("not.match", /\/finance\/reports\/?$/);
            cy.get("#financeReports").should("not.exist");
        });
    });
});
