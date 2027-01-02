/// <reference types="cypress" />
import { ALL_EVENTS } from "../../../support/event-list";

import { removeCalendarFeed } from "../../../support/member-sign-in-fixtures";

/**
 * Member Portal — the calendar page (MP5, #9866).
 *
 * Design: .agents/skills/churchcrm/member-portal-design.md §5.3.
 *   - nothing shared → no Calendar nav entry, page, API or home card
 *   - a church calendar switched on → its events are on the member's calendar,
 *     and a click opens the detail panel
 *   - Birthdays switched on → a first name and a last initial, no age and no
 *     surname
 *   - one calendar shared → the nav entry, page, API and home card are back
 *
 * Seed persona: Lena Black (person 100), signed in with her email.
 *
 * Seed facts: calendar 1 is "Public Calendar"; person 5 is Albert Campbell,
 * born on 9 September, which is what the Birthdays assertion reads. The
 * calendar is driven to a fixed day with FullCalendar's own gotoDate() so the
 * spec does not depend on the day it runs.
 *
 * NOTE: every x-api-key request replaces the browser session cookie with an
 * API-token session, so a member step that follows one has to log in again.
 */

const CHURCH_CALENDAR_ID = 1;
const CHURCH_CALENDAR_NAME = "Public Calendar";
const BIRTHDAYS_CALENDAR_ID = 0;

/** Albert Campbell, seeded with a 9 September birthday. */
const BIRTHDAY_PERSON_INITIALS = "Albert C.";
const BIRTHDAY_PERSON_FULL_NAME = "Albert Campbell";
const BIRTHDAY_MONTH_DAY = "09-09";

const adminKey = () => Cypress.testEnv("admin.api.key");

const setVisibleCalendars = (visible) =>
    cy.request({
        method: "POST",
        url: "/admin/api/member-portal/calendars",
        headers: { "content-type": "application/json", "x-api-key": adminKey() },
        body: { visible },
        failOnStatusCode: false,
    });

const statusOf = (url) => cy.request({ url, failOnStatusCode: false, followRedirect: false }).its("status");

const loginAsMember = () => {
    cy.signInAsMember(100);
    cy.visit("/portal/");
};

/** Drive FullCalendar to a fixed day, so the spec does not depend on today. */
const gotoDay = (isoDay) => {
    cy.window({ timeout: 15000 }).should((win) => {
        expect(win.CRM.fullcalendar, "the portal calendar is rendered").to.exist;
    });
    cy.window().then((win) => win.CRM.fullcalendar.gotoDate(isoDay));
};

const thisYear = () => new Date().getFullYear();

/** POST /api/events answers without the new id, so the events are found again by title. */
const createdEventTitles = [];

before(() => {
    cy.rememberTestEnv(["admin.api.key"]);
    cy.useChurchTimeZone();
});

after(() => {
    cy.useHostTimeZone();
});

