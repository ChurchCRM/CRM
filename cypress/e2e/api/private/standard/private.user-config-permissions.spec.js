/// <reference types="cypress" />

import {
    installUserConfigPermissionFixtures,
    removeUserConfigPermissionFixtures,
} from "../../../../support/user-config-fixtures";

// Issue #10683 — user config API must honor the per-setting permission
// stored on UserConfig rows. bAddEvent and bEmailMailto left with the role
// cutover, so this spec inserts its own default rows and removes them after.
describe("User configuration API write authorization", () => {
    const self = "/api/user/3/config";

    before(() => {
        installUserConfigPermissionFixtures();
    });

    after(() => {
        removeUserConfigPermissionFixtures();
    });

    it("rejects a non-admin write to a protected setting without modifying it", () => {
        cy.makePrivateUserAPICall("POST", `${self}/cypressProtectedSetting`,
            { value: "1" }, 403);
        // Admin can still write the existing blank value, proving this is
        // a per-setting permission check, not a globally disabled endpoint.
        cy.makePrivateAdminAPICall("POST", `${self}/cypressProtectedSetting`,
            { value: "" }, 200);
    });

    it("rejects unknown keys with 404 instead of an uncaught exception", () => {
        cy.makePrivateUserAPICall("POST", `${self}/notARealUserConfig`,
            { value: "invented" }, 404);
        cy.makePrivateAdminAPICall("POST", `${self}/notARealUserConfig`,
            { value: "invented" }, 404);
    });

    it("rejects missing or non-string values before attempting a save", () => {
        cy.makePrivateUserAPICall("POST", `${self}/cypressEditableSetting`, {}, 400);
        cy.makePrivateUserAPICall("POST", `${self}/cypressEditableSetting`,
            { value: ["1"] }, 400);
    });

    it("preserves writes to editable settings for regular users", () => {
        // The inserted default is '1'; this call does not change it.
        cy.makePrivateUserAPICall("POST", `${self}/cypressEditableSetting`,
            { value: "1" }, 200).then(({ body }) => {
                expect(body).to.have.property("cypressEditableSetting", "1");
            });
    });
});
