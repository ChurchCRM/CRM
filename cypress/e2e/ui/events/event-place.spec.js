/// <reference types="cypress" />

describe("Event editor place and room", () => {
    const placeName = `EventPlaceUi12884 ${Date.now()}`;
    let placeId;
    let eventId;

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/locations", { Name: placeName }, 201).then(({ body }) => {
            placeId = body.Id;
        });
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/events",
            {
                Title: "Event place UI spec",
                Type: 1,
                Start: "2030-03-03T09:00:00",
                End: "2030-03-03T10:00:00",
                PinnedCalendars: [],
            },
            200,
        ).then(({ body }) => {
            eventId = body.eventId;
        });
    });

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        cy.cleanupEvents([eventId]);
        cy.then(() => cy.makePrivateAdminAPICall("DELETE", `/api/locations/${placeId}`, null, [204, 404]));
    });

    it("saves a place, room and link from the editor", () => {
        cy.intercept("POST", `**/api/events/${eventId}`).as("saveEvent");
        cy.visit(`/event/editor/${eventId}`);
        cy.get("#eventPlaceSelect").find(`option[value="${placeId}"]`).should("exist");
        cy.get("#eventPlaceSelect").select(String(placeId));
        cy.get("#eventRoomInput").type("Fellowship Hall");
        cy.get("#eventUrlInput").type("https://example.org/live");
        cy.get("#event-editor-save").click();
        cy.wait("@saveEvent").then(({ request, response }) => {
            expect(response.statusCode).to.eq(200);
            expect(request.body).to.include({
                LocationId: placeId,
                Room: "Fellowship Hall",
                URL: "https://example.org/live",
            });
        });

        cy.visit(`/event/editor/${eventId}`);
        cy.get("#eventPlaceSelect").should("have.value", String(placeId));
        cy.get("#eventRoomInput").should("have.value", "Fellowship Hall");
        cy.get("#eventUrlInput").should("have.value", "https://example.org/live");
    });

    it("offers the place on the repeat editor", () => {
        cy.visit("/event/repeat-editor/1");
        cy.get("#LocationId").find("option").contains(placeName).should("exist");
        cy.get("#Room").should("have.attr", "maxlength", "100");
    });
});
