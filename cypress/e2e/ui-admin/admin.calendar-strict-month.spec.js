/// <reference types="cypress" />
import { ALL_EVENTS } from "../../support/event-list";

/**
 * Strict month settings: the Month view and the printed calendar show only their month's days.
 * https://github.com/ChurchCRM/CRM/issues/9573
 */
const MONTH = "2031-03";
// March 2031 starts on a Saturday and ends on a Monday, so its grid has days on both sides.
const LEADING_DAY = "2031-02-28";
const TRAILING_DAY = "2031-04-02";
const PREFIX = "STRICTMONTH";
const CROSSING = `${PREFIX} Retreat`;
const NEXT_MONTH = `${PREFIX} April Only`;
const SETTINGS = ["bCalendarStrictMonth", "bCalendarStrictPrint"];
const PRINT_STATUS = "[data-calendar-print-status]";
const PREPARING = "Preparing the calendar for printing…";

const day = (grid, isoDay) => cy.get(`${grid} [data-date="${isoDay}"]`);

const setStrict = (month, print) => {
    cy.setSystemConfig("bCalendarStrictMonth", month ? "1" : "0");
    cy.setSystemConfig("bCalendarStrictPrint", print ? "1" : "0");
    cy.setupAdminSession();
};

const assertStrict = (grid) => {
    day(grid, `${MONTH}-01`).should("exist");
    day(grid, `${MONTH}-31`).should("exist");
    day(grid, LEADING_DAY).should("not.exist");
    day(grid, TRAILING_DAY).should("not.exist");
    cy.get(grid).should("contain", CROSSING).and("not.contain", NEXT_MONTH);
};

const assertAdjacentDays = (grid) => {
    day(grid, LEADING_DAY).should("exist");
    day(grid, TRAILING_DAY).should("exist");
    cy.get(grid).should("contain", CROSSING).and("contain", NEXT_MONTH);
};

const openMonthView = (afterNavigation) => {
    cy.visit("/event/calendars");
    // Settle before navigating: CRM.fullcalendar is assigned when the Calendar
    // is constructed, but it only renders (and starts its first feed fetch)
    // after an async locale step. A changeView issued in that window can be
    // lost, so the target month's feed request never occurs and a following
    // cy.wait on that feed times out with "No request ever occurred"
    // (master run 47740676790). Wait until the grid has rendered and the
    // initial load has settled before changing the view.
    cy.window({ timeout: 20000 }).should((win) => {
        expect(win.CRM.fullcalendar, "calendar").to.exist;
        expect(win.document.querySelectorAll('#calendar [data-date]').length, "calendar rendered").to.be.greaterThan(0);
        expect(win.CRM.isCalendarLoading, "calendar load settled").to.eq(false);
    });
    cy.get(".calendarSelectionBox").should("exist");
    cy.window().then((win) => {
        win.CRM.fullcalendar.changeView("dayGridMonth", `${MONTH}-15`);
        afterNavigation?.(win);
    });
};

const assertBrowserPrint = (assertPrinted, assertScreen) => {
    cy.window().then((win) => win.dispatchEvent(new win.Event("beforeprint")));
    assertPrinted("#calendar");
    cy.window().then((win) => win.dispatchEvent(new win.Event("afterprint")));
    assertScreen("#calendar");
};

const openPrintView = () => {
    cy.visit(`event/calendars/print?month=${MONTH}&calendars=user-1`);
    cy.get('#calendarPrintSheet[data-loaded="true"]', { timeout: 20000 }).should("exist");
};

