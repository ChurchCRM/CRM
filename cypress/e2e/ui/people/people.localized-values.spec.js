/// <reference types="cypress" />

describe("People pages in a non-English language", () => {
    const setAdminLanguage = (value) => cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value }, 200);

    before(() => setAdminLanguage("ar_EG"));
    after(() => setAdminLanguage(""));

    it("translates the stock classification and keeps phone numbers left to right", () => {
        cy.setupAdminSession({ forceLogin: true });
        cy.visit("/people/list");
        cy.get("tbody tr").should("contain.text", "الأعضاء");
        cy.get("tbody bdi[dir=ltr]").should("exist");
    });

    it("shows anniversaries as translated dates", () => {
        cy.setupAdminSession({ forceLogin: true });
        cy.intercept("GET", "**/api/families/anniversaries*", {
            families: [{ FamilyId: 1, Name: "Campbell", HasPhoto: false, WeddingDate: "November 30, 2020" }],
        });
        cy.visit("/people/dashboard");
        cy.get("#FamiliesWithAnniversariesDashboardItem tbody tr")
            .should("contain.text", "نوفمبر")
            .and("not.contain.text", "NaN")
            .and("not.contain.text", "November");
    });
});
