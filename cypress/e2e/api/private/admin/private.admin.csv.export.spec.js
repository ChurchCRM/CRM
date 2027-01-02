/// <reference types="cypress" />

/**
 * CSV Export API Tests
 *
 * Pure-API coverage of the the CSV export endpoint endpoint. These tests issue
 * form-encoded POSTs directly against the export endpoint and assert the
 * response status, content-type, and absence of PHP errors in the body.
 *
 * UI-level coverage (opening the report page, choosing filters,
 * clicking Create Report, intercepting the download) lives in
 * cypress/e2e/ui/reports/standard.csv.reports.spec.js.
 */
describe("API Private Admin — CSV Export", () => {
    beforeEach(() => {
        cy.setupAdminApiSession();
    });

    it("should export personal records as CSV", () => {
        cy.downloadExport({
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
        cy.downloadExport({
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
        cy.downloadExport({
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
        cy.downloadExport({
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

    it("returns 400 with a clear message when exporting an empty cart", () => {
        cy.request({
            method: "DELETE",
            url: "/api/cart/",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({}),
        });

        cy.downloadExport({
            method: "POST",
            url: "/admin/export/csv",
            form: true,
            body: {
                FirstName: 1,
                Format: "Default",
                Source: "cart",
            },
            failOnStatusCode: false,
        }).then((response) => {
            expect(response.status).to.eq(400);
            expect(response.body).to.include("Your cart is empty");
            expect(response.body).to.not.include("Fatal error");
            expect(response.body).to.not.include("SQLSTATE");
        });
    });

    it("exports only the people in the cart when Source is cart", () => {
        cy.request({
            method: "DELETE",
            url: "/api/cart/",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({}),
        });

        cy.request({
            method: "POST",
            url: "/api/cart/",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({ Persons: [2, 3] }),
        }).its("status").should("eq", 200);

        cy.downloadExport({
            method: "POST",
            url: "/admin/export/csv",
            form: true,
            body: {
                FirstName: 1,
                Format: "Default",
                Source: "cart",
            },
        }).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.headers["content-type"]).to.include("text/csv");
            const lines = response.body.trim().split(/\r?\n/);
            expect(lines).to.have.length(3);
            const headers = lines[0].split(",").map((h) => h.replace(/"/g, "").trim());
            const personIdIndex = headers.indexOf("Person Id");
            expect(personIdIndex).to.be.greaterThan(-1);
            const exportedIds = lines
                .slice(1)
                .map((line) => line.split(",")[personIdIndex].replace(/"/g, "").trim())
                .sort();
            expect(exportedIds).to.deep.eq(["2", "3"]);
        });

        cy.request({
            method: "DELETE",
            url: "/api/cart/",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({}),
        });
    });
});
