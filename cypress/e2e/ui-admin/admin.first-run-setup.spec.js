/// <reference types="cypress" />

describe("Admin unlocks the dashboard on first run", () => {
    const churchInfo = {
        sChurchName: "First Run Test Church",
        sChurchPhone: "(555) 123-4567",
        sChurchEmail: "first-run@example.com",
        sChurchAddress: "123 Main St",
        sChurchCity: "Springfield",
        sChurchZip: "62701",
        iChurchLatitude: "39.7817",
        iChurchLongitude: "-89.6501",
    };
    const configKeys = [...Object.keys(churchInfo), "sChurchState", "sChurchCountry"];
    const originalConfig = {};

    before(() => {
        configKeys.forEach((key) => {
            cy.getSystemConfig(key).then((value) => {
                originalConfig[key] = value;
            });
        });
    });

    after(() => {
        configKeys.forEach((key) => cy.restoreSystemConfig(key, originalConfig[key]));
    });

    it("opens the Admin Dashboard after saving Church Information", () => {
        cy.setSystemConfig("sChurchName", "");
        cy.freshAdminFormLogin();

        cy.location("pathname").should("match", /\/admin\/setup$/);
        cy.contains("h2", /^Set Up Your Data$/).should("be.visible");
        cy.get("#startChurchSetup").click();

        cy.location("pathname").should("match", /\/admin\/system\/church-info$/);
        cy.get("#sChurchName").should("have.value", "");
        Object.entries(churchInfo).forEach(([key, value]) => {
            cy.get(`#${key}`).clear().type(value);
        });
        cy.get("#sChurchCountry").siblings(".ts-wrapper").should("exist");
        cy.intercept("GET", "**/api/public/data/countries/us/states").as("usStates");
        cy.tomSelectByValue("#sChurchCountry", "US");
        cy.wait("@usStates");
        cy.get("#sChurchState").siblings(".ts-wrapper").should("exist");
        cy.tomSelectByValue("#sChurchState", "IL");
        cy.get("#church-info-form button[type=submit]").click();

        cy.location("pathname").should("match", /\/admin\/setup$/);
        cy.get("#setupChoiceImport").should("be.visible");
        cy.visit("/admin/");
        cy.location("pathname").should("match", /\/admin\/$/);
        cy.contains("h2", /^Admin Dashboard$/).should("be.visible");
        cy.contains(".admin-summary", churchInfo.sChurchName).should("be.visible");
    });
});
