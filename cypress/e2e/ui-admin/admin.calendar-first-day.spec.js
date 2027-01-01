/// <reference types="cypress" />

/**
 * First day of the week: every calendar starts its week on the day the church picks.
 * https://github.com/ChurchCRM/CRM/issues/4470
 */
const SETTING = "sCalendarFirstDay";
const MONTH = "2031-03";
// March 2031 starts on a Saturday. The first cell of its grid depends on the first day of the week.
const SUNDAY_START = "2031-02-23";
const MONDAY_START = "2031-02-24";
const SATURDAY_START = "2031-03-01";

const setFirstDay = (value) => {
    cy.setSystemConfig(SETTING, value);
    cy.setupAdminSession();
};

const assertFirstCell = (grid, isoDay) =>
    cy.get(`${grid} [data-date]`, { timeout: 20000 }).should(($days) => {
        const days = [...$days].map((day) => day.getAttribute("data-date")).sort();
        expect(days[0], "first day in the grid").to.eq(isoDay);
    });

const assertCalendarStartsOn = (isoDay) => {
    cy.visit("/event/calendars");
    // The grid renders after an async locale step, and a view change issued before that can be lost.
    cy.window({ timeout: 20000 }).should((win) => {
        expect(win.CRM.fullcalendar, "calendar").to.exist;
        expect(win.document.querySelectorAll("#calendar [data-date]").length, "calendar rendered").to.be.greaterThan(0);
        expect(win.CRM.isCalendarLoading, "calendar load settled").to.eq(false);
    });
    cy.window().then((win) => win.CRM.fullcalendar.changeView("dayGridMonth", `${MONTH}-15`));
    assertFirstCell("#calendar", isoDay);
};

const assertPrintSheetStartsOn = (isoDay) => {
    cy.visit(`/event/calendars/print?month=${MONTH}&calendars=user-1`);
    cy.get('#calendarPrintSheet[data-loaded="true"]', { timeout: 20000 }).should("exist");
    assertFirstCell("#calendarPrintGrid", isoDay);
};

const assertSharedCalendarStartsOn = (url, grid, isoDay) => {
    cy.visit(url);
    cy.window({ timeout: 20000 }).should((win) => {
        expect(win.CRM.fullcalendar, "calendar").to.exist;
        expect(win.document.querySelectorAll(`${grid} [data-date]`).length, "calendar rendered").to.be.greaterThan(0);
    });
    cy.window().then((win) => win.CRM.fullcalendar.changeView("dayGridMonth", `${MONTH}-15`));
    assertFirstCell(grid, isoDay);
};

describe("Administrator chooses the first day of the week", () => {
    let original;

    before(() => {
        cy.getSystemConfig(SETTING).then((value) => {
            original = value;
        });
    });

    after(() => cy.restoreSystemConfig(SETTING, original));

    it("follows the language until a day is chosen", () => {
        expect(original, "shipped default").to.eq("locale");
        setFirstDay("locale");
        assertCalendarStartsOn(SUNDAY_START);
        assertPrintSheetStartsOn(SUNDAY_START);
    });

    it("saves the day from the Calendar section of Admin Settings", () => {
        setFirstDay("locale");
        cy.visit("/admin/settings#calendarSettings");
        cy.get("#calendarSettings .settings-panel-fields").should("not.be.disabled");
        cy.intercept("POST", `**/admin/api/system/config/${SETTING}`).as("saveFirstDay");
        cy.get(`#calendarSettings [name="${SETTING}"]`).select("Monday");
        cy.wait("@saveFirstDay").its("response.statusCode").should("eq", 200);
        cy.reload();
        cy.get(`#calendarSettings [name="${SETTING}"]`).should("have.value", "1");
    });

    it("starts the calendar and its print sheet on the chosen day", () => {
        setFirstDay("1");
        assertCalendarStartsOn(MONDAY_START);
        assertPrintSheetStartsOn(MONDAY_START);

        setFirstDay("6");
        assertCalendarStartsOn(SATURDAY_START);
        assertPrintSheetStartsOn(SATURDAY_START);
    });

    describe("on the public calendar", () => {
        const PUBLIC_API = "bEnableExternalCalendarAPI";
        let originalPublicApi;
        let calendarId;
        let publicUrl;

        before(() => {
            cy.getSystemConfig(PUBLIC_API).then((value) => {
                originalPublicApi = value;
            });
            cy.setSystemConfig(PUBLIC_API, "1");
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/calendars/",
                { Name: `First day ${Date.now()}`, ForegroundColor: "#ffffff", BackgroundColor: "#3788d8" },
                200,
            ).then((created) => {
                calendarId = created.body.Id;
                cy.makePrivateAdminAPICall("POST", `/api/calendars/${calendarId}/NewAccessToken`, null, 200).then((token) => {
                    publicUrl = `/external/calendars/${token.body.AccessToken}`;
                });
            });
        });

        after(() => {
            cy.then(() => calendarId && cy.makePrivateAdminAPICall("DELETE", `/api/calendars/${calendarId}`, null, 200));
            cy.then(() => cy.restoreSystemConfig(PUBLIC_API, originalPublicApi));
        });

        it("follows the language, then the chosen day", () => {
            cy.setSystemConfig(SETTING, "locale");
            cy.then(() => assertSharedCalendarStartsOn(publicUrl, "#calendar", SUNDAY_START));

            cy.setSystemConfig(SETTING, "1");
            cy.then(() => assertSharedCalendarStartsOn(publicUrl, "#calendar", MONDAY_START));
        });
    });

    describe("on the member portal calendar", () => {
        const MEMBER = 100;
        let originalShared;

        before(() => {
            cy.getMemberPortalCalendars().then((shared) => {
                originalShared = shared;
            });
            cy.shareMemberPortalCalendars([{ type: "calendar", id: 1 }]);
        });

        after(() => cy.then(() => originalShared && cy.shareMemberPortalCalendars(originalShared)));

        it("follows the language, then the chosen day", () => {
            cy.setSystemConfig(SETTING, "locale");
            cy.signInAsMember(MEMBER);
            assertSharedCalendarStartsOn("/portal/calendar", "#portal-calendar", SUNDAY_START);

            cy.setSystemConfig(SETTING, "1");
            cy.signInAsMember(MEMBER);
            assertSharedCalendarStartsOn("/portal/calendar", "#portal-calendar", MONDAY_START);
        });
    });
});
