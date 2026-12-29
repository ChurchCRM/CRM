/// <reference types="cypress" />

import { seedLegacyEventCap } from "../../../support/calendar-feed";
{
/**
 * Regression coverage for public calendar event visibility (PR #8981 / issue #8949).
 *
 * Bugs guarded against:
 *   1. ?? vs ?: in the date-parse fallback chain — DateTime::createFromFormat()
 *      returns false, not null, so ?? stopped the chain silently and the
 *      fullcalendar endpoint returned 400, showing no events at all.
 *   2. Wrong filter semantics — containment logic hid events with NULL end
 *      dates and events that span the view boundary.
 *   3. Stale moment-with-locales.min.js script causing a 404 on the HTML page.
 *
 * Asserts all three public output formats (JSON events, iCal, HTML) show the
 * same event, and that wall-clock times survive the timezone round-trip.
 */
describe("Public Calendar - Event Visibility (regression: PR #8981)", () => {
    const eventTypeId = 1; // Church Service — seeded in every demo install

    // Event 3 days from today — always within the current month's view window
    const target = new Date();
    target.setDate(target.getDate() + 3);
    const dateStr    = target.toISOString().slice(0, 10); // YYYY-MM-DD
    const eventStart = `${dateStr}T14:00:00`;
    const eventEnd   = `${dateStr}T15:30:00`;
    const eventTitle = `Public-Calendar-Regression-${Date.now()}`;

    // View window in the format FullCalendar sends when using a named church
    // timezone: no timezone offset. This is exactly the format that the
    // ?? → ?: fix enables — if the fix regresses the /fullcalendar endpoint
    // will return 400 and the test will fail.
    const viewStart = `${dateStr.slice(0, 7)}-01T00:00:00`; // first of the month
    // Use the first instant of the *next* month as viewEnd (exclusive bound).
    // "-31T00:00:00" is wrong for events on the 31st: the PHP filter is
    // event_start < viewEnd (strict), so an event at 14:00 on the 31st is
    // excluded when viewEnd is "...-31T00:00:00". Using next-month-01 is the
    // standard FullCalendar convention and is always safe.
    // Use UTC methods throughout so viewEnd is consistent with dateStr (also UTC).
    const _nextYear  = target.getUTCMonth() === 11 ? target.getUTCFullYear() + 1 : target.getUTCFullYear();
    const _nextMon   = target.getUTCMonth() === 11 ? 1 : target.getUTCMonth() + 2; // +2: getUTCMonth is 0-based
    const viewEnd    = `${_nextYear}-${String(_nextMon).padStart(2, "0")}-01T00:00:00`;

    let calendarId;
    let accessToken;

    // -- helpers -----------------------------------------------------------
    const dateOf = (dt) => (dt ?? "").match(/(\d{4}-\d{2}-\d{2})/)?.[1] ?? null;
    const timeOf = (dt) => (dt ?? "").match(/T?(\d{2}:\d{2}):\d{2}/)?.[1] ?? null;

    // -- setup / teardown --------------------------------------------------
    before(() => {
        // Ensure the public calendar feature is enabled
        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/system/config/bEnableExternalCalendarAPI",
            { value: "1" },
            200,
        );

        // Create a dedicated test calendar
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/calendars/",
            {
                Name: `Test-${eventTitle}`,
                ForegroundColor: "#ffffff",
                BackgroundColor: "#3788d8",
            },
            200,
        ).then((calResp) => {
            calendarId = calResp.body.Id;

            // Generate public access token
            cy.makePrivateAdminAPICall(
                "POST",
                `/api/calendars/${calendarId}/NewAccessToken`,
                null,
                200,
            ).then((tokenResp) => {
                accessToken = tokenResp.body.AccessToken;
            });

            // Create the event pinned to this calendar
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/events/",
                {
                    Title: eventTitle,
                    Type: eventTypeId,
                    Desc: "<p>Regression test description</p>",
                    Text: "",
                    Start: eventStart,
                    End: eventEnd,
                    PinnedCalendars: [calendarId],
                },
                200,
            );
        });
    });

    after(() => {
        if (!calendarId) return;

        // The calendar API blocks deletion while events are still pinned to it.
        // Fetch event IDs from the public endpoint, delete each event, then
        // delete the calendar — all chained so order is guaranteed.
        cy.request({
            method: "GET",
            url: `/api/public/calendar/${accessToken}/events`,
            failOnStatusCode: false,
        })
            .then((resp) => {
                if (resp.status === 200 && Array.isArray(resp.body)) {
                    resp.body.forEach((evt) => {
                        if (evt.Id) {
                            cy.makePrivateAdminAPICall("DELETE", `/api/events/${evt.Id}`, null, 200);
                        }
                    });
                }
            })
            .then(() => {
                cy.makePrivateAdminAPICall("DELETE", `/api/calendars/${calendarId}`, null, 200);
            });
    });

    // -- JSON /events endpoint: no date filter ----------------------------
    it("GET /events returns the event with correct wall-clock times (unfiltered)", () => {
        cy.request({
            method: "GET",
            url: `/api/public/calendar/${accessToken}/events`,
            failOnStatusCode: false,
        }).then((resp) => {
            expect(resp.status, "/events must return 200").to.equal(200);
            expect(resp.body).to.be.an("array");

            const mine = resp.body.find((e) => e.Title === eventTitle);
            expect(mine, `event "${eventTitle}" must appear in /events`).to.exist;

            // Wall-clock date and time must survive the timezone round-trip
            expect(dateOf(mine.Start), "start date").to.equal(dateStr);
            expect(timeOf(mine.Start), "start wall-clock time").to.equal("14:00");
            expect(dateOf(mine.End),   "end date").to.equal(dateStr);
            expect(timeOf(mine.End),   "end wall-clock time").to.equal("15:30");
        });
    });

    // -- FullCalendar /fullcalendar endpoint: date-filtered ---------------
    it("GET /fullcalendar returns 200 and the event with FullCalendar-style date params (regression: ?? vs ?:)", () => {
        // FullCalendar sends dates WITHOUT a timezone offset when using a named
        // church timezone — this is the exact format that triggered the 400 bug.
        cy.request({
            method: "GET",
            url: `/api/public/calendar/${accessToken}/fullcalendar`,
            qs: { start: viewStart, end: viewEnd },
            failOnStatusCode: false,
        }).then((resp) => {
            expect(
                resp.status,
                "must not return 400 — the ?: fix must accept no-offset ISO 8601 dates",
            ).to.equal(200);

            const events = Array.isArray(resp.body) ? resp.body : [];
            const mine = events.find((e) => e.title === eventTitle);
            expect(mine, `event "${eventTitle}" must appear in /fullcalendar feed`).to.exist;

            // Wall-clock times must survive the timezone round-trip
            expect(dateOf(mine.start), "start date in FullCalendar feed").to.equal(dateStr);
            expect(timeOf(mine.start), "start wall-clock in feed").to.equal("14:00");
            expect(dateOf(mine.end),   "end date in FullCalendar feed").to.equal(dateStr);
            expect(timeOf(mine.end),   "end wall-clock in feed").to.equal("15:30");

            // Description must be plain text — HTML stripped by strip_tags()
            expect(
                mine.extendedProps?.description,
                "description must be plain text (HTML stripped)",
            ).to.equal("Regression test description");

            // allDay must be false — event has explicit start and end times
            expect(mine.allDay, "timed event must not be allDay").to.be.false;
        });
    });

    // -- iCal /ics endpoint -----------------------------------------------
    it("GET /ics returns a valid iCal file containing the event", () => {
        cy.request({
            method: "GET",
            url: `/api/public/calendar/${accessToken}/ics`,
            failOnStatusCode: false,
        }).then((resp) => {
            expect(resp.status, "/ics must return 200").to.equal(200);
            expect(resp.headers["content-type"]).to.include("text/calendar");
            expect(resp.body).to.include("BEGIN:VCALENDAR");
            expect(resp.body).to.include("BEGIN:VEVENT");
            expect(resp.body).to.include(eventTitle);
            expect(resp.body).to.include("END:VEVENT");
            expect(resp.body).to.include("END:VCALENDAR");
        });
    });

    it("GET /ics escapes TEXT special characters in SUMMARY (RFC 5545)", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/events/",
            {
                Title: "Fish, Chips; Peas\\Beans",
                Type: eventTypeId,
                Desc: "",
                Text: "",
                Start: eventStart,
                End: eventEnd,
                PinnedCalendars: [calendarId],
            },
            200,
        );
        cy.request(`/api/public/calendar/${accessToken}/ics`).then((resp) => {
            expect(resp.body).to.include("SUMMARY:Fish\\, Chips\\; Peas\\\\Beans");
        });
    });

    // -- HTML page --------------------------------------------------------
    it("GET /external/calendars/{token} loads correctly — no 404s, shows timezone option", () => {
        cy.request({
            method: "GET",
            url: `/external/calendars/${accessToken}`,
            failOnStatusCode: false,
        }).then((resp) => {
            expect(resp.status, "HTML calendar page must return 200").to.equal(200);
            expect(resp.headers["content-type"]).to.include("text/html");

            // FullCalendar webpack bundle must be loaded (temporal-polyfill + FC bundled via ESM).
            // v6: fullcalendar/index.global.min.js (old, removed)
            // v7 webpack: external-calendar.min.js
            expect(resp.body).to.include("external-calendar.min.js");

            // The stale moment-with-locales.min.js (which 404ed and broke the page)
            // must no longer be referenced
            expect(
                resp.body,
                "moment-with-locales.min.js must be removed (file does not exist on disk)",
            ).not.to.include("moment-with-locales.min.js");

            // FullCalendar's timeZone option must be wired up.
            // The value is passed as a JSON blob (window.CRM.externalCalendarArgs),
            // so the key is quoted: '"timeZone":' not 'timeZone:'.
            expect(resp.body).to.include('"timeZone":');
            expect(resp.body).to.include('"desktopDefaultView":');
            expect(resp.body).to.include('"mobileDefaultView":');
            expect(resp.body).to.include('/skin/v2/fc-themes/');

            // --- Framing headers: calendar.php (happy path) ---
            // The page must be embeddable in a cross-origin <iframe>.
            // Verify X-Frame-Options is absent and CSP frame-ancestors is open.
            expect(
                resp.headers["x-frame-options"],
                "x-frame-options must be absent on the external calendar route",
            ).to.be.undefined;

            const cspHeader = resp.headers["content-security-policy"];
            expect(cspHeader, "a CSP header must be present").to.be.a("string");
            expect(cspHeader).to.match(
                /frame-ancestors \*/,
                'frame-ancestors must be "*" on the external calendar page',
            );
            expect(cspHeader).not.to.match(
                /frame-ancestors 'self'/,
                "frame-ancestors must not restrict to 'self' on the external calendar page",
            );
        });
    });
});
}

