/// <reference types="cypress" />

describe("Calendar theme and colour settings (#12190)", () => {
    let originalTheme;
    let originalColor;

    before(() => {
        cy.getSystemConfig("sCalendarTheme").then((v) => {
            originalTheme = v;
        });
        cy.getSystemConfig("sCalendarColor").then((v) => {
            originalColor = v;
        });
    });

    after(() => {
        cy.restoreSystemConfig("sCalendarTheme", originalTheme);
        cy.restoreSystemConfig("sCalendarColor", originalColor);
    });

    it("filters colours to the chosen theme and loads only that theme and palette CSS", () => {
        cy.setupAdminSession();
        cy.intercept("POST", "**/admin/api/system/config/sCalendarTheme").as("saveTheme");
        cy.intercept("POST", "**/admin/api/system/config/sCalendarColor", (req) => {
            if (req.body?.value === "emerald") {
                req.alias = "saveEmerald";
            }
        });

        cy.visit("/admin/settings#calendarSettings");
        cy.get("#calendarSettings .settings-panel-fields").should("not.be.disabled");
        cy.get("#sCalendarTheme").select("classic");
        cy.wait("@saveTheme").its("response.statusCode").should("eq", 200);
        cy.get("#sCalendarColor").should("be.disabled").find("option:selected").should("not.exist");
        cy.get("#sCalendarTheme").select("breezy");
        cy.wait("@saveTheme").its("response.statusCode").should("eq", 200);
        cy.get('#calendarSettings select[name="sCalendarColor"] option:not([disabled])').then(($opts) => {
            expect(Array.from($opts, (o) => o.value)).to.deep.eq(["amber", "emerald", "indigo", "rose"]);
        });
        cy.get('#calendarSettings select[name="sCalendarColor"]').select("emerald");
        cy.wait("@saveEmerald").its("response.statusCode").should("eq", 200);

        cy.visit("/event/calendars");
        cy.get('link[href*="/skin/v2/fc-themes/breezy/theme.css"]').should("exist");
        cy.get('link[href*="/skin/v2/fc-themes/breezy/palettes/emerald.css"]').should("exist");
        cy.get('link[href*="/skin/v2/fc-themes/forma/"]').should("not.exist");

        cy.visit("/event/calendars/print");
        cy.get('link[href*="/skin/v2/fc-themes/breezy/theme.css"]').should("exist");
        cy.get('link[href*="/skin/v2/fc-themes/breezy/palettes/emerald.css"]').should("exist");
    });
});
