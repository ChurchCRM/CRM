/// <reference types="cypress" />

/**
 * Browser coverage for the active app locale (PR #14926, issue #14962).
 *
 * The calendar move confirmation, the attendance history tab and the
 * calendar print view format dates with window.CRM.locale (the configured
 * app locale), never with the browser's own locale. This spec runs with
 * the browser on its default en-US while the app locale is de_DE, then
 * exercises the en-US fallback of app-locale.ts by clearing
 * window.CRM.locale before a render is triggered.
 *
 * The app locale is the signed-in user's ui.locale preference: the seed
 * admin carries en_US, which beats the sLanguage system config, so the
 * preference itself is set through the user-setting API (the same call
 * cy.setupLocaleAdminSession makes for the locale-admin user). API calls
 * run before cy.adminRequestLogin(), per person.attendance.spec.js: an
 * API-key call made while a browser session cookie is present can clobber
 * that session, and a request login afterwards is the reliable fix.
 */
describe("Active app locale in the browser", () => {
    const ADMIN_USER_ID = 1;
    const PERSON_ID = 2;
    const EVENT_TITLE = "Locale coverage service";
    const EVENT_START = "2030-06-11T22:00:00";
    const EVENT_END = "2030-06-11T23:00:00";

    let eventId;
    let originalLocale;

    const setAppLocale = (value) =>
        cy
            .makePrivateAdminAPICall("POST", `/api/user/${ADMIN_USER_ID}/setting/ui.locale`, { value }, 200)
            .then((response) => {
                expect(response.body.value, "ui.locale now set").to.eq(value);
            });

    const openMoveConfirmation = (prepare) => {
        cy.visit("event/calendars");
        cy.get("#calendar [data-date]", { timeout: 20000 }).should("exist");
        cy.window().then((win) => {
            const calendar = win.CRM.fullcalendar;
            // The 24-hour format of calendar-move-confirmation.spec.js, so the
            // only difference between the locales is the date pattern itself.
            win.CRM.systemConfigs.sDateTimeFormat = "DD/MM/YYYY HH:mm";
            if (prepare) {
                prepare(win);
            }
            const addEvent = (start, end) =>
                calendar.addEvent({ title: EVENT_TITLE, start, end, startEditable: true, durationEditable: true });
            win.moveEventModal.handleEventDrop({
                oldEvent: addEvent(EVENT_START, EVENT_END),
                event: addEvent("2030-06-12T22:00:00", "2030-06-12T23:00:00"),
                revert: () => {},
            });
        });
    };

    const openAttendanceTab = () => {
        cy.visit(`/people/view/${PERSON_ID}`);
        cy.intercept("GET", `**/api/attendance/person/${PERSON_ID}`).as("attendanceApi");
        cy.get("#nav-item-attendance").click();
        cy.wait("@attendanceApi").its("response.statusCode").should("eq", 200);
    };

    before(() => {
        cy.useChurchTimeZone();
        cy.makePrivateAdminAPICall("GET", `/api/user/${ADMIN_USER_ID}/setting/ui.locale`, null, 200).then(
            (response) => {
                originalLocale = response.body.value;
            },
        );
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/events",
            { Title: EVENT_TITLE, Type: 1, Start: EVENT_START, End: EVENT_END },
            200,
        ).then((response) => {
            eventId = response.body.eventId;
            cy.makePrivateAdminAPICall("POST", `/api/events/${eventId}/checkin`, { personId: PERSON_ID }, [200, 409]);
        });
    });

    after(() => {
        cy.useHostTimeZone();
        // Deleting the event cascades its attendance rows (cleanupEvents).
        cy.cleanupEvents([eventId]);
        if (originalLocale !== undefined) {
            setAppLocale(originalLocale);
        }
    });

    context("app locale de_DE with an en-US browser", () => {
        beforeEach(() => {
            setAppLocale("de_DE");
            cy.adminRequestLogin();
        });

        it("shows the German date in the event move confirmation", () => {
            openMoveConfirmation();
            cy.window().then((win) => {
                expect(win.navigator.language, "browser locale").to.match(/^en/);
                expect(win.CRM.locale, "app locale").to.eq("de_DE");
            });
            cy.get(".bootbox").contains(/11\.6\.2030, 22:00/).should("be.visible");
            cy.get(".bootbox").contains(/12\.6\.2030, 22:00/).should("be.visible");
        });

        it("shows the German date in the attendance history", () => {
            openAttendanceTab();
            cy.contains("#attendance-tab .attendance-tbody tr", EVENT_TITLE)
                .should("contain.text", "11. Juni 2030")
                .and("not.contain.text", "Jun 11, 2030");
        });

        it("hands the German locale to the calendar print shell", () => {
            cy.visit("event/calendars/print?month=2031-05&calendars=user-1&view=grid");
            cy.get('#calendarPrintSheet[data-loaded="true"]', { timeout: 20000 }).should("exist");
            cy.window().then((win) => {
                expect(win.CRM.locale, "print shell app locale").to.eq("de_DE");
                expect(win.CRM.lang, "print shell language").to.eq("de");
            });
            cy.get("#calendarPrintTitle").should("contain.text", "Mai 2031");
        });
    });

    context("no locale in the client config", () => {
        beforeEach(() => {
            setAppLocale(originalLocale);
            cy.adminRequestLogin();
        });

        it("falls back to en-US in the event move confirmation", () => {
            // Clear the locale key before the render, as on a page shell that
            // never handed a locale to window.CRM.
            openMoveConfirmation((win) => {
                win.CRM.locale = undefined;
            });
            cy.get(".bootbox").contains(/6\/11\/2030, 22:00/).should("be.visible");
            cy.get(".bootbox").contains(/6\/12\/2030, 22:00/).should("be.visible");
        });

        it("falls back to en-US in the attendance history", () => {
            cy.visit(`/people/view/${PERSON_ID}`);
            cy.window().then((win) => {
                win.CRM.locale = undefined;
            });
            cy.intercept("GET", `**/api/attendance/person/${PERSON_ID}`).as("attendanceApi");
            cy.get("#nav-item-attendance").click();
            cy.wait("@attendanceApi").its("response.statusCode").should("eq", 200);
            cy.contains("#attendance-tab .attendance-tbody tr", EVENT_TITLE).should("contain.text", "Jun 11, 2030");
        });
    });
});