// public.calendar-feed-settings.spec.js
{
// Issue #13276: the public calendar feed defaults (window and max events) are
// admin settings. The shipped defaults are 1 month back, 12 months ahead and
// 1000 max events, so a parameter-free feed is bounded out of the box; an
// admin can set a value of 0 to remove that bound. Parameter-free requests on
// the /events and /ics feed routes use the settings; explicit start/end/max
// and the /fullcalendar route (which shares the middleware) are untouched.

describe("Public Calendar Feed - configurable defaults (issue #13276)", () => {
    const eventTypeId = 1; // Church Service — seeded in every demo install

    const pad = (n) => String(n).padStart(2, "0");
    const monthOffset = (months, dayOffset = 0) => {
        const d = new Date();
        d.setMonth(d.getMonth() + months);
        d.setDate(d.getDate() + dayOffset);
        return d;
    };
    const dateStr = (dt) => `${dt.getFullYear()}-${pad(dt.getMonth() + 1)}-${pad(dt.getDate())}`;
    const dateTime = (dt) => `${dateStr(dt)} 10:00:00`;
    const nextDay = (dt) => {
        const d = new Date(dt);
        d.setDate(d.getDate() + 1);
        return dateStr(d);
    };

    // Seeded events (oldest first): -3 months (outside a 1-month-back window),
    // -15 days, +3 days (both inside), +15 months (outside a 12-month-ahead
    // window). With the shipped defaults only the two inside the window are
    // served; an admin-set 0 on every setting serves all four.
    const events = [
        { key: "past-3m", dt: monthOffset(-3) },
        { key: "past-15d", dt: monthOffset(0, -15) },
        { key: "future-3d", dt: monthOffset(0, 3) },
        { key: "future-15m", dt: monthOffset(15) },
    ];

    let calendarId;
    let accessToken;
    const createdEventIds = [];
    const feedSettings = ["bEnableExternalCalendarAPI", "iCalendarFeedMonthsBack", "iCalendarFeedMonthsAhead", "iCalendarFeedMaxEvents"];
    const savedSettings = {};

    const setConfig = (key, value) =>
        cy.makePrivateAdminAPICall("POST", `/admin/api/system/config/${key}`, { value }, 200);

    const seedEvent = (ev) =>
        cy
            .makePrivateAdminAPICall(
                "POST",
                "/api/events/",
                {
                    Title: `Feed-Settings-${ev.key}-${Date.now()}`,
                    Type: eventTypeId,
                    Desc: "",
                    Text: "",
                    Start: dateTime(ev.dt),
                    End: `${dateStr(ev.dt)} 11:00:00`,
                    PinnedCalendars: [calendarId],
                },
                200,
            )
            .then((resp) => {
                createdEventIds.push(resp.body.eventId);
            });

    before(() => {
        feedSettings.forEach((name) => cy.getSystemConfig(name).then((value) => {
            savedSettings[name] = value;
        }));
        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/system/config/bEnableExternalCalendarAPI",
            { value: "1" },
            200,
        );
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/calendars/",
            {
                Name: `FeedSettings-${Date.now()}`,
                ForegroundColor: "#ffffff",
                BackgroundColor: "#3788d8",
            },
            200,
        )
            .then((calResp) => {
                calendarId = calResp.body.Id;
                return cy.makePrivateAdminAPICall(
                    "POST",
                    `/api/calendars/${calendarId}/NewAccessToken`,
                    null,
                    200,
                );
            })
            .then((tokenResp) => {
                accessToken = tokenResp.body.AccessToken;
            });
        cy.wrap(events).each((ev) => seedEvent(ev));
    });

    after(() => {
        cy.wrap(createdEventIds).each((id) => cy.makePrivateAdminAPICall("DELETE", `/api/events/${id}`, null, 200));
        cy.then(() => calendarId && cy.makePrivateAdminAPICall("DELETE", `/api/calendars/${calendarId}`, null, 200));
        feedSettings.forEach((name) => cy.restoreSystemConfig(name, savedSettings[name]));
    });

    it("bounds the parameter-free feed with the shipped defaults", () => {
        setConfig("iCalendarFeedMonthsBack", "1");
        setConfig("iCalendarFeedMonthsAhead", "12");
        setConfig("iCalendarFeedMaxEvents", "1000");
        cy.request(`/api/public/calendar/${accessToken}/events`).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(2);
            const titles = resp.body.map((e) => e.Title).join(",");
            expect(titles).to.contain("past-15d");
            expect(titles).to.contain("future-3d");
        });
        cy.request(`/api/public/calendar/${accessToken}/ics`).then((resp) => {
            expect(resp.status).to.eq(200);
            const matches = resp.body.match(/BEGIN:VEVENT/g) || [];
            expect(matches).to.have.length(2);
        });
    });

    it("bounds a percent-encoded spelling of the feed URL like the canonical URL", () => {
        setConfig("iCalendarFeedMonthsBack", "1");
        setConfig("iCalendarFeedMonthsAhead", "12");
        setConfig("iCalendarFeedMaxEvents", "1000");
        cy.request(`/api/public/calendar/${accessToken}/%65vents`).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(2);
        });
        cy.request(`/api/public/calendar/${accessToken}/%69cs`).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body.match(/BEGIN:VEVENT/g) || []).to.have.length(2);
        });
    });

    it("keeps the parameter-free feed unbounded when an admin sets 0", () => {
        setConfig("iCalendarFeedMonthsBack", "0");
        setConfig("iCalendarFeedMonthsAhead", "0");
        setConfig("iCalendarFeedMaxEvents", "0");
        cy.request(`/api/public/calendar/${accessToken}/events`).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(4);
        });
        cy.request(`/api/public/calendar/${accessToken}/ics`).then((resp) => {
            expect(resp.status).to.eq(200);
            const matches = resp.body.match(/BEGIN:VEVENT/g) || [];
            expect(matches).to.have.length(4);
        });
    });

    it("caps the parameter-free feed at the configured max events", () => {
        setConfig("iCalendarFeedMonthsBack", "1");
        setConfig("iCalendarFeedMonthsAhead", "12");
        seedLegacyEventCap();
        cy.request(`/api/public/calendar/${accessToken}/events`).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(1);
            const titles = resp.body.map((e) => e.Title).join(",");
            expect(titles).to.contain("past-15d");
            expect(titles).to.not.contain("future-3d");
        });
        setConfig("iCalendarFeedMaxEvents", "0");
        cy.request(`/api/public/calendar/${accessToken}/events`).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(2);
        });
    });

    it("applies the configured months-ahead setting to the parameter-free feed", () => {
        setConfig("iCalendarFeedMonthsBack", "1");
        setConfig("iCalendarFeedMaxEvents", "0");
        setConfig("iCalendarFeedMonthsAhead", "24");
        cy.request(`/api/public/calendar/${accessToken}/events`).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(3);
        });
        cy.request(`/api/public/calendar/${accessToken}/ics`).then((resp) => {
            expect(resp.status).to.eq(200);
            const matches = resp.body.match(/BEGIN:VEVENT/g) || [];
            expect(matches).to.have.length(3);
        });
        setConfig("iCalendarFeedMonthsAhead", "12");
        cy.request(`/api/public/calendar/${accessToken}/events`).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(2);
        });
    });

    it("applies the configured months-back setting to the parameter-free feed", () => {
        setConfig("iCalendarFeedMonthsAhead", "12");
        setConfig("iCalendarFeedMaxEvents", "0");
        setConfig("iCalendarFeedMonthsBack", "6");
        cy.request(`/api/public/calendar/${accessToken}/events`).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(3);
        });
        setConfig("iCalendarFeedMonthsBack", "1");
        cy.request(`/api/public/calendar/${accessToken}/events`).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(2);
        });
    });

    it("leaves explicit start, end, and max requests untouched by the settings", () => {
        setConfig("iCalendarFeedMonthsBack", "0");
        setConfig("iCalendarFeedMonthsAhead", "0");
        seedLegacyEventCap();
        const start = dateStr(monthOffset(-3, -1));
        const end = nextDay(monthOffset(16));
        cy.request({
            url: `/api/public/calendar/${accessToken}/events`,
            qs: { start, end, max: 10 },
        }).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(4);
        });

        // An explicit max of 0 keeps its pre-change meaning (LIMIT 0: no rows).
        cy.request({
            url: `/api/public/calendar/${accessToken}/events`,
            qs: { start, end, max: 0 },
        }).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(0);
        });

        // A max-only request draws from the full calendar — no default window.
        cy.request({
            url: `/api/public/calendar/${accessToken}/events`,
            qs: { max: 10 },
        }).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(4);
        });

        // A date-only request stays uncapped by the max-events setting.
        cy.request({
            url: `/api/public/calendar/${accessToken}/events`,
            qs: { start, end },
        }).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(4);
        });
    });

    it("leaves the parameter-free fullcalendar route untouched by the settings", () => {
        setConfig("iCalendarFeedMonthsBack", "1");
        setConfig("iCalendarFeedMonthsAhead", "12");
        seedLegacyEventCap();
        // /fullcalendar shares the middleware but not the feed defaults: the
        // embedded calendar keeps the full, unfiltered event set.
        cy.request(`/api/public/calendar/${accessToken}/fullcalendar`).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(4);
        });
    });

    it("only accepts public feed presets and keeps the saved value on rejection", () => {
        for (const key of ["iCalendarFeedMonthsBack", "iCalendarFeedMonthsAhead", "iCalendarFeedMaxEvents"]) {
            const preset = key === "iCalendarFeedMaxEvents" ? "10000" : "36";
            setConfig(key, preset);
            for (const value of ["1.5", 0.9999999999999999, "-1", "17", "10001", true]) {
                cy.makePrivateAdminAPICall("POST", `/admin/api/system/config/${key}`, { value }, 400);
            }
            cy.getSystemConfig(key).should("eq", preset);
        }
    });
});
}

