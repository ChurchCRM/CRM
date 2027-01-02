/// <reference types="cypress" />

import { addZipSuggestion, createFamilyWithWrongZip } from "../../../support/address-suggestion-fixtures";

describe("A secretary reviews address corrections (#10273)", () => {
    const SETTING = "bSuggestAddressCorrections";
    let original;
    const familyIds = [];

    const newFamilyWithSuggestion = (provider) =>
        createFamilyWithWrongZip(`AddrUi${Cypress._.random(0, 1e6)}`).then((id) => {
            familyIds.push(id);
            addZipSuggestion(id, "10118", provider);
            return cy.wrap(id);
        });

    before(() => {
        cy.getSystemConfig(SETTING).then((value) => {
            original = value;
        });
        cy.setSystemConfig(SETTING, "1");
    });

    beforeEach(() => cy.setupStandardSession());

    after(() => {
        cy.restoreSystemConfig(SETTING, original);
        cy.cleanupFamilies(familyIds);
    });

    it("accepts the corrected ZIP on the family page, and dismisses another", () => {
        newFamilyWithSuggestion("LocationIQ").then((familyId) => {
            cy.setupStandardSession();
            cy.visit(`/people/family/${familyId}`);
            cy.get("#addressSuggestionBanner").should("contain", "10001").and("contain", "10118");
            cy.get("#addressSuggestionBanner a[href='https://locationiq.com']").should("be.visible");
            cy.get("#addressSuggestionBanner a[href='https://www.openstreetmap.org/copyright']").should("be.visible");
            cy.get("#addressSuggestionBanner [data-suggestion-action='accept']").click();
            cy.get("#addressSuggestionBanner").should("not.exist");
            cy.contains("10118");
        });
        newFamilyWithSuggestion().then((familyId) => {
            cy.setupStandardSession();
            cy.visit(`/people/family/${familyId}`);
            cy.get("#addressSuggestionBanner [data-suggestion-action='dismiss']").click();
            cy.get("#addressSuggestionBanner").should("not.exist");
            cy.reload();
            cy.contains("10001");
            cy.get("#addressSuggestionBanner").should("not.exist");
        });
    });

    it("accepts several at once from the review list", () => {
        const ids = [];
        newFamilyWithSuggestion().then((id) => ids.push(id));
        newFamilyWithSuggestion().then((id) => ids.push(id));
        cy.then(() => {
            cy.setupStandardSession();
            cy.visit("/people/address-suggestions");
            ids.forEach((id) => {
                cy.get("#addressSuggestionList")
                    .find(`a[href$="/people/family/${id}"]`)
                    .closest("[data-address-suggestion]")
                    .find("[data-suggestion-select]")
                    .check();
            });
            cy.get("#addressSuggestionAcceptSelected").click();
            cy.get(".bootbox .btn-primary").click();
            ids.forEach((id) => {
                cy.get(`#addressSuggestionList a[href$="/people/family/${id}"]`).should("not.exist");
            });
            ids.forEach((id) => {
                cy.visit(`/people/family/${id}`);
                cy.contains("10118");
                cy.get("#addressSuggestionBanner").should("not.exist");
            });
        });
    });
});
