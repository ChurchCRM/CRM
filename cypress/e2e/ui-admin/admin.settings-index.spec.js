/// <reference types="cypress" />

describe("Admin Settings page", () => {
    const monthsBack = "iCalendarFeedMonthsBack";
    let original;

    before(() => cy.getSystemConfig(monthsBack).then((value) => { original = value; }));
    after(() => cy.restoreSystemConfig(monthsBack, original));
    beforeEach(() => cy.setupAdminSession());

    it("saves a public feed preset and shows it after reloading", () => {
        const preset = original === "3" ? "6" : "3";
        cy.visit("/admin/settings#publicCalendarSettings");
        cy.intercept("POST", `**/admin/api/system/config/${monthsBack}`).as("saveMonths");
        cy.get(`#${monthsBack}`).should("be.enabled").select(preset);
        cy.wait("@saveMonths").its("response.statusCode").should("eq", 200);
        cy.reload();
        cy.get(`#${monthsBack}`).should("have.value", preset);
    });

    it("links to every settings page and is reachable from the Admin menu", () => {
        cy.visit("/admin/");
        cy.get("#sidebar-menu a[href$='/admin/settings']").should("exist");

        cy.visit("/admin/settings");
        [
            "/admin/system/church-info",
            "/admin/system/localization",
            "/admin/system/feature-toggles",
            "/admin/system/access",
            "/admin/email",
            "/admin/people",
            "/admin/member-portal",
            "/admin/ministry-settings",
            "/admin/system/report-settings",
        ].forEach((path) => cy.get(`#settingsIndex a.card[href$='${path}']`).should("be.visible"));
        for (const name of ["iCalendarFeedMonthsBack", "iCalendarFeedMonthsAhead", "iCalendarFeedMaxEvents"]) {
            cy.get(`#publicCalendarSettings select[name="${name}"]`).should("be.enabled")
                .find('option[value="0"]').should("have.text", "Unlimited");
        }
        cy.get("#quickSearchSettings .settings-panel-fields").should("not.be.disabled");
        cy.get("#scheduledTasksSettings .settings-panel-fields").should("not.be.disabled");
    });
});
