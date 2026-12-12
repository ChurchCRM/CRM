/// <reference types="cypress" />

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

describe("Public Calendar Feed - Default window and limit", () => {
    const DEFAULT_MAX = 100;
    const TOTAL_EVENTS = 102;
    let calendarId;
    let accessToken;
    let eventTypeId;
    const createdEventIds = [];

    const now = new Date();
    const pad = (n) => String(n).padStart(2, "0");
    const dateStr = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
    const nextYear = new Date(now.getFullYear() + 1, now.getMonth(), now.getDate());
    const endWindow = `${nextYear.getFullYear()}-${pad(nextYear.getMonth() + 1)}-${pad(nextYear.getDate())}`;

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bEnableExternalCalendarAPI", { value: "1" }, 200);
        cy.makePrivateAdminAPICall("GET", "/api/events/types", null, 200).then((resp) => {
            eventTypeId = resp.body.EventTypes[0].Id;
        });
        cy.makePrivateAdminAPICall("POST", "/api/calendars", {
            Name: `BoundTest-${Date.now()}`,
            ForegroundColor: "#ffffff",
            BackgroundColor: "#3788d8",
        }, 200)
            .then((resp) => {
                calendarId = resp.body.Id;
                return cy.makePrivateAdminAPICall(
                    "POST",
                    `/api/calendars/${calendarId}/NewAccessToken`,
                    null,
                    200,
                );
            })
            .then((resp) => {
                accessToken = resp.body.AccessToken;
            })
            .then(() => {
                for (let i = 0; i < TOTAL_EVENTS; i++) {
                    cy.makePrivateAdminAPICall(
                        "POST",
                        "/api/events/",
                        {
                            Title: `Bounded Event ${i}`,
                            Type: eventTypeId,
                            Desc: "",
                            Text: "",
                            Start: `${dateStr} 10:00:00`,
                            End: `${dateStr} 11:00:00`,
                            PinnedCalendars: [calendarId],
                        },
                        200,
                    ).then((resp) => {
                        if (resp.body?.eventId) createdEventIds.push(resp.body.eventId);
                    });
                }
            });
    });

    after(() => {
        if (!calendarId) return;
        cy.then(() => {
            createdEventIds.forEach((id) => {
                cy.makePrivateAdminAPICall("DELETE", `/api/events/${id}`, null, 200);
            });
        }).then(() => {
            cy.makePrivateAdminAPICall("DELETE", `/api/calendars/${calendarId}`, null, 200);
        });
    });

    it("bounds parameter-free JSON and ICS feeds to the default maximum", () => {
        cy.request(`/api/public/calendar/${accessToken}/events`).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(DEFAULT_MAX);
        });
        cy.request(`/api/public/calendar/${accessToken}/ics`).then((resp) => {
            expect(resp.status).to.eq(200);
            const matches = resp.body.match(/BEGIN:VEVENT/g) || [];
            expect(matches).to.have.length(DEFAULT_MAX);
        });
    });

    it("honors explicit start, end, and max parameters", () => {
        cy.request({
            url: `/api/public/calendar/${accessToken}/events`,
            qs: { start: dateStr, end: endWindow, max: TOTAL_EVENTS + 5 },
        }).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(TOTAL_EVENTS);
        });
    });

    it("does not truncate an explicit window without max", () => {
        cy.request({
            url: `/api/public/calendar/${accessToken}/events`,
            qs: { start: dateStr, end: endWindow },
        }).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(TOTAL_EVENTS);
        });
    });
});
