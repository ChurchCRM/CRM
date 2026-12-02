/// <reference types="cypress" />

/**
 * CSV Export API Tests
 *
 * Pure-API coverage of the the CSV export endpoint endpoint. These tests issue
 * form-encoded POSTs directly against the export endpoint and assert the
 * response status, content-type, and absence of PHP errors in the body.
 *
 * UI-level coverage (opening FinancialReports.php, selecting a report type,
 * clicking Create Report, intercepting the download) lives in
 * cypress/e2e/ui/reports/standard.csv.reports.spec.js.
 */
describe("API Private Admin — CSV Export", () => {
    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("should export personal records as CSV", () => {
        cy.request({
            method: "POST",
            url: "/admin/export/csv",
            form: true,
            body: {
                output: "csv",
                Format: "Default",
                Source: "person",
                familyonly: "false"
            }
        }).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.headers["content-type"]).to.include("text/csv");
            expect(response.body).to.not.include("Fatal error");
            expect(response.body).to.not.include("Parse error");
        });
    });

    it("should export family records as rollup CSV", () => {
        // Tests rollup format for family records
        // Validates that family address fallback logic works in CSV export (issue #7937)
        cy.request({
            method: "POST",
            url: "/admin/export/csv",
            form: true,
            body: {
                output: "csv",
                Format: "Rollup",
                Source: "family",
                familyonly: "true"
            }
        }).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.headers["content-type"]).to.include("text/csv");
            // Verify the CSV export works without errors
            expect(response.body).to.not.include("Fatal error");
            expect(response.body).to.not.include("Parse error");
        });
    });

    it("names rollup rows last name first so they sort by surname", () => {
        cy.request({
            method: "POST",
            url: "/admin/export/csv",
            form: true,
            body: {
                output: "csv",
                Format: "Rollup",
                Source: "filters",
            },
        }).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.body).to.include('"Olson, Jon & Sandra"');
            expect(response.body).to.include('"Smith, Paul"');
            expect(response.body).to.not.include("Jon & Sandra Olson");
        });
    });

    it("combines a longer multi-select filter with a shorter one", () => {
        cy.request({
            method: "POST",
            url: "/admin/export/csv",
            form: true,
            body: {
                Format: "Default",
                Source: "filters",
                "Classification[0]": 1,
                "Classification[1]": 2,
                "Classification[2]": 3,
                "FamilyRole[0]": 1,
                "FamilyRole[1]": 2,
            },
        }).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.headers["content-type"]).to.include("text/csv");
            expect(response.body.trim().split("\n").length).to.be.greaterThan(1);
        });
    });
});
