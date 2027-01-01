/// <reference types="cypress" />

const SETTINGS = {
    sLanguage: "fr_FR",
    sDateFormatNoYear: "j F",
};

describe("Event Types recurrence localization (#14985)", () => {
    const original = {};
    let originalUserLocale;
    const stamp = Date.now().toString().slice(-6);
    const monthlyName = `I18n Monthly ${stamp}`;
    const yearlyName = `I18n Yearly ${stamp}`;
    const createdTypeIds = [];

    before(() => {
        Object.keys(SETTINGS).forEach((key) => {
            cy.getSystemConfig(key).then((value) => {
                original[key] = value;
            });
        });
        cy.makePrivateAdminAPICall("GET", "/api/user/1/setting/ui.locale", null, 200).then(({ body }) => {
            originalUserLocale = body.value;
        });
        Object.entries(SETTINGS).forEach(([key, value]) => {
            cy.setSystemConfig(key, value);
        });
        cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: "fr_FR" }, 200);

        cy.setupAdminSession({ forceLogin: true });

        // Create monthly event type (day 1).
        cy.visit("/event/types/new");
        cy.get("#newEvtName").type(monthlyName);
        cy.get("#recurMonthly").check({ force: true });
        cy.get('select[name="newEvtRecurDOM"]').should("not.be.disabled").select("1");
        cy.get('form[name="UpdateEventNames"] button[type="submit"]').click();
        cy.url().should("match", /\/event\/types$/);

        // Create yearly event type (December 25).
        cy.visit("/event/types/new");
        cy.get("#newEvtName").type(yearlyName);
        cy.get("#recurYearly").check({ force: true });
        cy.get('input[name="newEvtRecurDOY"]').should("not.be.disabled").clear().type("2026-12-25");
        cy.get('form[name="UpdateEventNames"] button[type="submit"]').click();
        cy.url().should("match", /\/event\/types$/);

        // Capture created IDs for teardown.
        cy.contains("tr", monthlyName)
            .find(".delete-type-btn")
            .invoke("attr", "data-type-id")
            .then((id) => {
                if (id) createdTypeIds.push(id);
            });
        cy.contains("tr", yearlyName)
            .find(".delete-type-btn")
            .invoke("attr", "data-type-id")
            .then((id) => {
                if (id) createdTypeIds.push(id);
            });
    });

    after(() => {
        createdTypeIds.forEach((id) => {
            cy.request({
                method: "POST",
                url: `/event/types/${id}/delete`,
                failOnStatusCode: false,
            });
        });
        Object.keys(SETTINGS).forEach((key) => {
            cy.restoreSystemConfig(key, original[key]);
        });
        if (originalUserLocale !== undefined) {
            cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: originalUserLocale }, 200);
        }
    });

    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("omits English ordinals from the day pickers outside English", () => {
        cy.visit("/event/types/new");
        cy.get('select[name="newEvtRecurDOM"] option[value="1"]').invoke("text").then((text) => {
            expect(text.trim()).to.equal("1");
        });
        cy.get('select[name="newEvtRecurDOM"] option[value="2"]').invoke("text").then((text) => {
            expect(text.trim()).to.equal("2");
        });

        cy.visit("/event/repeat-editor");
        cy.get('#RecurDOM option[value="1"]').invoke("text").then((text) => {
            expect(text.trim()).to.equal("1");
        });
        cy.get('#RecurDOM option[value="2"]').invoke("text").then((text) => {
            expect(text.trim()).to.equal("2");
        });
    });

    it("formats monthly recurrence without English ordinal and yearly recurrence in church date format", () => {
        cy.visit("/event/types");

        cy.contains("tr", monthlyName).should("exist").and("not.contain.text", "1st");
        cy.contains("tr", yearlyName)
            .should("exist")
            .and("contain.text", "25 Décembre")
            .and("not.contain.text", "12-25");
    });
});
