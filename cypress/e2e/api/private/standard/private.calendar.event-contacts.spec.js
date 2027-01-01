/// <reference types="cypress" />

/**
 * API tests for an event's primary / secondary contact endpoints.
 *
 * Regression coverage for issue #9721: the `PrimaryContact` foreign key in
 * orm/schema.xml referenced `event_type` instead of `primary_contact_person_id`,
 * so Propel generated `getPersonRelatedByType()` and
 * `GET /api/events/{id}/primarycontact` returned HTTP 500
 * ("Call to undefined method: getPersonRelatedByPrimaryContactPersonId.").
 *
 * Seed data: event 3 ("Summer Camp") has primary contact per_ID 1 and
 * secondary contact per_ID 2. Events 1 and 2 have neither.
 */
import { assignEventContacts } from "../../../../support/event-reference-fixtures";

describe("API Private Calendar Event Contacts", () => {
    let eventId;
    let personId;

    after(() => {
        if (eventId) cy.cleanupEvents([eventId]);
        if (personId) cy.cleanupPeople([personId]);
    });

    it("clears both optional references when their contact is deleted", () => {
        cy.setupAdminApiSession();
        cy.createPersonWithBirthday({ name: "EventContact", lastName: "FK13867" }).then((id) => { personId = id; });
        cy.makePrivateAdminAPICall("POST", "/api/events", {
            Title: "Contact FK13867", Type: 1, Start: "2030-02-03T09:00:00", End: "2030-02-03T10:00:00", PinnedCalendars: [],
        }, 200).then(({ body }) => {
            eventId = body.eventId;
            assignEventContacts(eventId, personId);
            cy.makePrivateAdminAPICall("GET", `/api/events/${eventId}/primarycontact`, null, 200).its("body.Id").should("eq", personId);
            cy.makePrivateAdminAPICall("POST", `/api/events/${eventId}/checkin`, { personId }, 200);
            cy.makePrivateAdminAPICall("DELETE", `/api/person/${personId}`, null, 403);
            cy.makePrivateAdminAPICall("GET", `/api/events/${eventId}/primarycontact`, null, 200).its("body.Id").should("eq", personId);
            cy.makePrivateAdminAPICall("DELETE", `/api/events/${eventId}/attendance/${personId}`, null, 200);
            cy.makePrivateAdminAPICall("DELETE", `/api/person/${personId}`, null, 200);
            cy.makePrivateAdminAPICall("GET", `/api/events/${eventId}`, null, 200).its("body").should("include", { PrimaryContactPersonId: null, SecondaryContactPersonId: null });
            cy.makePrivateAdminAPICall("GET", `/api/events/${eventId}/primarycontact`, null, 404);
            cy.makePrivateAdminAPICall("GET", `/api/events/${eventId}/secondarycontact`, null, 404);
            cy.then(() => { personId = null; });
        });
    });

    it("creates an event when PinnedCalendars is omitted or null", () => {
        const createdIds = [];
        cy.setupAdminApiSession();
        for (const [label, extra] of [
            ["omitted", {}],
            ["null", { PinnedCalendars: null }],
        ]) {
            cy.makePrivateAdminAPICall("POST", "/api/events", {
                Title: `No pinned calendars (${label}) FK13867`, Type: 1, Start: "2030-02-05T09:00:00", End: "2030-02-05T10:00:00", ...extra,
            }, 200).then(({ body }) => {
                expect(body.success).to.eq(true);
                createdIds.push(body.eventId);
                cy.makePrivateAdminAPICall("GET", `/api/events/${body.eventId}`, null, 200)
                    .its("body.PinnedCalendars").should("deep.eq", []);
            });
        }
        cy.then(() => cy.cleanupEvents(createdIds));
    });

    const EVENT_WITH_CONTACTS = 3;
    const EVENT_WITHOUT_CONTACTS = 1;

    describe("Event contact birth years", () => {
        let privacyEventId;

        before(() => {
            cy.makePrivateAdminAPICall("POST", "/api/events", {
                Title: "Event contact birth year privacy", Type: 1, Start: "2030-02-04T09:00:00", End: "2030-02-04T10:00:00", PinnedCalendars: [],
            }, 200).then(({ body }) => {
                privacyEventId = body.eventId;
                assignEventContacts(privacyEventId, 105);
            });
        });

        after(() => {
            if (privacyEventId) cy.cleanupEvents([privacyEventId]);
        });

        it("matches the person API for both contact lookups", () => {
            for (const [request, birthYear] of [
                [cy.makePrivateNoPermAPICall, null],
                [cy.makePrivateEditRecordsAPICall, 1985],
            ]) {
                for (const contact of ["primarycontact", "secondarycontact"]) {
                    request("GET", `/api/events/${privacyEventId}/${contact}`, null, 200).its("body").should("include", {
                        Id: 105, BirthMonth: 3, BirthDay: 30, BirthYear: birthYear,
                    });
                }
                request("GET", "/api/person/105", null, 200).its("body.BirthYear").should("eq", birthYear);
            }
        });
    });

    describe("GET /api/events/{id}/primarycontact", () => {
        it("Returns 200 with the person JSON when a primary contact is set", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/events/${EVENT_WITH_CONTACTS}/primarycontact`,
                null,
                200,
            ).then((response) => {
                expect(response.body).to.exist;
                expect(response.body).to.have.property("Id", 1);
                expect(response.body).to.have.property("FirstName", "Church");
                expect(response.body).to.have.property("LastName", "Admin");
            });
        });

        it("Returns 404 when no primary contact is set", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/events/${EVENT_WITHOUT_CONTACTS}/primarycontact`,
                null,
                404,
            ).then((response) => {
                // Guards against the #9721 regression: a wrong foreign key
                // surfaced as a 500 "undefined method" instead of a clean 404.
                expect(JSON.stringify(response.body)).to.not.contain(
                    "undefined method",
                );
            });
        });

        it("Returns 401 when not authenticated", () => {
            cy.apiRequest({
                method: "GET",
                url: `/api/events/${EVENT_WITH_CONTACTS}/primarycontact`,
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.eq(401);
            });
        });
    });

    describe("GET /api/events/{id}/secondarycontact", () => {
        it("Returns 200 with the person JSON when a secondary contact is set", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/events/${EVENT_WITH_CONTACTS}/secondarycontact`,
                null,
                200,
            ).then((response) => {
                expect(response.body).to.exist;
                expect(response.body).to.have.property("Id", 2);
                expect(response.body).to.have.property("FirstName", "Mathew");
                expect(response.body).to.have.property("LastName", "Campbell");
            });
        });

        it("Returns 404 when no secondary contact is set", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/events/${EVENT_WITHOUT_CONTACTS}/secondarycontact`,
                null,
                404,
            ).then((response) => {
                expect(JSON.stringify(response.body)).to.not.contain(
                    "undefined method",
                );
            });
        });

        it("Returns 401 when not authenticated", () => {
            cy.apiRequest({
                method: "GET",
                url: `/api/events/${EVENT_WITH_CONTACTS}/secondarycontact`,
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.eq(401);
            });
        });
    });
});
