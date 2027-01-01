/// <reference types="cypress" />

describe("Event screens honor the configured date and time formats", () => {
    let eventId;
    let originalFormat;

    before(() => {
        cy.getSystemConfig("sDateTimeFormat").then((value) => {
            originalFormat = value;
        });
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/events",
            {
                Title: "Display format spec",
                Type: 1,
                Start: "2030-03-07T14:30:00",
                End: "2030-03-07T15:30:00",
                PinnedCalendars: [],
            },
            200,
        ).then(({ body }) => {
            eventId = body.eventId;
        });
    });

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        cy.restoreSystemConfig("sDateTimeFormat", originalFormat);
        cy.cleanupEvents([eventId]);
    });

    it("shows a day-first date and 24 hour clock on the event detail", () => {
        cy.setSystemConfig("sDateTimeFormat", "d/m/Y H:i");
        cy.visit(`/event/view/${eventId}`);
        cy.contains("dd", "07/03/2030 14:30").should("be.visible");
    });

    it("shows the 12 hour clock when the format uses g:i a", () => {
        cy.setSystemConfig("sDateTimeFormat", "m/d/Y g:i a");
        cy.visit(`/event/view/${eventId}`);
        cy.contains("dd", "03/07/2030 2:30 pm").should("be.visible");
    });
});