// public.calendar-token-scope.spec.js
{
/**
 * Security regression: a public calendar access token must only ever expose
 * the events of the calendar it belongs to.
 *
 * PublicCalendarMiddleware::getEvents() built the "overlaps the view window"
 * filter with a raw Propel `where()` string:
 *
 *     $events->where('events_event.event_end IS NULL OR events_event.event_end >= ?', ...)
 *
 * Propel ANDs each criterion onto the WHERE clause without wrapping it in
 * parentheses, so the calendar restriction and the raw OR flattened into
 *
 *     ... calendar_id = ? AND event_end IS NULL OR event_end >= ? ...
 *
 * `OR` binds looser than `AND`, so the right-hand side alone satisfied the
 * predicate: every event in the system whose end fell after the view start was
 * returned, no matter which calendar it was pinned to. Any holder of any public
 * token could therefore read private calendars through /events, /fullcalendar
 * and /ics — and through the public page at /external/calendars/{token}, which
 * feeds off /fullcalendar. The leak only triggered when a `start` parameter was
 * sent, which FullCalendar always does.
 *
 * These specs pin one event to each of two separate calendars in the same view
 * window and assert that each calendar's token sees its own event and never the
 * other one — with and without the `start` filter.
 */
describe("Public Calendar - access token scope (security)", () => {
    const eventTypeId = 1; // Church Service — seeded in every demo install

    const stamp = Date.now();
    const calendarAName = `TokenScope-A-${stamp}`;
    const calendarBName = `TokenScope-B-${stamp}`;
    const eventATitle = `TokenScope-Event-A-${stamp}`;
    const eventBTitle = `TokenScope-Event-B-${stamp}`;

    // Both events land on the same day, 3 days out, so a single view window
    // covers both. Only the calendar filter can tell them apart.
    const target = new Date();
    target.setDate(target.getDate() + 3);
    const dateStr = target.toISOString().slice(0, 10); // YYYY-MM-DD
    const eventStart = `${dateStr}T14:00:00`;
    const eventEnd = `${dateStr}T15:30:00`;

    // FullCalendar-style window: first of this month .. first of next month,
    // sent without a timezone offset, exactly as the embedded calendar does.
    const viewStart = `${dateStr.slice(0, 7)}-01T00:00:00`;
    const _nextYear = target.getUTCMonth() === 11 ? target.getUTCFullYear() + 1 : target.getUTCFullYear();
    const _nextMon = target.getUTCMonth() === 11 ? 1 : target.getUTCMonth() + 2; // +2: getUTCMonth is 0-based
    const viewEnd = `${_nextYear}-${String(_nextMon).padStart(2, "0")}-01T00:00:00`;
    const windowQs = { start: viewStart, end: viewEnd };

    let calendarAId;
    let calendarBId;
    let tokenA;
    let tokenB;

    // -- helpers -----------------------------------------------------------

    /** Create a calendar, mint its public access token, pin one event to it. */
    function seedCalendar(name, eventTitle, onReady) {
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/calendars/",
            { Name: name, ForegroundColor: "#ffffff", BackgroundColor: "#3788d8" },
            200,
        ).then((calResp) => {
            const calendarId = calResp.body.Id;

            cy.makePrivateAdminAPICall(
                "POST",
                `/api/calendars/${calendarId}/NewAccessToken`,
                null,
                200,
            ).then((tokenResp) => {
                cy.makePrivateAdminAPICall(
                    "POST",
                    "/api/events/",
                    {
                        Title: eventTitle,
                        Type: eventTypeId,
                        Desc: "",
                        Text: "",
                        Start: eventStart,
                        End: eventEnd,
                        PinnedCalendars: [calendarId],
                    },
                    200,
                ).then(() => onReady(calendarId, tokenResp.body.AccessToken));
            });
        });
    }

    /** Delete every event visible on a token's calendar, then the calendar. */
    function tearDownCalendar(calendarId, token) {
        if (!calendarId) return;

        cy.request({
            method: "GET",
            url: `/api/public/calendar/${token}/events`,
            failOnStatusCode: false,
        })
            .then((resp) => {
                if (resp.status === 200 && Array.isArray(resp.body)) {
                    resp.body.forEach((evt) => {
                        if (evt.Id) {
                            // 404 is tolerated: an earlier crashed run may have
                            // already removed the event. Aborting here would skip
                            // the calendar delete below and orphan the calendar,
                            // which then 409s forever because events stay pinned.
                            cy.makePrivateAdminAPICall(
                                "DELETE",
                                `/api/events/${evt.Id}`,
                                null,
                                [200, 404],
                            );
                        }
                    });
                }
            })
            .then(() => {
                cy.makePrivateAdminAPICall("DELETE", `/api/calendars/${calendarId}`, null, 200);
            });
    }

    // -- setup / teardown --------------------------------------------------
    before(() => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/system/config/bEnableExternalCalendarAPI",
            { value: "1" },
            200,
        );

        seedCalendar(calendarAName, eventATitle, (id, token) => {
            calendarAId = id;
            tokenA = token;
        });
        seedCalendar(calendarBName, eventBTitle, (id, token) => {
            calendarBId = id;
            tokenB = token;
        });
    });

    after(() => {
        // Events must go before their calendars: the calendar API refuses to
        // delete a calendar that still has events pinned to it.
        tearDownCalendar(calendarAId, tokenA);
        tearDownCalendar(calendarBId, tokenB);

        // Leave external sharing off, matching the seed default.
        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/system/config/bEnableExternalCalendarAPI",
            { value: "0" },
            200,
        );
    });

    // -- JSON /events, date-filtered (the leaking path) --------------------
    it("GET /events?start&end returns only the token's own calendar", () => {
        cy.request({
            method: "GET",
            url: `/api/public/calendar/${tokenA}/events`,
            qs: windowQs,
            failOnStatusCode: false,
        }).then((resp) => {
            expect(resp.status, "/events must return 200").to.equal(200);
            expect(resp.body, "/events must return an array").to.be.an("array");

            const titles = resp.body.map((e) => e.Title);
            expect(titles, "calendar A's own event must be present").to.include(eventATitle);
            expect(
                titles,
                "calendar B's event must NOT leak through calendar A's token",
            ).not.to.include(eventBTitle);
        });
    });

    it("GET /events?start&end does not leak in the other direction either", () => {
        cy.request({
            method: "GET",
            url: `/api/public/calendar/${tokenB}/events`,
            qs: windowQs,
            failOnStatusCode: false,
        }).then((resp) => {
            expect(resp.status, "/events must return 200").to.equal(200);
            expect(resp.body, "/events must return an array").to.be.an("array");

            const titles = resp.body.map((e) => e.Title);
            expect(titles, "calendar B's own event must be present").to.include(eventBTitle);
            expect(
                titles,
                "calendar A's event must NOT leak through calendar B's token",
            ).not.to.include(eventATitle);
        });
    });

    // -- FullCalendar feed (what the public HTML page fetches) -------------

    /** Assert the FullCalendar feed for `token` shows `ownTitle` and never `otherTitle`. */
    function assertFullCalendarScoped(getToken, ownTitle, otherTitle, ownLabel, otherLabel) {
        cy.request({
            method: "GET",
            url: `/api/public/calendar/${getToken()}/fullcalendar`,
            qs: windowQs,
            failOnStatusCode: false,
        }).then((resp) => {
            expect(resp.status, "/fullcalendar must return 200").to.equal(200);
            expect(resp.body, "/fullcalendar must return an array").to.be.an("array");

            const titles = resp.body.map((e) => e.title);
            expect(titles, `calendar ${ownLabel}'s own event must be present`).to.include(ownTitle);
            expect(
                titles,
                `calendar ${otherLabel}'s event must NOT leak into calendar ${ownLabel}'s FullCalendar feed`,
            ).not.to.include(otherTitle);
        });
    }

    it("GET /fullcalendar?start&end returns only the token's own calendar", () => {
        assertFullCalendarScoped(() => tokenA, eventATitle, eventBTitle, "A", "B");
    });

    it("GET /fullcalendar?start&end does not leak in the other direction either", () => {
        assertFullCalendarScoped(() => tokenB, eventBTitle, eventATitle, "B", "A");
    });

    // -- iCal export -------------------------------------------------------

    /** Assert the .ics export for `token` contains `ownTitle` and never `otherTitle`. */
    function assertIcsScoped(getToken, ownTitle, otherTitle, ownLabel, otherLabel) {
        cy.request({
            method: "GET",
            url: `/api/public/calendar/${getToken()}/ics`,
            qs: windowQs,
            failOnStatusCode: false,
        }).then((resp) => {
            expect(resp.status, "/ics must return 200").to.equal(200);
            expect(resp.headers["content-type"]).to.include("text/calendar");
            expect(resp.body, `calendar ${ownLabel}'s own event must be present`).to.include(ownTitle);
            expect(
                resp.body,
                `calendar ${otherLabel}'s event must NOT leak into calendar ${ownLabel}'s .ics download`,
            ).not.to.include(otherTitle);
        });
    }

    it("GET /ics?start&end exports only the token's own calendar", () => {
        assertIcsScoped(() => tokenA, eventATitle, eventBTitle, "A", "B");
    });

    it("GET /ics?start&end does not leak in the other direction either", () => {
        assertIcsScoped(() => tokenB, eventBTitle, eventATitle, "B", "A");
    });

    // -- unfiltered path: already correct, guards against regressing it ----
    it("GET /events without a date filter returns only the token's own calendar", () => {
        cy.request({
            method: "GET",
            url: `/api/public/calendar/${tokenA}/events`,
            failOnStatusCode: false,
        }).then((resp) => {
            expect(resp.status, "/events must return 200").to.equal(200);
            expect(resp.body, "/events must return an array").to.be.an("array");

            const titles = resp.body.map((e) => e.Title);
            expect(titles, "calendar A's own event must be present").to.include(eventATitle);
            expect(
                titles,
                "calendar B's event must not appear without a date filter either",
            ).not.to.include(eventBTitle);
        });
    });

    it("GET /ics without a date filter exports only the token's own calendar", () => {
        cy.request({
            method: "GET",
            url: `/api/public/calendar/${tokenA}/ics`,
            failOnStatusCode: false,
        }).then((resp) => {
            expect(resp.status, "/ics must return 200").to.equal(200);
            expect(resp.body, "calendar A's own event must be present").to.include(eventATitle);
            expect(
                resp.body,
                "calendar B's event must not appear without a date filter either",
            ).not.to.include(eventBTitle);
        });
    });

    // -- end-only filter ---------------------------------------------------
    it("GET /events with only an end date returns only the token's own calendar", () => {
        cy.request({
            method: "GET",
            url: `/api/public/calendar/${tokenA}/events`,
            qs: { end: viewEnd },
            failOnStatusCode: false,
        }).then((resp) => {
            expect(resp.status, "/events must return 200").to.equal(200);
            expect(resp.body, "/events must return an array").to.be.an("array");

            const titles = resp.body.map((e) => e.Title);
            expect(titles, "calendar A's own event must be present").to.include(eventATitle);
            expect(
                titles,
                "calendar B's event must not appear with an end-only filter",
            ).not.to.include(eventBTitle);
        });
    });
});
}
