/// <reference types="cypress" />

/**
 * API tests for the CSV import upload and execute endpoints
 *
 * Covers:
 *   POST /admin/api/import/csv/upload
 *   POST /admin/api/import/csv/execute
 *
 * The full upload-map-import flow runs through the UI in
 * cypress/e2e/ui-admin/admin.csvimport.spec.js. These tests cover the requests
 * the endpoints reject, which change no data.
 */
describe("Admin API CSV Import Validation", () => {
    describe("POST /admin/api/import/csv/upload", () => {
        it("returns 400 when no file is sent", () => {
            cy.makePrivateAdminAPICall("POST", "/admin/api/import/csv/upload", {}, 400).then(
                (resp) => {
                    expect(resp.body.success).to.eq(false);
                    expect(resp.body.message).to.eq("No file uploaded");
                },
            );
        });
    });

    describe("POST /admin/api/import/csv/execute", () => {
        it("returns 400 when the request has no token or mapping", () => {
            cy.makePrivateAdminAPICall("POST", "/admin/api/import/csv/execute", {}, 400).then(
                (resp) => {
                    expect(resp.body.success).to.eq(false);
                    expect(resp.body.message).to.eq("Invalid import request");
                },
            );
        });

        it("returns 400 for an unknown upload token", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/admin/api/import/csv/execute",
                { token: "not-a-real-token", mapping: {} },
                400,
            ).then((resp) => {
                expect(resp.body.success).to.eq(false);
            });
        });
    });

    describe("POST /admin/api/import/csv/preview-groups", () => {
        it("rejects an upload token from outside this session", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/admin/api/import/csv/preview-groups",
                { token: "a".repeat(32), mapping: { Group: "Group" } },
                400,
            ).its("body.success").should("eq", false);
        });

        it("requires an authenticated administrator", () => {
            cy.clearCookies();
            cy.apiRequest({ method: "POST", url: "/admin/api/import/csv/preview-groups", body: {}, failOnStatusCode: false })
                .its("status").should("eq", 401);
        });
    });

    for (const action of ["upload", "preview", "execute"]) {
        it(`requires sign-in for roster ${action}`, () => {
            cy.clearCookies();
            cy.apiRequest({
                method: "POST",
                url: `/admin/api/import/roster/${action}`,
                body: {},
                failOnStatusCode: false,
            }).its("status").should("eq", 401);
        });
    }

    it("rejects roster execution without a session upload", () => {
        cy.makePrivateAdminAPICall("POST", "/admin/api/import/roster/execute", { token: "a".repeat(32) }, 400)
            .its("body.success").should("eq", false);
    });
});
