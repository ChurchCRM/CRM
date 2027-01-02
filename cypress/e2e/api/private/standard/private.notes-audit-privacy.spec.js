/// <reference types="cypress" />

// Issue #10681 & #13010: text-only updates must not disclose private notes;
// system timeline/audit events live in timeline_event and are never exposed
// or mutable through notes CRUD.
describe("Notes privacy and audit immutability", () => {
    it("keeps an author's private note private on text-only update", () => {
        cy.makePrivateAdminAPICall("POST", "/api/person/2/note",
            { text: "<p>Private record to protect</p>", private: true }, 201)
            .then(({ body }) => {
                const id = body.note.id;
                cy.makePrivateAdminAPICall("PUT", `/api/note/${id}`,
                    { text: "<p>Updated but still private</p>" }, 200)
                    .then(({ body: updated }) => {
                        expect(updated.note.private).to.equal(true);
                        expect(updated.note.text).to.include("Updated but still private");
                    });
                // A different non-admin author cannot read that note.
                cy.makePrivateUserAPICall("GET", `/api/note/${id}`, null, 404);
                // Explicit false is still the supported intentional declassification.
                cy.makePrivateAdminAPICall("PUT", `/api/note/${id}`,
                    { text: "<p>Intentionally public</p>", private: false }, 200)
                    .then(({ body: updated }) => expect(updated.note.private).to.equal(false));
                cy.makePrivateUserAPICall("GET", `/api/note/${id}`, null, 200);
                cy.makePrivateAdminAPICall("DELETE", `/api/note/${id}`, null, 200);
            });
    });

    it("keeps system timeline audit events out of notes CRUD endpoints", () => {
        // Seeded family 1 has a 'create' event in timeline_event, not note_nte.
        cy.makePrivateAdminAPICall("GET", "/api/timeline/family/1", null, 200).then(({ body }) => {
            const createEvent = body.timeline.find((item) => item.type === "create");
            expect(createEvent, "seeded create event on timeline").to.exist;
            expect(createEvent.id).to.match(/^event-\d+$/);
            const numericId = createEvent.id.replace("event-", "");
            cy.makePrivateAdminAPICall("GET", `/api/note/${numericId}`, null, 404);
            cy.makePrivateAdminAPICall("PUT", `/api/note/${numericId}`,
                { text: "<p>Do not rewrite historical audit evidence</p>", private: false }, 404);
            cy.makePrivateAdminAPICall("DELETE", `/api/note/${numericId}`, null, 404);
        });
        cy.makePrivateAdminAPICall("GET", "/api/family/1/notes", null, 200).then(({ body }) => {
            expect(body.notes.filter((note) => note.type !== "note")).to.have.length(0);
        });
    });
});
