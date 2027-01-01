/// <reference types="cypress" />

describe("Event type recurrence text localization", () => {
    let originalLocale;

    before(() => {
        cy.makePrivateAdminAPICall("GET", "/api/user/1/setting/ui.locale", null, 200).then(({ body }) => {
            originalLocale = body.value;
        });
    });

    after(() => {
        if (originalLocale !== undefined) {
            cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: originalLocale }, 200);
        }
    });

    it("omits English ordinal suffixes in non-English locales on event type and repeat pages", () => {
        cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: "es_ES" }, 200);
        cy.setupAdminSession();

        cy.visit("/event/types/new");
        cy.get('select[name="newEvtRecurDOM"] option[value="1"]').should("have.text", "1");
        cy.get('select[name="newEvtRecurDOM"] option[value="2"]').should("have.text", "2");
        cy.get('select[name="newEvtRecurDOM"] option[value="3"]').should("have.text", "3");

        cy.visit("/event/repeat-editor");
        cy.get('#RecurDOM option[value="1"]').invoke("text").invoke("trim").should("eq", "1");
        cy.get('#RecurDOM option[value="2"]').invoke("text").invoke("trim").should("eq", "2");
        cy.get('#RecurDOM option[value="3"]').invoke("text").invoke("trim").should("eq", "3");
    });

    it("keeps English ordinal suffixes in en_US", () => {
        cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: "en_US" }, 200);
        cy.setupAdminSession();

        cy.visit("/event/types/new");
        cy.get('select[name="newEvtRecurDOM"] option[value="1"]').should("have.text", "1st");
        cy.get('select[name="newEvtRecurDOM"] option[value="2"]').should("have.text", "2nd");
    });
});
