/// <reference types="cypress" />

describe("API event place, room and link", () => {
    const prefix = "EventPlace12884 ";
    const eventIds = [];
    const placeIds = [];
    let calendarId;
    let token;

    const createPlace = (name, fields = {}) =>
        cy
            .makePrivateAdminAPICall("POST", "/api/locations", { Name: prefix + name, ...fields }, 201)
            .then(({ body }) => {
                placeIds.push(body.Id);
                return body;
            });

    const createEvent = (fields = {}, status = 200) =>
        cy
            .makePrivateAdminAPICall(
                "POST",
                "/api/events",
                {
                    Title: `${prefix}event`,
                    Type: 1,
                    Start: "2030-02-03T09:00:00",
                    End: "2030-02-03T10:00:00",
                    PinnedCalendars: calendarId ? [calendarId] : [],
                    ...fields,
                },
                status,
            )
            .then(({ body }) => {
                if (body.eventId) eventIds.push(body.eventId);
                return body.eventId;
            });

    const getEvent = (id) => cy.makePrivateAdminAPICall("GET", `/api/events/${id}`, null, 200).its("body");

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bEnableExternalCalendarAPI", { value: "1" }, 200);
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/calendars/",
            { Name: `${prefix}calendar`, ForegroundColor: "#ffffff", BackgroundColor: "#3788d8" },
            200,
        ).then(({ body }) => {
            calendarId = body.Id;
            cy.makePrivateAdminAPICall("POST", `/api/calendars/${calendarId}/NewAccessToken`, null, 200).then(
                (tokenResp) => {
                    token = tokenResp.body.AccessToken;
                },
            );
        });
    });

    after(() => {
        cy.cleanupEvents(eventIds);
        cy.wrap(placeIds).each((id) => cy.makePrivateAdminAPICall("DELETE", `/api/locations/${id}`, null, [204, 404]));
        cy.then(() => cy.makePrivateAdminAPICall("DELETE", `/api/calendars/${calendarId}`, null, 200));
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bEnableExternalCalendarAPI", { value: "0" }, 200);
    });

    it("lists active places by id and name only", () => {
        createPlace("Hall", { Address: "1 Main St" }).then((hall) => {
            createPlace("Closed").then((closed) => {
                cy.makePrivateAdminAPICall("PUT", `/api/locations/${closed.Id}`, { IsActive: false }, 200);
                cy.makePrivateAdminAPICall("GET", "/api/events/places", null, 200).then(({ body }) => {
                    expect(body.Places).to.deep.include({ Id: hall.Id, Name: hall.Name });
                    expect(body.Places.map(({ Id }) => Id)).not.to.include(closed.Id);
                    for (const place of body.Places) expect(place).to.have.all.keys("Id", "Name");
                });
            });
        });
    });

    it("saves the place, room and link and returns the label", () => {
        createPlace("Church").then((church) => {
            createEvent({ LocationId: church.Id, Room: " Fellowship Hall ", URL: "https://example.org/live" }).then(
                (id) => {
                    getEvent(id).should("include", {
                        LocationId: church.Id,
                        Room: "Fellowship Hall",
                        URL: "https://example.org/live",
                        PlaceName: church.Name,
                        PlaceLabel: `${church.Name} · Fellowship Hall`,
                    });
                    cy.makePrivateAdminAPICall("DELETE", `/api/locations/${church.Id}`, null, 409);
                    cy.makePrivateAdminAPICall("POST", `/api/events/${id}`, { LocationId: 2147483647 }, 400);
                    cy.makePrivateAdminAPICall("POST", `/api/events/${id}`, { LocationId: 0, Room: "", URL: "" }, 200);
                    getEvent(id).should("include", { LocationId: null, Room: null, URL: null, PlaceLabel: "" });
                },
            );
        });
    });

    it("refuses an unknown or inactive place, a long room and a bad link", () => {
        createPlace("Retired").then((retired) => {
            cy.makePrivateAdminAPICall("PUT", `/api/locations/${retired.Id}`, { IsActive: false }, 200);
            createEvent({ LocationId: retired.Id }, 400);
            createEvent({ LocationId: 2147483647 }, 400);
            createEvent({ LocationId: "abc" }, 400);
            createEvent({ Room: "r".repeat(101) }, 400);
            createEvent({ URL: "javascript:alert(1)" }, 400);
        });
    });

    it("keeps an inactive place the event already uses", () => {
        createPlace("Annex").then((annex) => {
            createEvent({ LocationId: annex.Id }).then((id) => {
                cy.makePrivateAdminAPICall("PUT", `/api/locations/${annex.Id}`, { IsActive: false }, 200);
                cy.makePrivateAdminAPICall(
                    "POST",
                    `/api/events/${id}`,
                    { Title: `${prefix}renamed`, LocationId: annex.Id, Room: "Room 2" },
                    200,
                );
                getEvent(id).should("include", { LocationId: annex.Id, Room: "Room 2" });
            });
        });
    });

    it("puts the place on public feeds and hides a place that hides its address", () => {
        createPlace("Visible", { Address: "10 Oak St", City: "Salem" }).then((visible) => {
            createPlace("Private", { Address: "5 Elm St", ShowAddress: false }).then((hidden) => {
                createEvent({
                    Title: `${prefix}visible`,
                    LocationId: visible.Id,
                    Room: "Gym",
                    URL: "https://example.org/private-meeting",
                });
                createEvent({ Title: `${prefix}hidden`, LocationId: hidden.Id, Room: "Den" });
                cy.request(`/api/public/calendar/${token}/events?start=2030-01-01&end=2030-12-31`).then(({ body }) => {
                    const byTitle = Object.fromEntries(body.map((event) => [event.Title, event]));
                    expect(byTitle[`${prefix}visible`].Location).to.eq(`${visible.Name} · Gym, 10 Oak St, Salem`);
                    expect(byTitle[`${prefix}hidden`].Location).to.eq("Contact the leader for more info");
                    expect(byTitle[`${prefix}hidden`]).not.to.have.any.keys("PlaceName", "PlaceLabel", "Room");
                    expect(byTitle[`${prefix}visible`]).not.to.have.any.keys("URL");
                });
                cy.request(`/api/public/calendar/${token}/fullcalendar?start=2030-01-01&end=2030-12-31`)
                    .its("body")
                    .then((events) => {
                        const visibleEvent = events.find((event) => event.title === `${prefix}visible`);
                        expect(visibleEvent.extendedProps.location).to.eq(`${visible.Name} · Gym, 10 Oak St, Salem`);
                        expect(JSON.stringify(events)).not.to.include("private-meeting");
                    });
                cy.request(`/api/public/calendar/${token}/ics?start=2030-01-01&end=2030-12-31`).its("body").then((ics) => {
                    expect(ics).to.include(`LOCATION:${prefix}Visible · Gym\\, 10 Oak St\\, Salem`);
                    expect(ics).to.include("LOCATION:Contact the leader for more info");
                    expect(ics).not.to.include("5 Elm St");
                    expect(ics).not.to.include("private-meeting");
                });
            });
        });
    });
});
