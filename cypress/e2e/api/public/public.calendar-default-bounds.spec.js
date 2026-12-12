/// <reference types="cypress" />

/**
 * Regression coverage for issue #12769.
 *
 * PublicCalendarMiddleware::getEvents() only bounded the result when the
 * caller passed start/end/max. A parameter-free request against a
 * long-lived calendar loaded its entire event history into memory and
 * returned all of it, for both the JSON events feed and the ICS feed.
 *
 * These specs assert that a parameter-free request now applies a default
 * date window and a default event cap, and that explicit start/end/max
 * still behave exactly as before.
 */
describe("Public Calendar - default window and max bound (issue #12769)", () => {
    const eventTypeId = 1; // Church Service — seeded in every demo install
    const stamp = Date.now();

    const isoDateAtOffset = (days) => {
        const d = new Date();
        d.setDate(d.getDate() + days);
        return d.toISOString().slice(0, 10); // YYYY-MM-DD
    };

    let calendarId;
    let accessToken;
    const eventIds = []; // tracked at creation time — never re-derived from the capped feed

    function createEvent(title, startOffsetDays) {
        const date = isoDateAtOffset(startOffsetDays);
        return cy
            .makePrivateAdminAPICall(
                "POST",
                "/api/events/",
                {
                    Title: title,
                    Type: eventTypeId,
                    Desc: "",
                    Text: "",
                    Start: `${date}T09:00:00`,
                    End: `${date}T10:00:00`,
                    PinnedCalendars: [calendarId],
                },
                200,
            )
            .then((resp) => {
                eventIds.push(resp.body.Id);
                return resp.body.Id;
            });
    }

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
            { Name: `DefaultBounds-${stamp}`, ForegroundColor: "#ffffff", BackgroundColor: "#3788d8" },
            200,
        ).then((calResp) => {
            calendarId = calResp.body.Id;

            cy.makePrivateAdminAPICall("POST", `/api/calendars/${calendarId}/NewAccessToken`, null, 200).then(
                (tokenResp) => {
                    accessToken = tokenResp.body.AccessToken;
                },
            );
        });
    });

    after(() => {
        // Events must go before the calendar: the calendar API refuses to
        // delete a calendar that still has events pinned to it.
        eventIds.forEach((id) => {
            cy.makePrivateAdminAPICall("DELETE", `/api/events/${id}`, null, [200, 404]);
        });

        if (calendarId) {
            cy.makePrivateAdminAPICall("DELETE", `/api/calendars/${calendarId}`, null, 200);
        }

        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/system/config/bEnableExternalCalendarAPI",
            { value: "0" },
            200,
        );
    });

    describe("default date window", () => {
        const inWindowTitle = `DefaultWindow-InWindow-${stamp}`;
        const tooOldTitle = `DefaultWindow-TooOld-${stamp}`;
        const tooFarTitle = `DefaultWindow-TooFar-${stamp}`;

        before(() => {
            // Default window is [-90, +365] days from now (see
            // PublicCalendarMiddleware::DEFAULT_WINDOW_DAYS_BEFORE/AFTER).
            // These margins are comfortably outside/inside it.
            createEvent(inWindowTitle, 10);
            createEvent(tooOldTitle, -150);
            createEvent(tooFarTitle, 400);
        });

        it("a parameter-free request includes events inside the default window and excludes ones outside it", () => {
            cy.request({
                method: "GET",
                url: `/api/public/calendar/${accessToken}/events`,
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status).to.equal(200);
                const titles = resp.body.map((e) => e.Title);

                expect(titles, "event inside the default window must appear").to.include(inWindowTitle);
                expect(titles, "event older than the default window must be excluded").not.to.include(tooOldTitle);
                expect(titles, "event further out than the default window must be excluded").not.to.include(
                    tooFarTitle,
                );
            });
        });

        it("an explicit start/end still reaches events outside the default window", () => {
            cy.request({
                method: "GET",
                url: `/api/public/calendar/${accessToken}/events`,
                qs: { start: isoDateAtOffset(-200), end: isoDateAtOffset(500) },
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status).to.equal(200);
                const titles = resp.body.map((e) => e.Title);

                expect(titles, "explicit start reaches the too-old event").to.include(tooOldTitle);
                expect(titles, "explicit end reaches the too-far event").to.include(tooFarTitle);
            });
        });

        it("the ICS feed applies the same default window", () => {
            cy.request({
                method: "GET",
                url: `/api/public/calendar/${accessToken}/ics`,
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status).to.equal(200);
                expect(resp.body).to.include(inWindowTitle);
                expect(resp.body).not.to.include(tooOldTitle);
                expect(resp.body).not.to.include(tooFarTitle);
            });
        });
    });

    describe("default event cap", () => {
        // Matches PublicCalendarMiddleware::DEFAULT_MAX_EVENTS. One more than
        // this is seeded so a parameter-free request has something to cap.
        const DEFAULT_MAX_EVENTS = 500;
        const overCapTitlePrefix = `DefaultCap-${stamp}-`;

        before(() => {
            // All seeded on distinct days inside the default window, so only
            // the cap — not the window — determines what comes back.
            for (let i = 0; i < DEFAULT_MAX_EVENTS + 1; i++) {
                createEvent(`${overCapTitlePrefix}${i}`, i % 300);
            }
        });

        it("a parameter-free request is capped at the default maximum", () => {
            cy.request({
                method: "GET",
                url: `/api/public/calendar/${accessToken}/events`,
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status).to.equal(200);
                const mine = resp.body.filter((e) => e.Title.startsWith(overCapTitlePrefix));
                expect(mine.length, "default cap must bound the result").to.be.at.most(DEFAULT_MAX_EVENTS);
            });
        });

        it("an explicit max above the default still returns every event", () => {
            cy.request({
                method: "GET",
                url: `/api/public/calendar/${accessToken}/events`,
                qs: { max: DEFAULT_MAX_EVENTS + 50 },
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status).to.equal(200);
                const mine = resp.body.filter((e) => e.Title.startsWith(overCapTitlePrefix));
                expect(mine.length, "explicit max overrides the default cap").to.equal(DEFAULT_MAX_EVENTS + 1);
            });
        });

        it("the ICS feed is capped at the default maximum too", () => {
            cy.request({
                method: "GET",
                url: `/api/public/calendar/${accessToken}/ics`,
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status).to.equal(200);
                const veventCount = (resp.body.match(/BEGIN:VEVENT/g) || []).length;
                expect(veventCount, "default cap must bound the ICS feed").to.be.at.most(DEFAULT_MAX_EVENTS);
            });
        });
    });
});
