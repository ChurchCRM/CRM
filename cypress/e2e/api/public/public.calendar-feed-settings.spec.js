/// <reference types="cypress" />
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
        // Restore the shipped defaults so other specs are unaffected. Every
        // call is chained so Cypress awaits the full cleanup.
        setConfig("iCalendarFeedMonthsBack", "1")
            .then(() => setConfig("iCalendarFeedMonthsAhead", "12"))
            .then(() => setConfig("iCalendarFeedMaxEvents", "1000"))
            .then(() => {
                if (!calendarId) return null;
                return cy.wrap(createdEventIds).each((id) =>
                    cy.makePrivateAdminAPICall("DELETE", `/api/events/${id}`, null, 200),
                );
            })
            .then(() => {
                if (calendarId) {
                    return cy.makePrivateAdminAPICall(
                        "DELETE",
                        `/api/calendars/${calendarId}`,
                        null,
                        200,
                    );
                }
                return null;
            });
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
        setConfig("iCalendarFeedMaxEvents", "1");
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
        setConfig("iCalendarFeedMaxEvents", "1");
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
        setConfig("iCalendarFeedMaxEvents", "1");
        // /fullcalendar shares the middleware but not the feed defaults: the
        // embedded calendar keeps the full, unfiltered event set.
        cy.request(`/api/public/calendar/${accessToken}/fullcalendar`).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.length(4);
        });
    });
});
