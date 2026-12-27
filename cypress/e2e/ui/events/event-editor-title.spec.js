describe("Admin edits an event with quotation marks in its title", () => {
    const title = `Choir "Spring" Concert ${Date.now()}`;
    let eventId;

    before(() => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/events",
            {
                Title: title,
                Type: 1,
                PinnedCalendars: [],
                Start: "2030-01-15T19:00:00",
                End: "2030-01-15T20:00:00",
            },
            200,
        ).then(({ body }) => {
            eventId = body.eventId;
        });
    });

    after(() => {
        cy.cleanupEvents([eventId]);
    });

    it("keeps the full stored title in the title input's value attribute", () => {
        cy.setupAdminSession();
        cy.visit(`/event/editor/${eventId}`);

        cy.get("#event-title-input").should(($input) => {
            expect($input).to.have.attr("value", title);
            expect($input).to.have.value(title);
        });
    });
});
