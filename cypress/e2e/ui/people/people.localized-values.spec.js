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

    it("translates a stock property name", () => {
        const personId = 2;
        const propertyId = 1; // "Disabled", translated in Arabic as "معطل"
        const unassign = () =>
            cy.makePrivateAdminAPICall("DELETE", `/api/people/properties/person/${personId}/${propertyId}`, null, [200, 404]);

        cy.setupAdminSession({ forceLogin: true });
        unassign();
        cy.visit(`/people/view/${personId}`);
        cy.get("#add-person-property-btn").click();
        cy.get("#input-person-properties").select(String(propertyId));
        cy.get("#prompt-box textarea").type("needs a ramp");
        cy.get("#assign-property-btn").click();
        cy.contains(".list-group-item", "معطل", { timeout: 15000 }).should("exist");
        unassign();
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

    it("translates the classification on the cart-to-event page", () => {
        cy.setupAdminSession({ forceLogin: true });
        // Person 2 is a stock member; the cart page renders its classification.
        cy.makePrivateAdminAPICall("POST", "/api/cart/", { Persons: [2] }, [200, 201]);
        cy.visit("/event/cart-to-event");
        // "Member" is seeded in list_lst and translated in Arabic.
        cy.get("tbody tr").should("contain.text", "الأعضاء").and("not.contain.text", "Member");
    });

    it("translates the classification on the cart-to-group page", () => {
        cy.setupAdminSession({ forceLogin: true });
        cy.makePrivateAdminAPICall("POST", "/api/cart/", { Persons: [2] }, [200, 201]);
        cy.visit("/groups/cart/add");
        cy.get("tbody tr").should("contain.text", "الأعضاء").and("not.contain.text", "Member");
    });
});
