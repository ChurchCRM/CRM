/// <reference types="cypress" />

import { addZipSuggestion, createFamilyWithWrongZip } from "../../../../support/address-suggestion-fixtures";

describe("API Private Address Suggestions (#10273)", () => {
    const SETTINGS = ["bSuggestAddressCorrections", "sGeocoderProviders"];
    const original = {};
    const familyIds = [];

    const suggestionsFor = (familyId) =>
        cy
            .makePrivateAdminAPICall("GET", "/api/address-suggestions")
            .then(({ body }) => body.suggestions.filter((s) => s.type === "family" && s.recordId === familyId));

    const familyZip = (familyId) =>
        cy.makePrivateAdminAPICall("GET", `/api/family/${familyId}`).then(({ body }) => body.Zip);

    const newFamily = () =>
        createFamilyWithWrongZip(`AddrApi${Cypress._.random(0, 1e6)}`).then((id) => {
            familyIds.push(id);
            return cy.wrap(id);
        });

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

    it("offers nothing while the setting is off", () => {
        cy.setSystemConfig("bSuggestAddressCorrections", "0");
        newFamily().then((familyId) => {
            addZipSuggestion(familyId, "10118");
            suggestionsFor(familyId).should("have.length", 0);
        });
    });

    it("applies an accepted suggestion once and retires the others for the old address", () => {
        cy.setSystemConfig("bSuggestAddressCorrections", "1");
        newFamily().then((familyId) => {
            addZipSuggestion(familyId, "10118");
            addZipSuggestion(familyId, "10119");
            suggestionsFor(familyId).then(([first, second]) => {
                expect(first.changes).to.deep.equal([{ field: "zip", label: "Zip", from: "10001", to: "10118" }]);

                cy.makePrivateEditRecordsAPICall("POST", `/api/address-suggestions/${first.id}/accept`);
                familyZip(familyId).should("eq", "10118");
                suggestionsFor(familyId).should("have.length", 0);
                cy.makePrivateAdminAPICall("POST", `/api/address-suggestions/${first.id}/accept`, null, 404);
                cy.makePrivateAdminAPICall("POST", `/api/address-suggestions/${second.id}/accept`, null, 404);
                familyZip(familyId).should("eq", "10118");
            });
        });
    });

    it("leaves the record alone when a suggestion is dismissed", () => {
        cy.setSystemConfig("bSuggestAddressCorrections", "1");
        newFamily().then((familyId) => {
            addZipSuggestion(familyId, "10118");
            suggestionsFor(familyId).then(([suggestion]) => {
                cy.makePrivateAdminAPICall("POST", `/api/address-suggestions/${suggestion.id}/dismiss`);
                familyZip(familyId).should("eq", "10001");
                suggestionsFor(familyId).should("have.length", 0);
            });
        });
    });

    it("suggests the ZIP the US Census Bureau matched when a family is geocoded", () => {
        cy.setSystemConfig("bSuggestAddressCorrections", "1");
        cy.setSystemConfig("sGeocoderProviders", "US Census");
        newFamily().then((familyId) => {
            cy.makePrivateAdminAPICall("POST", `/api/family/${familyId}/geocode`, null, [200, 400], 40000).then(
                ({ status }) => {
                    // 400 is the live service not answering; nothing to compare then.
                    suggestionsFor(familyId).then((found) => {
                        expect(found.map((s) => s.changes.map((c) => [c.field, c.to]))).to.deep.equal(
                            status === 200 ? [[["zip", "10118"]]] : [],
                        );
                    });
                },
            );
        });
    });
});