describe("Administrator keeps each calendar month on its own sheet", () => {
    const original = {};
    const eventTitles = [CROSSING, NEXT_MONTH];

    before(() => {
        cy.rememberTestEnv(["admin.api.key"]);
        SETTINGS.forEach((name) => {
            cy.getSystemConfig(name).then((value) => {
                original[name] = value;
            });
        });
        [
            [CROSSING, `${LEADING_DAY}T10:00:00`, `${MONTH}-02T11:00:00`],
            [NEXT_MONTH, `${TRAILING_DAY}T10:00:00`, `${TRAILING_DAY}T11:00:00`],
        ].forEach(([Title, Start, End]) => {
            cy.makePrivateAdminAPICall("POST", "/api/events", {
                Title,
                Type: 1,
                Start,
                End,
                PinnedCalendars: [1],
            });
        });
    });

    after(() => {
        SETTINGS.forEach((name) => cy.restoreSystemConfig(name, original[name]));
        cy.makePrivateAdminAPICall("GET", ALL_EVENTS, null, 200).then(({ body }) => {
            cy.cleanupEvents(body.Events.filter((event) => eventTitles.includes(event.Title)).map((event) => event.Id));
        });
    });

    it("saves both settings from the Calendar section of Admin Settings", () => {
        setStrict(false, false);
        cy.visit("admin/settings#publicCalendarSettings");
        cy.get("#publicCalendarSettings .settings-panel-fields").should("not.be.disabled");
        SETTINGS.forEach((name) => {
            cy.intercept("POST", `**/admin/api/system/config/${name}`).as(name);
            cy.get(`#publicCalendarSettings [name="${name}"]`).check({ force: true });
            cy.wait(`@${name}`).its("response.statusCode").should("eq", 200);
        });
        cy.reload();
        SETTINGS.forEach((name) => cy.get(`#publicCalendarSettings [name="${name}"]`).should("be.checked"));
    });

    it("shows the adjacent months on screen and on paper while both settings are off", () => {
        setStrict(false, false);

        openMonthView();
        assertAdjacentDays("#calendar");
        assertBrowserPrint(assertAdjacentDays, assertAdjacentDays);

        openPrintView();
        assertAdjacentDays("#calendarPrintGrid");
        cy.get("#calendarPrintGrid a").should("not.exist");
    });

    // This test holds the adjacent-month feed on purpose: the intercept handler's
    // promise resolves only when the test releases it, after the print-state
    // assertions. Cypress bounds a handler promise by defaultCommandTimeout
    // (5s), which a loaded CI runner can exceed while those assertions retry,
    // so this test raises its own limit; the hold is synchronization, not a wait
    // on the app.
    it("prepares adjacent events for printing after closing an early preview", { defaultCommandTimeout: 30000 }, () => {
        setStrict(true, false);

        let releaseFeed;
        const delayedFeed = new Cypress.Promise((resolve) => {
            releaseFeed = resolve;
        });
        const calendarFeed = { method: "GET", pathname: "**/api/calendars/1/fullcalendar" };
        cy.intercept({
            ...calendarFeed,
            query: { start: `${LEADING_DAY.slice(0, 7)}-*` },
        }, (request) => delayedFeed.then(() => request.continue())).as("printGridEvents");

        openMonthView((win) => {
            win.dispatchEvent(new win.Event("beforeprint"));
        });
        // FullCalendar may drop the month-only request for the wider print range, so
        // the test waits on the print preview, not on a particular feed request.
        cy.window().then((win) => new Cypress.Promise((resolve) => win.setTimeout(resolve, 0)));
        cy.get(PRINT_STATUS).should("contain.text", PREPARING);
        day("#calendar", TRAILING_DAY).should("exist");
        cy.get("#calendar").should("not.contain", NEXT_MONTH);

        cy.window().then((win) => win.dispatchEvent(new win.Event("afterprint")));
        day("#calendar", TRAILING_DAY).should("not.exist");
        cy.get(PRINT_STATUS).should("be.visible").and("contain.text", PREPARING);
        cy.then(() => releaseFeed());
        cy.wait("@printGridEvents").its("response.statusCode").should("eq", 200);
        cy.get(PRINT_STATUS).should("be.visible").and("contain.text", "Calendar ready to print.");
        assertStrict("#calendar");

        // Check synchronously at beforeprint, when the browser captures the grid.
        cy.window().then((win) => {
            win.dispatchEvent(new win.Event("beforeprint"));
            const grid = win.document.querySelector("#calendar");
            expect(grid.querySelector(`[data-date="${TRAILING_DAY}"]`).textContent).to.contain(NEXT_MONTH);
            win.dispatchEvent(new win.Event("afterprint"));
        });
        assertStrict("#calendar");

        openPrintView();
        assertAdjacentDays("#calendarPrintGrid");
    });

    it("keeps the screen and the browser's print on the month with both settings on", () => {
        setStrict(true, true);

        openMonthView();
        assertStrict("#calendar");
        assertBrowserPrint(assertStrict, assertStrict);
    });

    it("prints only the month with the print setting on, from the print view and the browser's print", () => {
        setStrict(false, true);

        openMonthView();
        assertAdjacentDays("#calendar");
        assertBrowserPrint(assertStrict, assertAdjacentDays);

        // Cypress cannot follow window.print(), so stop at the page the Print button opens.
        cy.get("#calendarPrintLink").click();
        cy.location("pathname").should("match", /\/event\/calendars\/print$/);
        cy.location("search").should("include", `month=${MONTH}`).and("include", "user-1");
        cy.get('#calendarPrintSheet[data-loaded="true"]', { timeout: 20000 }).should("exist");
        assertStrict("#calendarPrintGrid");
        cy.get("#calendarPrintButton").should("be.enabled");

        cy.get("#calendarPrintNext").click();
        day("#calendarPrintGrid", TRAILING_DAY).should("exist");
        day("#calendarPrintGrid", `${MONTH}-31`).should("not.exist");
    });

    it("switches the print view to a list and keeps the list layout when moving to the next month (#12189)", () => {
        setStrict(false, true);

        openPrintView();
        cy.get("#calendarPrintGridView").should("have.attr", "aria-current", "page");
        cy.get("#calendarPrintGrid.calendar-print-list").should("not.exist");

        cy.get("#calendarPrintListView").click();
        cy.location("search").should("include", `month=${MONTH}`).and("include", "view=list").and("include", "user-1");
        cy.get('#calendarPrintSheet[data-loaded="true"]', { timeout: 20000 }).should("exist");
        cy.get("#calendarPrintListView").should("have.attr", "aria-current", "page");
        cy.get('#calendarPrintGrid.calendar-print-list [role="list"]').should("exist").and("contain", CROSSING).and("not.contain", NEXT_MONTH);

        cy.get("#calendarPrintNext").click();
        cy.location("search").should("include", "month=2031-04").and("include", "view=list").and("include", "user-1");
        cy.get('#calendarPrintSheet[data-loaded="true"]', { timeout: 20000 }).should("exist");
        cy.get('#calendarPrintGrid.calendar-print-list [role="list"]').should("exist").and("contain", NEXT_MONTH);
    });
});
