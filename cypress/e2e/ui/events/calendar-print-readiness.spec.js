/// <reference types="cypress" />

const PRINT_STATUS = "[data-calendar-print-status]";
const FAILED_MESSAGE = "Some events could not be loaded.";
const READY_MESSAGE = "Calendar ready to print.";
const MONTH = "2031-03";
const LEADING_MONTH = "2031-02";

const secondStaffCalendar = ($boxes) =>
    [...$boxes].find((box) => box.dataset.calendartype === "user" && box.dataset.calendarid !== "1");

// March 2031 starts on a Saturday, so its print range starts in February while the screen range starts on the 1st.
const openCalendar = (onPrintRangeRequest) => {
    cy.setSystemConfig("bCalendarStrictMonth", "1");
    cy.setSystemConfig("bCalendarStrictPrint", "0");
    cy.setupAdminSession();

    cy.intercept(
        {
            method: "GET",
            pathname: "**/api/calendars/1/fullcalendar",
            query: { start: `${LEADING_MONTH}-*` },
        },
        onPrintRangeRequest,
    );

    cy.visit("/event/calendars");
    cy.window({ timeout: 20000 }).should((win) => {
        expect(win.CRM.fullcalendar, "calendar").to.exist;
        expect(win.document.querySelectorAll("#calendar [data-date]").length, "calendar rendered").to.be.greaterThan(0);
        expect(win.CRM.isCalendarLoading, "calendar load settled").to.eq(false);
    });
    cy.get(".calendarSelectionBox").should("exist");
    cy.get('[data-bs-target="#calendarSidebar"]').click();
    cy.get("#calendarSidebar").should("be.visible");
};

const showFailedMonth = () => {
    cy.window().then((win) => win.CRM.fullcalendar.changeView("dayGridMonth", `${MONTH}-15`));
    cy.wait("@failedPrintPreload").its("response.statusCode").should("eq", 500);
    cy.window().its("CRM.isCalendarLoading").should("eq", false);
    cy.get(PRINT_STATUS).should("contain.text", FAILED_MESSAGE);
};

