describe("GET /api/calendars/{id}/events", () => {
    const calendarIds = [];
    const eventIds = [];

    const createCalendar = (Name) =>
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/calendars",
            { Name, ForegroundColor: "#ffffff", BackgroundColor: "#123456" },
            200,
        )
            .its("body.Id")
            .then((id) => {
                calendarIds.push(id);
            });

    const createEvent = (Title, Start, End, calendarId) =>
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/events/",
            { Title, Type: 1, Start, End, PinnedCalendars: [calendarId] },
            200,
        )
            .its("body.eventId")
            .then((id) => {
                eventIds.push(id);
            });

    before(() => {
        createCalendar("Events feed calendar");
        createCalendar("Other events feed calendar");
        cy.then(() => {
            const [calendar, otherCalendar] = calendarIds;
            createEvent("Over before the range", "2030-06-09T09:00:00", "2030-06-09T10:00:00", calendar);
            createEvent("Running at the start", "2030-06-09T23:00:00", "2030-06-10T01:00:00", calendar);
            createEvent("On the last day", "2030-06-11T09:00:00", "2030-06-11T10:00:00", calendar);
            createEvent("On the end date", "2030-06-12T09:00:00", "2030-06-12T10:00:00", calendar);
            createEvent("On another calendar", "2030-06-11T09:00:00", "2030-06-11T10:00:00", otherCalendar);
        });
    });

    after(() => {
        cy.cleanupEvents(eventIds);
        for (const id of calendarIds) {
            cy.makePrivateAdminAPICall("DELETE", `/api/calendars/${id}`, null, 200);
        }
    });

    const cases = [
        ["returns events overlapping the range, excluding the end date", "?start=2030-06-10&end=2030-06-12", [1, 2]],
        ["returns one day's events", "?start=2030-06-11&end=2030-06-12", [2]],
        ["applies a start bound on its own", "?start=2030-06-10", [1, 2, 3]],
        ["applies an end bound on its own", "?end=2030-06-12", [0, 1, 2]],
        ["returns all events on the selected calendar with neither bound", "", [0, 1, 2, 3]],
        ["returns an empty array when no events match", "?start=2030-06-13", []],
    ];

    for (const [description, query, matches] of cases) {
        it(description, () => {
            cy.makePrivateUserAPICall("GET", `/api/calendars/${calendarIds[0]}/events${query}`, null, 200)
                .then(({ body }) => {
                    expect(body).to.be.an("array");
                    expect(body.map((event) => event.Id)).to.have.members(matches.map((index) => eventIds[index]));
                });
        });
    }

    it("rejects malformed date bounds with HTTP 400", () => {
        cy.makePrivateUserAPICall("GET", `/api/calendars/${calendarIds[0]}/events?start=2030-02-30`, null, 400);
        cy.makePrivateUserAPICall("GET", `/api/calendars/${calendarIds[0]}/events?end%5B%5D=2030-06-12`, null, 400);
    });
});