describe("Member Portal calendar", () => {
    after(() => {
        setVisibleCalendars([]);
        cy.makePrivateAdminAPICall("GET", ALL_EVENTS, null, 200).then((resp) => {
            cy.cleanupEvents(
                (resp.body.Events || []).filter((e) => createdEventTitles.includes(e.Title)).map((e) => e.Id),
            );
        });
    });

    it("Has no Calendar nav entry, page, API or home card while no calendar is shared", () => {
        setVisibleCalendars([]);
        loginAsMember();

        cy.get(".portal-home").should("be.visible");
        cy.get(".portal-nav-list").should("not.contain", "Calendar");
        cy.get(".portal-card-calendar").should("not.exist");
        statusOf("/portal/calendar").should("eq", 404);
        statusOf(`/api/portal/calendar/events?from=${thisYear()}-05-01&to=${thisYear()}-05-31`).should("eq", 404);
        statusOf("/api/portal/calendar/subscription").should("eq", 404);
    });

    it("Brings them back once one calendar is shared", () => {
        setVisibleCalendars([{ type: "calendar", id: CHURCH_CALENDAR_ID }]);
        loginAsMember();

        cy.get(".portal-nav-list").should("contain", "Calendar");
        cy.get(".portal-card-calendar").should("be.visible");
        statusOf("/portal/calendar").should("eq", 200);
        statusOf(`/api/portal/calendar/events?from=${thisYear()}-05-01&to=${thisYear()}-05-31`).should("eq", 200);
        statusOf("/api/portal/calendar/subscription").should("eq", 200);
    });

    it("Shows the events of a church calendar that is switched on, and opens their details", () => {
        const title = `Portal Calendar Event ${Cypress._.random(0, 1e6)}`;
        const day = `${thisYear()}-05-14`;

        setVisibleCalendars([{ type: "calendar", id: CHURCH_CALENDAR_ID }]);
        createdEventTitles.push(title);
        cy.request({
            method: "POST",
            url: "/api/events",
            headers: { "content-type": "application/json", "x-api-key": adminKey() },
            body: {
                Title: title,
                Type: 1,
                PinnedCalendars: [CHURCH_CALENDAR_ID],
                // Wall-clock in the church's own zone, which is how event
                // datetimes are stored (timezone-handling.md).
                Start: `${day}T19:00:00`,
                End: `${day}T20:30:00`,
                Desc: "<p>An evening gathering</p>",
            },
        });

        loginAsMember();
        cy.visit("/portal/calendar");
        gotoDay(day);

        cy.contains(title, { timeout: 15000 }).should("be.visible").click();

        cy.get("#portal-calendar-detail").should("be.visible");
        cy.get("#portal-calendar-detail-title").should("have.text", title);
        cy.get("#portal-calendar-detail-calendar").should("have.text", CHURCH_CALENDAR_NAME);
        cy.get("#portal-calendar-detail-when").should("not.have.text", "");
        cy.get("#portal-calendar-detail-description").should("contain", "An evening gathering");

        // Read-only: clicking an event must not navigate anywhere.
        cy.url().should("include", "/portal/calendar");
    });

    it("The legend names every calendar that is switched on", () => {
        setVisibleCalendars([{ type: "calendar", id: CHURCH_CALENDAR_ID }]);
        loginAsMember();

        cy.visit("/portal/calendar");
        cy.get(".portal-calendar-legend").should("contain", CHURCH_CALENDAR_NAME);
    });

    it("Shows a one-day event by date on the home page and calendar", () => {
        const Title = "Portal all-day camp";
        const tomorrow = new Date();
        tomorrow.setDate(tomorrow.getDate() + 1);
        const day = tomorrow.toLocaleDateString("sv-SE");
        createdEventTitles.push(Title);
        setVisibleCalendars([{ type: "calendar", id: CHURCH_CALENDAR_ID }]);
        cy.makePrivateAdminAPICall("POST", "/api/events", {
            Title, Type: 1, Start: day, End: day, PinnedCalendars: [CHURCH_CALENDAR_ID],
        });

        loginAsMember();
        cy.contains(".portal-upcoming-item", Title).find("time")
            .should("have.attr", "datetime", day);
        cy.contains(".portal-upcoming-item", Title).find("time[data-format='day']")
            .should("not.contain.text", "12:00");

        cy.visit("/portal/calendar");
        gotoDay(day);
        cy.get("#portal-calendar").contains(Title, { timeout: 15000 }).click();
        cy.get("#portal-calendar-detail-when").should("be.visible").and("not.contain.text", "12:00");
    });

    it("Shows a birthday as a first name and a last initial, with no age", () => {
        setVisibleCalendars([{ type: "system", id: BIRTHDAYS_CALENDAR_ID }]);
        loginAsMember();

        cy.visit("/portal/calendar");
        gotoDay(`${thisYear()}-${BIRTHDAY_MONTH_DAY}`);

        cy.contains(BIRTHDAY_PERSON_INITIALS, { timeout: 15000 }).should("be.visible");
        cy.get("#portal-calendar").should("not.contain", BIRTHDAY_PERSON_FULL_NAME);
        // The admin calendar appends "(34)"; the portal never says an age.
        cy.get("#portal-calendar").invoke("text").should("not.match", /\(\d+\)/);
    });

    describe("Subscribing to the calendar", () => {
        before(() => {
            removeCalendarFeed(100);
        });

        it("Offers a Subscribe button above the calendar, one checkbox per shared calendar, and a feed address after saving", () => {
            setVisibleCalendars([
                { type: "calendar", id: CHURCH_CALENDAR_ID },
                { type: "system", id: BIRTHDAYS_CALENDAR_ID },
            ]);
            loginAsMember();

            cy.visit("/portal/calendar");

            cy.get("#portal-calendar-subscribe").should("be.visible").click();
            cy.get("#portal-calendar-subscribe-dialog").should("be.visible");
            cy.contains("Subscribe to the calendar").should("be.visible");

            // One checkbox per calendar the administrator shares, all ticked
            // when nothing has been saved yet.
            cy.get("#portal-calendar-subscribe-choices input[type=checkbox]")
                .should("have.length", 2)
                .and("be.checked");

            cy.get("#portal-calendar-subscribe-save").click();

            cy.get("#portal-calendar-subscribe-url", { timeout: 10000 })
                .should("be.visible")
                .invoke("val")
                .should((value) => {
                    expect(value).to.include(Cypress.config("baseUrl").replace(/\/$/, ""));
                    expect(value).to.include("/api/public/portal-calendar/");
                    expect(value).to.match(/\/calendar\.ics$/);
                });

            cy.get("#portal-calendar-subscribe-copy").should("be.visible");
            cy.contains("Copy this address now. It cannot be shown again.").should("be.visible");
            cy.get("#portal-calendar-subscribe-hidden-hint").should("not.be.visible");

            // Over plain http there is no one-tap link: macOS and iOS Calendar
            // rewrite webcal:// to https:// and never fall back, so the link
            // would fail silently. The dialog tells the member to paste the
            // address instead. The test stack is http, so this is the branch
            // under test; the https branch is asserted by the API spec, which
            // checks the webcalUrl the server still returns.
            cy.location("protocol").should("eq", "http:");
            cy.get("#portal-calendar-subscribe-open").should("not.be.visible");
            cy.get("#portal-calendar-subscribe-open-row").should("not.be.visible");
            cy.contains("Copy this address and add it to your calendar app as a new calendar subscription.").should(
                "be.visible",
            );

            cy.get("#portal-calendar-subscribe-reset").should("be.visible");

            cy.get("#portal-calendar-subscribe-url").invoke("val").then((issued) => {
                cy.intercept("PUT", "**/api/portal/calendar/subscription").as("saveAgain");
                cy.get("#portal-calendar-subscribe-save").click();
                cy.wait("@saveAgain").its("response.body.url").should("be.null");
                cy.get("#portal-calendar-subscribe-url").should("be.visible").and("have.value", issued);
            });
        });

        it("Remembers the calendars that were ticked", () => {
            setVisibleCalendars([
                { type: "calendar", id: CHURCH_CALENDAR_ID },
                { type: "system", id: BIRTHDAYS_CALENDAR_ID },
            ]);
            loginAsMember();

            cy.visit("/portal/calendar");
            cy.get("#portal-calendar-subscribe").click();
            cy.get(`#portal-calendar-subscribe-choices input[value="system:${BIRTHDAYS_CALENDAR_ID}"]`).uncheck();
            cy.get("#portal-calendar-subscribe-save").click();
            cy.contains("#portal-calendar-subscribe-notice", "Your calendar subscription was saved.", { timeout: 10000 }).should("be.visible");

            cy.reload();
            cy.get("#portal-calendar-subscribe").click();
            cy.get(`#portal-calendar-subscribe-choices input[value="calendar:${CHURCH_CALENDAR_ID}"]`).should("be.checked");
            cy.get(`#portal-calendar-subscribe-choices input[value="system:${BIRTHDAYS_CALENDAR_ID}"]`).should("not.be.checked");
        });

        it("Offers My serving unticked, and saves a feed of serving dates alone", () => {
            setVisibleCalendars([{ type: "calendar", id: CHURCH_CALENDAR_ID }]);
            loginAsMember();

            cy.visit("/portal/calendar");
            cy.get("#portal-calendar-subscribe").click();
            cy.get("#portal-calendar-subscribe-serving").should("be.visible");
            cy.get("#portal-calendar-subscribe-serving-input").should("not.be.checked").check();
            cy.get(`#portal-calendar-subscribe-choices input[value="calendar:${CHURCH_CALENDAR_ID}"]`).uncheck();
            cy.intercept("PUT", "**/api/portal/calendar/subscription").as("saveServing");
            cy.get("#portal-calendar-subscribe-save").click();
            cy.wait("@saveServing").its("request.body").should("deep.equal", { calendars: [], serving: true });
            cy.contains("#portal-calendar-subscribe-notice", "Your calendar subscription was saved.", { timeout: 10000 }).should("be.visible");

            cy.reload();
            cy.get("#portal-calendar-subscribe").click();
            cy.get("#portal-calendar-subscribe-serving-input").should("be.checked").uncheck();
            cy.get(`#portal-calendar-subscribe-choices input[value="calendar:${CHURCH_CALENDAR_ID}"]`).check();
            cy.get("#portal-calendar-subscribe-save").click();
            cy.contains("#portal-calendar-subscribe-notice", "Your calendar subscription was saved.", { timeout: 10000 }).should("be.visible");
        });

        it("Does not show a saved address again, and gives a new one on Reset link", () => {
            setVisibleCalendars([{ type: "calendar", id: CHURCH_CALENDAR_ID }]);
            loginAsMember();

            cy.visit("/portal/calendar");
            cy.get("#portal-calendar-subscribe").click();
            cy.get("#portal-calendar-subscribe-save").click();
            cy.contains("#portal-calendar-subscribe-notice", "Your calendar subscription was saved.", { timeout: 10000 }).should("be.visible");

            cy.get("#portal-calendar-subscribe-url").should("not.be.visible").and("have.value", "");
            cy.contains(
                "#portal-calendar-subscribe-hidden-hint",
                "Your calendar address cannot be shown again. To get a new one, reset the link. The old address stops working right away.",
            ).should("be.visible");

            cy.get("#portal-calendar-subscribe-reset").should("be.visible").click();
            cy.get("#portal-calendar-reset-confirm").should("be.visible").click();
            cy.contains("#portal-calendar-subscribe-notice", "You have a new calendar address. The old one no longer works.").should("be.visible");
            cy.get("#portal-calendar-subscribe-url")
                .should("be.visible")
                .invoke("val")
                .should("match", /\/api\/public\/portal-calendar\/[0-9a-f]{64}\/calendar\.ics$/);
            cy.get("#portal-calendar-subscribe-hidden-hint").should("not.be.visible");
        });
    });

    it("The home page card lists the next events instead of a placeholder", () => {
        setVisibleCalendars([{ type: "calendar", id: CHURCH_CALENDAR_ID }]);
        loginAsMember();

        cy.visit("/portal/");
        cy.get(".portal-card-calendar").should("be.visible");
        cy.get(".portal-card-calendar").should("not.contain", "Coming soon");
        cy.get(".portal-card-calendar").should("contain", "See the whole calendar");
    });

    /**
     * The last row of the MP5 scope-split table, delivered on the volunteer branch
     * (#9869): "a member who leads a team sees their ministry's calendar highlighted".
     *
     * It needed team leadership, which only reaches a member session once MP6 has
     * landed — which is why it could not ship with #9866.
     */
    describe("a team leader's own ministry (#9869)", () => {
        const MINISTRY_NAME = `PortalLegend ${Cypress._.random(0, 1e6)}`;
        let ministryId = 0;
        let ministryCalendarId = 0;

        before(() => {
            cy.request({
                method: "POST",
                url: "/api/ministries/ministries",
                headers: {
                    "content-type": "application/json",
                    "x-api-key": adminKey(),
                },
                body: { name: MINISTRY_NAME, description: "#9869 legend fixture" },
            }).then((resp) => {
                ministryId = resp.body.ministry.id;
                ministryCalendarId = resp.body.calendarId;

                // The ministry came with one team; make person 100 its leader.
                cy.request({
                    method: "GET",
                    url: `/api/ministries/ministries/${ministryId}/teams`,
                    headers: { "x-api-key": adminKey() },
                }).then((tResp) => {
                    cy.request({
                        method: "POST",
                        url: "/api/ministries/scopes",
                        headers: {
                            "content-type": "application/json",
                            "x-api-key": adminKey(),
                        },
                        body: {
                            personId: 100,
                            scopeType: "team",
                            scopeId: tResp.body.teams[0].id,
                        },
                        failOnStatusCode: false,
                    });
                });
            });
        });

        after(() => {
            cy.then(() => {
                // An active ministry cannot be deleted (409): deactivate first (2026-09-17 lifecycle rule).
                cy.request({
                    method: "POST",
                    url: `/api/ministries/ministries/${ministryId}`,
                    headers: { "x-api-key": adminKey() },
                    body: { active: false },
                    failOnStatusCode: false,
                });
                cy.request({
                    method: "DELETE",
                    url: `/api/ministries/ministries/${ministryId}`,
                    headers: { "x-api-key": adminKey() },
                    failOnStatusCode: false,
                });
                setVisibleCalendars([]);
            });
        });

        it("marks the calendar of a ministry whose team the member leads", () => {
            cy.then(() => {
                setVisibleCalendars([
                    { type: "calendar", id: CHURCH_CALENDAR_ID },
                    { type: "calendar", id: ministryCalendarId },
                ]);
            });
            loginAsMember();

            cy.visit("/portal/calendar");

            cy.get(".portal-calendar-legend").should("contain", MINISTRY_NAME);
            cy.get(".portal-calendar-legend-mine")
                .should("have.length", 1)
                .and("contain", MINISTRY_NAME)
                .and("contain", "You lead this");

            // The church calendar is nobody's ministry and carries no tag.
            cy.get(".portal-calendar-legend-item")
                .contains(CHURCH_CALENDAR_NAME)
                .closest(".portal-calendar-legend-item")
                .should("not.have.class", "portal-calendar-legend-mine");
        });
    });
});
