/// <reference types="cypress" />

/**
 * API tests for property definitions:
 *   DELETE /admin/api/properties/definition/{propertyId}
 *   POST /admin/api/properties/definitions (many at once)
 *
 * The admin-only rule is covered by the admin-app row in cypress/support/gates/admin.js.
 */
describe("Admin API Property Definitions", () => {
    it("DELETE returns 404 for a non-existent property definition", () => {
        cy.makePrivateAdminAPICall(
            "DELETE",
            "/admin/api/properties/definition/999999",
            null,
            404,
        );
    });
});

describe("Admin API bulk property definitions", () => {
    it("POST answers 400 for an unknown record type", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/properties/definitions",
            { class: "x", propertyTypeId: 1, names: "Anything" },
            400,
        );
    });

    it("POST answers 400 for a property type of another record type", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/properties/definitions",
            { class: "p", propertyTypeId: 2, names: "Speaks Spanish" },
            400,
        );
    });

    it("POST skips blank, over-long and existing names", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/properties/definitions",
            { class: "g", propertyTypeId: 3, names: `\n   \n${"x".repeat(201)}\nyouth\nSCOUTS` },
            200,
        ).then((response) => {
            expect(response.body).to.include({ created: 0, skipped: 5 });
        });
    });
});