describe("Calendar print readiness", () => {
    let originalStrictMonth;
    let originalStrictPrint;

    before(() => {
        cy.setupAdminSession();
        cy.getSystemConfig("bCalendarStrictMonth").then((value) => {
            originalStrictMonth = value;
        });
        cy.getSystemConfig("bCalendarStrictPrint").then((value) => {
            originalStrictPrint = value;
        });
    });

    after(() => {
        cy.setupAdminSession();
        cy.restoreSystemConfig("bCalendarStrictMonth", originalStrictMonth);
        cy.restoreSystemConfig("bCalendarStrictPrint", originalStrictPrint);
    });

    beforeEach(() => cy.setupAdminSession());

    it("keeps readiness withheld when another calendar loads after the print preload fails", () => {
        let failedOnce = false;
        let successfulRetries = 0;

        openCalendar((request) => {
            if (!failedOnce) {
                failedOnce = true;
                request.alias = "failedPrintPreload";
                request.reply({ statusCode: 500 });
                return;
            }
            // The print range is the same every time, so any later successful response covers the failed one.
            request.continue((response) => {
                if (response.statusCode >= 200 && response.statusCode < 300) {
                    successfulRetries += 1;
                }
            });
        });

        cy.get(".calendarSelectionBox").then(($boxes) => {
            const second = secondStaffCalendar($boxes);
            expect(second, "second staff calendar").to.exist;
            cy.wrap(second).uncheck({ force: true });
            cy.intercept({
                method: "GET",
                pathname: `**/api/calendars/${second.dataset.calendarid}/fullcalendar`,
            }).as("secondCalendarLoaded");
        });

        showFailedMonth();

        cy.get(".calendarSelectionBox")
            .then(secondStaffCalendar)
            .then((second) => cy.wrap(second).check({ force: true }));
        cy.wait("@secondCalendarLoaded").its("response.statusCode").should("eq", 200);
        cy.window().its("CRM.isCalendarLoading").should("eq", false);

        // Either the failed feed stays failed, or a covering retry succeeded; readiness must match that evidence.
        cy.get(PRINT_STATUS).should(($status) => {
            const text = $status.text();
            expect(text, "preload work has settled").not.to.contain("Preparing the calendar for printing");
            const ready = text.includes(READY_MESSAGE);
            expect(ready, "ready requires a successful retry of calendar 1's failed range").to.eq(successfulRetries > 0);
            if (!ready) {
                expect(text).to.contain(FAILED_MESSAGE);
            }
        });
    });

    it("reports ready after moving past the month whose print preload failed", () => {
        openCalendar((request) => {
            request.alias = "failedPrintPreload";
            request.reply({ statusCode: 500 });
        });
        showFailedMonth();

        cy.window().then((win) => win.CRM.fullcalendar.changeView("dayGridMonth", "2031-04-15"));
        cy.window().its("CRM.isCalendarLoading").should("eq", false);
        cy.get(PRINT_STATUS).should("contain.text", READY_MESSAGE).and("not.contain.text", FAILED_MESSAGE);
    });

    it("keeps a newer failure when an older request for the same range succeeds late", () => {
        let requests = 0;
        let releaseOlder;
        const older = new Promise((resolve) => {
            releaseOlder = resolve;
        });

        openCalendar((request) => {
            requests += 1;
            if (requests === 1) {
                request.alias = "slowPrintPreload";
                // Hold the response until the newer request has failed.
                request.continue(() => older);
                return;
            }
            request.alias = "failedPrintPreload";
            request.reply({ statusCode: 500 });
        });
        cy.window().then((win) => win.CRM.fullcalendar.changeView("dayGridMonth", `${MONTH}-15`));
        cy.wrap(null).should(() => expect(requests, "preload in flight").to.eq(1));
        cy.window().then((win) => win.CRM.fullcalendar.refetchEvents());

        cy.wait("@failedPrintPreload");
        cy.get(PRINT_STATUS).should("contain.text", FAILED_MESSAGE).then(() => releaseOlder());
        cy.wait("@slowPrintPreload").its("response.statusCode").should("eq", 200);
        // Give the page time to run the superseded success callback before reading the status.
        cy.wait(500);
        cy.window().its("CRM.isCalendarLoading").should("eq", false);
        cy.get(PRINT_STATUS).should("contain.text", FAILED_MESSAGE).and("not.contain.text", READY_MESSAGE);
    });

    it("keeps a wider failure when the accepted response covers only the strict month", () => {
        let requests = 0;
        let releaseHeld;
        const held = new Promise((resolve) => {
            releaseHeld = resolve;
        });
        const event = (id) => [{ id, title: id, start: `${MONTH}-15` }];

        openCalendar((request) => {
            requests += 1;
            if (requests === 1) {
                request.alias = "failedPrintPreload";
                request.reply({ statusCode: 500 });
                return;
            }
            if (requests === 2) {
                request.alias = "heldWideRetry";
                return held.then(() => request.reply({ statusCode: 200, body: event("discarded-wide") }));
            }
            request.alias = "freshWideRetry";
            request.reply({ statusCode: 200, body: event("accepted-wide") });
        });

        showFailedMonth();
        cy.window().then((win) => win.CRM.fullcalendar.refetchEvents());
        cy.wrap(null).should(() => expect(requests, "wide retry in flight").to.eq(2));

        cy.intercept(
            {
                method: "GET",
                pathname: "**/api/calendars/1/fullcalendar",
                query: { start: `${MONTH}-01*`, end: "2031-04-01*" },
            },
            { statusCode: 200, body: event("accepted-narrow") },
        ).as("narrowRetry");

        // Pause the automatic print preload while the chosen responses arrive. Explicit refetches
        // still go through FullCalendar's real event-source lifecycle and acceptance rules.
        cy.window().then((win) => {
            cy.stub(win.CRM.fullcalendar, "batchRendering").as("pausedPreload");
            win.CRM.fullcalendar.refetchEvents();
        });
        cy.wait("@narrowRetry").its("response.statusCode").should("eq", 200);
        cy.window().its("CRM.isCalendarLoading").should("eq", false);
        cy.get(PRINT_STATUS).should("contain.text", FAILED_MESSAGE).and("not.contain.text", READY_MESSAGE);

        cy.then(() => releaseHeld());
        cy.wait("@heldWideRetry").its("response.statusCode").should("eq", 200);
        // Wait for the superseded response callback, as in the same-range race tests above.
        cy.wait(500);
        cy.window().should((win) => {
            expect(win.CRM.fullcalendar.getEventById("accepted-narrow"), "accepted narrow events").to.exist;
            expect(win.CRM.fullcalendar.getEventById("discarded-wide"), "discarded wider events").not.to.exist;
        });
        cy.get(PRINT_STATUS).should("contain.text", FAILED_MESSAGE).and("not.contain.text", READY_MESSAGE);
        cy.wrap(null).should(() => expect(requests, "no automatic wider retry").to.eq(2));

        cy.get("@pausedPreload").then((stub) => stub.restore());
        cy.window().then((win) => win.CRM.fullcalendar.refetchEvents());
        cy.wait("@freshWideRetry").its("response.statusCode").should("eq", 200);
        cy.window().should((win) => {
            expect(win.CRM.fullcalendar.getEventById("accepted-wide"), "fresh covering events").to.exist;
        });
        cy.get(PRINT_STATUS).should("contain.text", READY_MESSAGE).and("not.contain.text", FAILED_MESSAGE);
    });

    it("ignores an older request that fails after a newer one covered its range", () => {
        let requests = 0;
        let newerLoaded = false;
        let failOlder;
        const older = new Promise((resolve) => {
            failOlder = resolve;
        });

        openCalendar((request) => {
            requests += 1;
            if (requests === 1) {
                request.alias = "olderPrintPreload";
                return older.then(() => request.reply({ statusCode: 500 }));
            }
            request.continue(() => {
                newerLoaded = true;
            });
        });
        cy.window().then((win) => win.CRM.fullcalendar.changeView("dayGridMonth", `${MONTH}-15`));
        cy.wrap(null).should(() => expect(requests, "preload in flight").to.eq(1));
        cy.window().then((win) => win.CRM.fullcalendar.refetchEvents());
        cy.wrap(null).should(() => expect(newerLoaded, "newer preload loaded").to.eq(true));
        cy.get(PRINT_STATUS).should("contain.text", READY_MESSAGE).then(() => failOlder());

        cy.wait("@olderPrintPreload").its("response.statusCode").should("eq", 500);
        // Give the page time to run the superseded failure callback before reading the status.
        cy.wait(500);
        cy.get(PRINT_STATUS).should("contain.text", READY_MESSAGE).and("not.contain.text", FAILED_MESSAGE);
    });

    it("ignores a request that fails after its calendar was unselected and selected again", () => {
        let requests = 0;
        let failOlder;
        const older = new Promise((resolve) => {
            failOlder = resolve;
        });
        const firstCalendar = '.calendarSelectionBox[data-calendartype="user"][data-calendarid="1"]';

        openCalendar((request) => {
            requests += 1;
            if (requests === 1) {
                request.alias = "removedPrintPreload";
                return older.then(() => request.reply({ statusCode: 500 }));
            }
            request.continue();
        });
        cy.window().then((win) => win.CRM.fullcalendar.changeView("dayGridMonth", `${MONTH}-15`));
        cy.wrap(null).should(() => expect(requests, "preload in flight").to.eq(1));
        cy.get(firstCalendar).uncheck();
        cy.get(firstCalendar).check();
        cy.get(PRINT_STATUS).should("contain.text", READY_MESSAGE).then(() => failOlder());

        cy.wait("@removedPrintPreload").its("response.statusCode").should("eq", 500);
        cy.wait(500);
        cy.get(PRINT_STATUS).should("contain.text", READY_MESSAGE).and("not.contain.text", FAILED_MESSAGE);
    });

    [
        { name: "a church time zone ahead of UTC", options: { timeZone: "Asia/Tokyo" } },
        {
            name: "a locale whose week starts on Monday",
            options: { timeZone: "UTC", locales: [{ code: "fr", week: { dow: 1, doy: 4 } }], locale: "fr" },
            aprilGridStart: "2031-03-31",
        },
    ].forEach(({ name, options, aprilGridStart }) => {
        it(`clears a network failure once the next month loads with ${name}`, () => {
            let requests = 0;
            openCalendar((request) => {
                requests += 1;
                request.destroy();
            });
            cy.window().then((win) => {
                Object.entries(options).forEach(([option, value]) => win.CRM.fullcalendar.setOption(option, value));
                win.CRM.fullcalendar.changeView("dayGridMonth", `${MONTH}-15`);
            });
            cy.wrap(null).should(() => expect(requests, "print preload requested").to.be.greaterThan(0));
            cy.get(PRINT_STATUS).should("contain.text", FAILED_MESSAGE);

            if (aprilGridStart) {
                cy.intercept({
                    pathname: "**/api/calendars/1/fullcalendar",
                    query: { start: `${aprilGridStart}*` },
                }).as("mondayGrid");
            }
            cy.window().then((win) => win.CRM.fullcalendar.changeView("dayGridMonth", "2031-04-15"));
            if (aprilGridStart) {
                cy.wait("@mondayGrid");
            }
            cy.get(PRINT_STATUS).should("contain.text", READY_MESSAGE).and("not.contain.text", FAILED_MESSAGE);
        });
    });

    it("refuses to print when a selected calendar feed failed", () => {
        openCalendar((request) => {
            request.alias = "failedPrintPreload";
            request.reply({ statusCode: 500 });
        });
        showFailedMonth();
        cy.get('#calendarSidebar [data-bs-dismiss="offcanvas"]').click();
        cy.get("#calendarSidebar").should("not.have.class", "show");
        cy.window().then((win) => cy.stub(win, "print").as("printCalendar"));
        cy.get("#calendar").contains("button", "Print").click();
        cy.get("body").should("not.have.class", "crm-calendar-printing");
        cy.get("@printCalendar").should("not.have.been.called");
    });

    it("reports ready again once the failed calendar is unselected", () => {
        openCalendar((request) => {
            request.alias = "failedPrintPreload";
            request.reply({ statusCode: 500 });
        });
        showFailedMonth();

        cy.get('.calendarSelectionBox[data-calendartype="user"][data-calendarid="1"]').uncheck({ force: true });
        cy.get(PRINT_STATUS).should("contain.text", READY_MESSAGE).and("not.contain.text", FAILED_MESSAGE);
    });
});