/// <reference types="cypress" />

import { createFamilyWithWrongZip } from "../../support/address-suggestion-fixtures";

describe("API Private Address Suggestions from a live lookup (#10273)", () => {
    const SETTINGS = ["bSuggestAddressCorrections", "sGeocoderProviders"];
    const original = {};
    const familyIds = [];

    before(() => {
        SETTINGS.forEach((name) => {
            cy.getSystemConfig(name).then((value) => {
                original[name] = value;
            });
        });
    });

    after(() => {
        SETTINGS.forEach((name) => cy.restoreSystemConfig(name, original[name]));
        cy.cleanupFamilies(familyIds);
    });

    it("suggests the ZIP the US Census Bureau matched when a family is geocoded", () => {
        cy.setSystemConfig("bSuggestAddressCorrections", "1");
        cy.setSystemConfig("sGeocoderProviders", "US Census");
        createFamilyWithWrongZip(`AddrLive${Cypress._.random(0, 1e6)}`).then((familyId) => {
            familyIds.push(familyId);
            cy.makePrivateAdminAPICall("POST", `/api/family/${familyId}/geocode`, null, [200, 400], 40000).then(
                ({ status }) => {
                    // 400 is the live service not answering; nothing to compare then.
                    cy.makePrivateAdminAPICall("GET", "/api/address-suggestions").then(({ body }) => {
                        const found = body.suggestions.filter((s) => s.type === "family" && s.recordId === familyId);
                        expect(found.map((s) => s.changes.map((c) => [c.field, c.to]))).to.deep.equal(
                            status === 200 ? [[["zip", "10118"]]] : [],
                        );
                    });
                },
            );
        });
    });
});
