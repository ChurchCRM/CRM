/// <reference types="cypress" />
import { ALL_EVENTS } from "../../../../support/event-list";

// private.portal.calendar.spec.js
{
describe("private.portal.calendar", () => {
/**
 * GET /api/portal/calendar/events (MP5, #9866).
 *
 * Design: .agents/skills/churchcrm/member-portal-design.md §5.3.
 *   - session only: an API key is refused, because the portal derives the
 *     acting person from the session (P11)
 *   - the answer is the union of the calendars the administrator switched on;
 *     there is no calendar id in the URL to point somewhere else, and while
 *     none is switched on the API is not there (404)
 *   - `from` and `to` are plain days; a reversed range is a 400 and the window
 *     is clamped to 62 days
 *   - the shaping — and so the timezone — is the one the admin calendar API
 *     uses, so a given event reads identically on both
 *
 * Seed facts: calendar 2 is "Private Calendar" and holds event 2, "Christmas
 * Service", starting 2016-12-24 22:30 wall-clock in the church's timezone.
 */
const PRIVATE_CALENDAR_ID = 2;
const PUBLIC_CALENDAR_ID = 1;
const SEEDED_EVENT_TITLE = "Christmas Service";
const WINDOW_AROUND_SEEDED_EVENT = { from: "2016-12-01", to: "2016-12-31" };

const MEMBER_PERSON_ID = 100;

const EVENTS_URL = "/api/portal/calendar/events";

const adminKey = () => Cypress.testEnv("admin.api.key");

const setVisibleCalendars = (visible) =>
    cy.request({
        method: "POST",
        url: "/admin/api/member-portal/calendars",
        headers: { "content-type": "application/json", "x-api-key": adminKey() },
        body: { visible },
        failOnStatusCode: false,
    });

/** Sign in the way a member does: Lena Black (person 100), with the emailed code. */
const loginAsMember = () => {
    cy.signInAsMember(MEMBER_PERSON_ID);
};

const getEvents = (query = {}) =>
    cy.request({
        method: "GET",
        url: EVENTS_URL,
        qs: query,
        failOnStatusCode: false,
    });

before(() => {
    cy.rememberTestEnv(["admin.api.key"]);
    cy.useChurchTimeZone();
});

after(() => {
    cy.useHostTimeZone();
});

describe("Member Portal calendar API", () => {
    after(() => {
        setVisibleCalendars([]);
    });

    it("Refuses an API key: the portal is a signed-in surface, not a key-shaped one", () => {
        cy.request({
            method: "GET",
            url: EVENTS_URL,
            headers: { "x-api-key": adminKey() },
            failOnStatusCode: false,
        }).then((response) => {
            expect(response.status).to.eq(403);
        });
    });

    it("Is not there while no calendar is shared", () => {
        setVisibleCalendars([]);
        loginAsMember();

        getEvents(WINDOW_AROUND_SEEDED_EVENT).its("status").should("eq", 404);
    });

    it("Returns only the events of the calendars that are switched on", () => {
        setVisibleCalendars([{ type: "calendar", id: PRIVATE_CALENDAR_ID }]);
        loginAsMember();

        getEvents(WINDOW_AROUND_SEEDED_EVENT).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.body.events.length).to.be.greaterThan(0);
            for (const event of response.body.events) {
                expect(event.extendedProps.calendarType).to.eq("calendar");
                expect(event.extendedProps.calendarId).to.eq(PRIVATE_CALENDAR_ID);
            }
        });
    });

    it("Does not return events of a calendar that is not switched on", () => {
        setVisibleCalendars([{ type: "calendar", id: PUBLIC_CALENDAR_ID }]);
        loginAsMember();

        getEvents(WINDOW_AROUND_SEEDED_EVENT).then((response) => {
            expect(response.status).to.eq(200);
            const titles = response.body.events.map((event) => event.title);
            expect(titles).to.not.include(SEEDED_EVENT_TITLE);
        });
    });

    it("Shapes an event exactly as the admin calendar API does, timezone included", () => {
        setVisibleCalendars([{ type: "calendar", id: PRIVATE_CALENDAR_ID }]);

        cy.request({
            method: "GET",
            url: `/api/calendars/${PRIVATE_CALENDAR_ID}/fullcalendar`,
            qs: { start: WINDOW_AROUND_SEEDED_EVENT.from, end: WINDOW_AROUND_SEEDED_EVENT.to },
            headers: { "x-api-key": adminKey() },
        }).then((adminResponse) => {
            const fromAdmin = adminResponse.body.find((event) => event.title === SEEDED_EVENT_TITLE);
            expect(fromAdmin, "the seeded event on the admin API").to.exist;

            loginAsMember();
            getEvents(WINDOW_AROUND_SEEDED_EVENT).then((response) => {
                const fromPortal = response.body.events.find(
                    (event) => event.title === SEEDED_EVENT_TITLE
                );
                expect(fromPortal, "the seeded event on the portal API").to.exist;

                // Same instant, same offset, same all-day flag.
                expect(fromPortal.start).to.eq(fromAdmin.start);
                expect(fromPortal.end).to.eq(fromAdmin.end);
                expect(fromPortal.allDay).to.eq(fromAdmin.allDay);
                expect(fromPortal.start).to.match(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/);

                // The portal never hands a member a link into the admin area.
                expect(fromPortal.url).to.be.undefined;
                expect(fromPortal.editable).to.be.undefined;
            });
        });
    });

    it("Clamps a window longer than 62 days and says which window it answered", () => {
        setVisibleCalendars([{ type: "calendar", id: PRIVATE_CALENDAR_ID }]);
        loginAsMember();

        getEvents({ from: "2026-01-01", to: "2026-12-31" }).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.body.from).to.eq("2026-01-01");
            expect(response.body.to).to.eq("2026-03-04");
        });
    });

    it("Refuses a reversed range", () => {
        setVisibleCalendars([{ type: "calendar", id: PRIVATE_CALENDAR_ID }]);
        loginAsMember();

        getEvents({ from: "2026-09-30", to: "2026-09-01" }).then((response) => {
            expect(response.status).to.eq(400);
        });
    });

    it("Refuses a range bound that is not a date", () => {
        setVisibleCalendars([{ type: "calendar", id: PRIVATE_CALENDAR_ID }]);
        loginAsMember();

        getEvents({ from: "nonsense" }).then((response) => {
            expect(response.status).to.eq(400);
        });
        getEvents({ from: "2026-02-30" }).then((response) => {
            expect(response.status, "30 February is not a day").to.eq(400);
        });
    });

    it("Renders a birthday as a first name and a last initial, with no age", () => {
        // Albert Campbell is seeded with a 9 September birthday.
        setVisibleCalendars([{ type: "system", id: 0 }]);
        loginAsMember();

        const year = new Date().getFullYear();
        getEvents({ from: `${year}-09-09`, to: `${year}-09-09` }).then((response) => {
            expect(response.status).to.eq(200);
            const titles = response.body.events.map((event) => event.title);
            expect(titles).to.include("Albert C.");
            expect(titles).to.not.include("Albert Campbell");
            for (const title of titles) {
                expect(title, "no age is ever shown").to.not.match(/\(\d+\)/);
            }
        });
    });
});
});
}

