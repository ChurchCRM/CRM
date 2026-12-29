/// <reference types="cypress" />

describe("API Event bulk delete", () => {
    const createdEventIds = [];

    const createEvent = (title) =>
        cy
            .makePrivateAdminAPICall(
                "POST",
                "/api/events",
                {
                    Title: title,
                    Type: 1,
                    Start: "2030-02-01T09:00:00",
                    End: "2030-02-01T10:00:00",
                    PinnedCalendars: [],
                },
                200,
            )
            .then((res) => {
                createdEventIds.push(res.body.eventId);
                return res.body.eventId;
            });

    after(() => {
        cy.cleanupEvents(createdEventIds);
    });

    it("rejects an empty selection", () => {
        cy.makePrivateAdminAPICall("POST", "/api/events/delete-preview", { ids: [] }, 400);
        cy.makePrivateAdminAPICall("POST", "/api/events/bulk-delete", { ids: [] }, 400);
    });

    it("rejects a selection that contains a non-integer id and deletes nothing", () => {
        createEvent("Bulk delete kept").then((id) => {
            const badSelections = [["abc", id], [true, id], ["12abc", id], [{ id: 1 }, id]];
            badSelections.forEach((ids) => {
                cy.makePrivateAdminAPICall("POST", "/api/events/delete-preview", { ids }, 400);
                cy.makePrivateAdminAPICall("POST", "/api/events/bulk-delete", { ids }, 400);
            });
            cy.makePrivateAdminAPICall("GET", `/api/events/${id}`, null, 200);

            cy.makePrivateAdminAPICall("POST", "/api/events/bulk-delete", { ids: [String(id)] }, 200).then((res) => {
                expect(res.body.deleted).to.equal(1);
            });
            cy.makePrivateAdminAPICall("GET", `/api/events/${id}`, null, 404);
        });
    });

    it("previews the impact, then deletes every selected event", () => {
        createEvent("Bulk delete A").then((a) => {
            createEvent("Bulk delete B").then((b) => {
                cy.makePrivateAdminAPICall("POST", "/api/events/delete-preview", { ids: [a, b] }, 200).then((res) => {
                    expect(res.body.events).to.have.length(2);
                    expect(res.body.refusedCount).to.equal(0);
                    expect(res.body.attendanceTotal).to.equal(0);
                });

                cy.makePrivateAdminAPICall("POST", "/api/events/bulk-delete", { ids: [a, b] }, 200).then((res) => {
                    expect(res.body.deleted).to.equal(2);
                });

                cy.makePrivateAdminAPICall("GET", `/api/events/${a}`, null, 404);
                cy.makePrivateAdminAPICall("GET", `/api/events/${b}`, null, 404);
            });
        });
    });
});