// private.portal.calendar-subscription.spec.js
{
describe("private.portal.calendar-subscription", () => {
/**
 * Member Portal — calendar subscription (design §5.3, "Subscribing").
 *
 * Two surfaces are under test, and the split between them is the whole point:
 *
 *   - `/api/portal/calendar/subscription` (GET / PUT / POST …/reset) is
 *     session-only, like every other portal endpoint: an API key is refused,
 *     the acting member is the session and never an id in the body.
 *   - `/api/public/portal-calendar/{token}/calendar.ics` has no session at
 *     all. The token in the URL is the whole credential, which is why the feed
 *     is confined to the calendars the administrator currently shares with
 *     members and to nothing else about the member who owns it.
 *
 * Seed persona: Lena Black (person 100, family 20), signed in with her email. Her
 * feed lives on her sign-in row (person_signin_psi, member sign-in design §13).
 *
 * Seed facts: calendar 1 is "Public Calendar", calendar 2 is "Private
 * Calendar", the church is "Main St. Cathedral", and system calendar 0 is
 * Birthdays. The feed's window is today − 3 months … today + 18 months, so the
 * events these tests look for are created inside it rather than taken from the
 * 2016 fixtures.
 */
const MEMBER_PERSON_ID = 100;

const CHURCH_CALENDAR_ID = 1;
const CHURCH_CALENDAR_NAME = "Public Calendar";
const PRIVATE_CALENDAR_ID = 2;
const PRIVATE_CALENDAR_NAME = "Private Calendar";
const BIRTHDAYS_CALENDAR_ID = 0;

/**
 * Read, never assumed: `private.admin.system.config.spec.js` sets sChurchName to
 * "Example Church Name" to prove trimming and never restores it, so a hardcoded
 * seed value passes alone and fails in a full-suite run.
 */
let churchName = "Main St. Cathedral";

const SUBSCRIPTION_URL = "/api/portal/calendar/subscription";

const adminKey = () => Cypress.testEnv("admin.api.key");

const setVisibleCalendars = (visible) =>
    cy.request({
        method: "POST",
        url: "/admin/api/member-portal/calendars",
        headers: { "content-type": "application/json", "x-api-key": adminKey() },
        body: { visible },
        failOnStatusCode: false,
    });

/** Sign in the way a member does, so cy.request() inherits a real session. */
const loginAsMember = () => {
    cy.signInAsMember(MEMBER_PERSON_ID);
};

/** The session CSRF token, read out of a rendered portal form as a browser would. */
const withCsrfToken = (callback) => {
    cy.request("/portal/profile/edit").then((response) => {
        const match = response.body.match(/name="csrf_token"\s+value="([a-f0-9]+)"/i);
        expect(match, "csrf_token hidden field present in the portal form").to.not.be.null;
        callback(match[1]);
    });
};

const getSubscription = () =>
    cy.request({ method: "GET", url: SUBSCRIPTION_URL, failOnStatusCode: false });

const putSubscription = (calendars, token) =>
    cy.request({
        method: "PUT",
        url: SUBSCRIPTION_URL,
        body: { calendars },
        failOnStatusCode: false,
        headers: { "content-type": "application/json", "X-CSRF-Token": token },
    });

const resetSubscription = (token) =>
    cy.request({
        method: "POST",
        url: `${SUBSCRIPTION_URL}/reset`,
        failOnStatusCode: false,
        headers: { "content-type": "application/json", "X-CSRF-Token": token },
    });

/**
 * Save a selection and yield a working feed address. Only the save that creates
 * the feed returns it; a member who already has one gets a new one by a reset.
 */
const subscribeWithAddress = (calendars, token) =>
    putSubscription(calendars, token).then((saved) => {
        expect(saved.status).to.eq(200);
        return saved.body.url ?? resetSubscription(token).its("body.url");
    });

/** Fetch the feed the way a calendar app does: no cookies, no headers. */
const fetchFeed = (url) => {
    cy.clearCookies();
    return cy.request({ method: "GET", url, failOnStatusCode: false });
};

/** Titles of the events the tests create; POST /api/events returns no id, so after() looks them up (#9769). */
const createdEventTitles = [];

/** Create an event on a calendar, inside the feed's window. */
const createEvent = (title, calendarId, day) => {
    createdEventTitles.push(title);
    return cy.request({
        method: "POST",
        url: "/api/events",
        headers: { "content-type": "application/json", "x-api-key": adminKey() },
        body: {
            Title: title,
            Type: 1,
            PinnedCalendars: [calendarId],
            Start: `${day}T19:00:00`,
            End: `${day}T20:30:00`,
            Desc: "<p>An evening gathering</p>",
        },
    });
};

/** A day inside the feed window (today − 3 months … today + 18 months). */
const dayInWindow = (monthsAhead) => {
    const date = new Date();
    date.setDate(1);
    date.setMonth(date.getMonth() + monthsAhead);
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}-15`;
};

/** Unfold RFC 5545 continuation lines so a property can be matched whole. */
const unfold = (ics) => ics.replace(/\r\n[ \t]/g, "");

before(() => {
    cy.rememberTestEnv(["admin.api.key"]);
    cy.useChurchTimeZone();
});

after(() => {
    cy.useHostTimeZone();
});

describe("Member Portal calendar subscription", () => {
    before(() => {
        cy.request({
            url: "/admin/api/system/config/sChurchName",
            headers: { "x-api-key": Cypress.testEnv("admin.api.key") },
        }).then((response) => {
            churchName = response.body.value ?? response.body.data ?? churchName;
        });
    });

    after(() => {
        setVisibleCalendars([]);
        cy.makePrivateAdminAPICall("GET", ALL_EVENTS, null, 200).then((resp) => {
            const ids = (resp.body.Events || [])
                .filter((event) => createdEventTitles.includes(event.Title))
                .map((event) => event.Id);
            cy.cleanupEvents(ids);
        });
    });

    describe("Who may call the portal endpoint", () => {
        it("refuses an API key, like every other portal route", () => {
            cy.request({
                method: "GET",
                url: SUBSCRIPTION_URL,
                headers: { "x-api-key": adminKey() },
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.eq(403);
            });
        });
    });

    describe("GET — what a member is offered", () => {
        it("lists exactly the calendars the administrator shares, and no URL before a first save", () => {
            setVisibleCalendars([
                { type: "calendar", id: CHURCH_CALENDAR_ID },
                { type: "system", id: BIRTHDAYS_CALENDAR_ID },
            ]);
            loginAsMember();

            getSubscription().then((response) => {
                expect(response.status).to.eq(200);
                expect(response.body.title).to.eq(`${churchName} Calendar`);

                const ids = response.body.choices.map((choice) => choice.id);
                expect(ids).to.have.members([
                    `calendar:${CHURCH_CALENDAR_ID}`,
                    `system:${BIRTHDAYS_CALENDAR_ID}`,
                ]);
                expect(ids).to.not.include(`calendar:${PRIVATE_CALENDAR_ID}`);

                for (const choice of response.body.choices) {
                    expect(choice.name, "every choice is named").to.be.a("string").and.not.be.empty;
                    expect(choice.color).to.match(/^#[0-9a-f]{3,8}$/i);
                    expect(choice.selected).to.be.a("boolean");
                }
            });
        });
    });

    describe("PUT — saving a selection", () => {
        it("refuses a calendar that is not shared with members", () => {
            setVisibleCalendars([{ type: "calendar", id: CHURCH_CALENDAR_ID }]);
            loginAsMember();
            withCsrfToken((token) => {
                putSubscription([`calendar:${PRIVATE_CALENDAR_ID}`], token).then((response) => {
                    expect(response.status).to.eq(400);
                });
                putSubscription(["calendar:9999"], token).then((response) => {
                    expect(response.status).to.eq(400);
                });
                putSubscription(["not-a-calendar-id"], token).then((response) => {
                    expect(response.status).to.eq(400);
                });
            });
        });

        it("refuses an empty selection", () => {
            setVisibleCalendars([{ type: "calendar", id: CHURCH_CALENDAR_ID }]);
            loginAsMember();
            withCsrfToken((token) => {
                putSubscription([], token).then((response) => {
                    expect(response.status).to.eq(400);
                });
            });
        });

        it("saves a selection and shows the feed address only when it is issued", () => {
            setVisibleCalendars([{ type: "calendar", id: CHURCH_CALENDAR_ID }]);
            loginAsMember();
            withCsrfToken((token) => {
                subscribeWithAddress([`calendar:${CHURCH_CALENDAR_ID}`], token).then((url) => {
                    expect(url).to.match(/\/api\/public\/portal-calendar\/[0-9a-f]{64}\/calendar\.ics$/);
                });
                putSubscription([`calendar:${CHURCH_CALENDAR_ID}`], token).then((response) => {
                    expect(response.status).to.eq(200);
                    expect(response.body.subscribed).to.eq(true);
                    expect(response.body.url, "a later save does not show the address again").to.be.null;
                    expect(response.body.webcalUrl).to.be.null;
                    expect(response.body.title).to.eq(`${churchName} Calendar`);

                    const selected = response.body.choices
                        .filter((choice) => choice.selected)
                        .map((choice) => choice.id);
                    expect(selected).to.deep.eq([`calendar:${CHURCH_CALENDAR_ID}`]);
                });
                getSubscription().then((response) => {
                    expect(response.body.subscribed).to.eq(true);
                    expect(response.body.url).to.be.null;
                });
            });
        });
    });

    describe("The public feed", () => {
        it("serves a valid calendar of the selected calendars only, and changes when the selection does", () => {
            const inWindow = dayInWindow(1);
            const churchEvent = `Feed Church Event ${Cypress._.random(0, 1e6)}`;
            const privateEvent = `Feed Private Event ${Cypress._.random(0, 1e6)}`;

            createEvent(churchEvent, CHURCH_CALENDAR_ID, inWindow);
            createEvent(privateEvent, PRIVATE_CALENDAR_ID, inWindow);
            setVisibleCalendars([
                { type: "calendar", id: CHURCH_CALENDAR_ID },
                { type: "calendar", id: PRIVATE_CALENDAR_ID },
            ]);

            loginAsMember();
            withCsrfToken((token) => {
                subscribeWithAddress([`calendar:${CHURCH_CALENDAR_ID}`], token).then((feedUrl) => {
                    fetchFeed(feedUrl).then((response) => {
                        expect(response.status).to.eq(200);
                        expect(response.headers["content-type"]).to.include("text/calendar");
                        expect(response.headers["content-disposition"]).to.include("calendar.ics");
                        expect(response.headers["cache-control"]).to.include("no-cache");

                        const ics = unfold(response.body);
                        expect(ics).to.include("BEGIN:VCALENDAR");
                        expect(ics).to.include("VERSION:2.0");
                        expect(ics).to.include("PRODID:");
                        expect(ics.trim()).to.match(/END:VCALENDAR$/);
                        expect(ics).to.include(`X-WR-CALNAME:${churchName} Calendar`);
                        expect(ics).to.include("BEGIN:VEVENT");
                        expect(ics).to.include(`SUMMARY:${churchEvent}`);
                        expect(ics).to.include(`CATEGORIES:${CHURCH_CALENDAR_NAME}`);

                        // The calendar that was not ticked is not in the feed,
                        // even though the administrator shares it.
                        expect(ics).to.not.include(`SUMMARY:${privateEvent}`);
                        expect(ics).to.not.include(`CATEGORIES:${PRIVATE_CALENDAR_NAME}`);
                    });

                    // Ticking the other calendar changes the feed at the same address.
                    loginAsMember();
                    withCsrfToken((freshToken) => {
                        putSubscription(
                            [`calendar:${CHURCH_CALENDAR_ID}`, `calendar:${PRIVATE_CALENDAR_ID}`],
                            freshToken
                        ).then((changed) => {
                            expect(changed.body.url, "the address is not shown again").to.be.null;

                            fetchFeed(feedUrl).then((response) => {
                                const ics = unfold(response.body);
                                expect(ics).to.include(`SUMMARY:${churchEvent}`);
                                expect(ics).to.include(`SUMMARY:${privateEvent}`);
                                expect(ics).to.include(`CATEGORIES:${PRIVATE_CALENDAR_NAME}`);
                            });
                        });
                    });
                });
            });
        });

        it("gives a subscriber the contact note for a hidden address, not the place or its room", () => {
            const random = Cypress._.random(0, 1e6);
            const placeName = `Feed Hidden Hall ${random}`;
            const title = `Feed Hidden Place Event ${random}`;

            cy.makePrivateAdminAPICall(
                "POST",
                "/api/locations",
                { Name: placeName, Address: "5 Elm St", ShowAddress: false },
                201
            ).then(({ body: place }) => {
                cy.makePrivateAdminAPICall(
                    "POST",
                    "/api/events",
                    {
                        Title: title,
                        Type: 1,
                        PinnedCalendars: [CHURCH_CALENDAR_ID],
                        Start: `${dayInWindow(4)}T19:00:00`,
                        End: `${dayInWindow(4)}T20:30:00`,
                        LocationId: place.Id,
                        Room: "Den Annex 7",
                    },
                    200
                );
                createdEventTitles.push(title);

                setVisibleCalendars([{ type: "calendar", id: CHURCH_CALENDAR_ID }]);
                loginAsMember();
                withCsrfToken((token) => {
                    subscribeWithAddress([`calendar:${CHURCH_CALENDAR_ID}`], token).then((url) => {
                        fetchFeed(url).then((response) => {
                            const ics = unfold(response.body);
                            expect(ics).to.include(`SUMMARY:${title}`);
                            expect(ics).to.include("LOCATION:Contact the leader for more info");
                            expect(ics).to.not.include(placeName);
                            expect(ics).to.not.include("Den Annex 7");
                            expect(ics).to.not.include("5 Elm St");
                        });
                    });
                });
            });
        });

        it("drops a calendar the administrator stops sharing, without the member touching anything", () => {
            const inWindow = dayInWindow(2);
            const privateEvent = `Feed Unshared Event ${Cypress._.random(0, 1e6)}`;

            createEvent(privateEvent, PRIVATE_CALENDAR_ID, inWindow);
            setVisibleCalendars([
                { type: "calendar", id: CHURCH_CALENDAR_ID },
                { type: "calendar", id: PRIVATE_CALENDAR_ID },
            ]);

            loginAsMember();
            withCsrfToken((token) => {
                subscribeWithAddress(
                    [`calendar:${CHURCH_CALENDAR_ID}`, `calendar:${PRIVATE_CALENDAR_ID}`],
                    token
                ).then((feedUrl) => {
                    fetchFeed(feedUrl).then((response) => {
                        expect(unfold(response.body)).to.include(`SUMMARY:${privateEvent}`);
                    });

                    setVisibleCalendars([{ type: "calendar", id: CHURCH_CALENDAR_ID }]);

                    fetchFeed(feedUrl).then((response) => {
                        expect(response.status).to.eq(200);
                        expect(unfold(response.body)).to.not.include(`SUMMARY:${privateEvent}`);
                    });
                });
            });
        });

        it("escapes and folds the way RFC 5545 asks", () => {
            const inWindow = dayInWindow(3);
            const awkward = `Feed; Comma, Event ${Cypress._.random(0, 1e6)} with a very long title that has to be folded because it runs past seventy-five octets`;

            createEvent(awkward, CHURCH_CALENDAR_ID, inWindow);
            setVisibleCalendars([{ type: "calendar", id: CHURCH_CALENDAR_ID }]);

            loginAsMember();
            withCsrfToken((token) => {
                subscribeWithAddress([`calendar:${CHURCH_CALENDAR_ID}`], token).then((feedUrl) => {
                    fetchFeed(feedUrl).then((response) => {
                        const raw = response.body;

                        // Every content line fits in 75 octets before folding.
                        for (const line of raw.split("\r\n")) {
                            expect(
                                Buffer.byteLength(line, "utf8"),
                                `line within 75 octets: ${line.slice(0, 40)}`
                            ).to.be.at.most(75);
                        }

                        const ics = unfold(raw);
                        expect(ics).to.include(
                            `SUMMARY:${awkward.replace(/([\\,;])/g, "\\$1")}`
                        );

                        // Every VEVENT carries the properties a calendar app needs.
                        const events = ics.split("BEGIN:VEVENT").slice(1);
                        expect(events.length).to.be.greaterThan(0);
                        for (const event of events) {
                            expect(event).to.match(/\r\nUID:[^\r\n]+/);
                            expect(event).to.match(/\r\nDTSTAMP:\d{8}T\d{6}Z/);
                            expect(event).to.match(/\r\nDTSTART[;:]/);
                            expect(event).to.include("END:VEVENT");
                        }
                    });
                });
            });
        });

        it("subscribes to an entire all-day event using an exclusive end date", () => {
            const day = dayInWindow(2);
            const singleDayEnd = `${day.slice(0, -2)}16`;
            const multiDayEnd = `${day.slice(0, -2)}18`;
            const cases = [
                { title: "One-day camp", end: day, feedEnd: singleDayEnd },
                { title: "Three-day camp", end: multiDayEnd, feedEnd: multiDayEnd },
            ];
            for (const { title, end } of cases) {
                createdEventTitles.push(title);
                cy.makePrivateAdminAPICall("POST", "/api/events", {
                    Title: title, Type: 1, Start: day, End: end, PinnedCalendars: [CHURCH_CALENDAR_ID],
                });
            }
            setVisibleCalendars([{ type: "calendar", id: CHURCH_CALENDAR_ID }]);
            loginAsMember();
            withCsrfToken((token) => {
                subscribeWithAddress([`calendar:${CHURCH_CALENDAR_ID}`], token).then((feedUrl) => {
                    fetchFeed(feedUrl).then((response) => {
                        expect(response.status).to.eq(200);
                        const events = unfold(response.body).split("BEGIN:VEVENT");
                        for (const { title, feedEnd } of cases) {
                            const event = events.find((entry) => entry.includes(`SUMMARY:${title}\r\n`));
                            expect(event, title).to.include(`DTSTART;VALUE=DATE:${day.replaceAll("-", "")}\r\n`);
                            expect(event, title).to.include(`DTEND;VALUE=DATE:${feedEnd.replaceAll("-", "")}\r\n`);
                        }
                    });
                });
            });
        });

        it("gives a whole-day VEVENT to a birthday, with no time and no age", () => {
            setVisibleCalendars([{ type: "system", id: BIRTHDAYS_CALENDAR_ID }]);
            loginAsMember();
            withCsrfToken((token) => {
                subscribeWithAddress([`system:${BIRTHDAYS_CALENDAR_ID}`], token).then((feedUrl) => {
                    fetchFeed(feedUrl).then((response) => {
                        expect(response.status).to.eq(200);
                        const ics = unfold(response.body);
                        expect(ics).to.include("DTSTART;VALUE=DATE:");
                        expect(ics).to.include("SUMMARY:Albert C.");
                        expect(ics).to.not.include("Albert Campbell");
                        expect(ics).to.not.match(/SUMMARY:[^\r\n]*\(\d+\)/);
                    });
                });
            });
        });

    });

    describe("Resetting the link", () => {
        it("retires the old address and serves the same calendar at a new one", () => {
            setVisibleCalendars([{ type: "calendar", id: CHURCH_CALENDAR_ID }]);
            loginAsMember();
            withCsrfToken((token) => {
                subscribeWithAddress([`calendar:${CHURCH_CALENDAR_ID}`], token).then((oldUrl) => {
                    loginAsMember();
                    withCsrfToken((freshToken) => {
                        resetSubscription(freshToken).then((reset) => {
                            expect(reset.status).to.eq(200);
                            expect(reset.body.url).to.not.eq(oldUrl);
                            expect(reset.body.url).to.include("/api/public/portal-calendar/");

                            const stillSelected = reset.body.choices
                                .filter((choice) => choice.selected)
                                .map((choice) => choice.id);
                            expect(stillSelected, "a reset keeps the selection").to.deep.eq([
                                `calendar:${CHURCH_CALENDAR_ID}`,
                            ]);

                            fetchFeed(oldUrl).then((response) => {
                                expect(response.status, "the old address stops working").to.eq(404);
                            });
                            fetchFeed(reset.body.url).then((response) => {
                                expect(response.status).to.eq(200);
                                expect(response.body).to.include("BEGIN:VCALENDAR");
                            });
                        });
                    });
                });
            });
        });
    });
});
});
}
