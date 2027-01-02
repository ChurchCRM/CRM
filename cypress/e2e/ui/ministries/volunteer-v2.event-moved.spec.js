/// <reference types="cypress" />
import { ALL_EVENTS } from "../../../support/event-list";

/**
 * Volunteer v2 — a volunteer is asked again when the event they serve moves (#14786).
 * Moving the event's day or time sends the assignment message again, sets the answer
 * back to "Needs an answer" and lets the reminder follow the new day.
 */

const VOLUNTEER_URL = "/api/ministries";
const PREFIX = "UI14786";
const MINISTRY_NAME = `${PREFIX} Greeters`;
const EVENT_TITLE = `${PREFIX} Greeting Service`;
const VOLUNTEER_ID = 8;

let ministryId = 0;
let teamId = 0;
let positionId = 0;
let eventId = 0;
let occurrenceId = 0;
let assignmentId = 0;

function isoDate(offsetDays) {
    const d = new Date();
    d.setHours(12, 0, 0, 0);
    d.setDate(d.getDate() + offsetDays);
    const pad = (n) => String(n).padStart(2, "0");
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

function api(method, url, body, expected = 200) {
    return cy.makePrivateAdminAPICall(method, url, body, expected);
}

function assignment() {
    return api("GET", `${VOLUNTEER_URL}/assignments/${assignmentId}`).its("body");
}

function removeFixtures() {
    api("GET", ALL_EVENTS).then(({ body }) => {
        for (const event of body.Events.filter((e) => e.Title === EVENT_TITLE)) {
            api("DELETE", `/api/events/${event.Id}`, null, [200, 404]);
        }
    });
    api("GET", `${VOLUNTEER_URL}/ministries`).then((resp) => {
        for (const ministry of resp.body.ministries.filter((m) => m.name === MINISTRY_NAME)) {
            api("POST", `${VOLUNTEER_URL}/ministries/${ministry.id}`, { active: false }, [200, 404]);
            api("DELETE", `${VOLUNTEER_URL}/ministries/${ministry.id}`, null, [200, 404, 409]);
        }
    });
}

before(() => {
    cy.rememberTestEnv(["admin.username", "admin.password"]);
    cy.useChurchTimeZone();
});

after(() => {
    cy.useHostTimeZone();
});

describe("Volunteer v2 — an event move asks the volunteer again (#14786)", () => {
    before(() => {
        removeFixtures();
        api("POST", `${VOLUNTEER_URL}/ministries`, { name: MINISTRY_NAME, description: "" }, 201).then((resp) => {
            ministryId = resp.body.ministry.id;
        });
        cy.then(() => {
            api("GET", `${VOLUNTEER_URL}/ministries/${ministryId}/teams`).then((resp) => {
                teamId = resp.body.teams[0].id;
                api("POST", `${VOLUNTEER_URL}/ministries/${ministryId}/positions`, { name: `${PREFIX} Greeter`, teamId, order: 1 }, 201).then(
                    (created) => {
                        positionId = created.body.position.id;
                    },
                );
            });
        });
        cy.then(() => {
            api("POST", `${VOLUNTEER_URL}/ministries/${ministryId}/pool/${VOLUNTEER_ID}`, null, [200, 201]);
            api("POST", `${VOLUNTEER_URL}/positions/${positionId}/qualifications`, { personId: VOLUNTEER_ID, notes: "" }, [200, 201]);
            api("POST", "/api/events", {
                Title: EVENT_TITLE,
                Type: 1,
                Start: `${isoDate(5)}T10:00:00`,
                End: `${isoDate(5)}T11:00:00`,
                PinnedCalendars: [],
            });
            api("GET", ALL_EVENTS).then(({ body }) => {
                eventId = body.Events.find((event) => event.Title === EVENT_TITLE).Id;
            });
        });
        cy.then(() => {
            api(
                "POST",
                `${VOLUNTEER_URL}/ministries/${ministryId}/staffed-events`,
                { eventId, teamId, requirements: [{ positionId, minCount: 1, maxCount: 1 }] },
                201,
            ).then((resp) => {
                occurrenceId = resp.body.occurrence.id;
            });
        });
        cy.then(() => {
            api(
                "POST",
                `${VOLUNTEER_URL}/occurrences/${occurrenceId}/assignments`,
                { positionId, personId: VOLUNTEER_ID, accepted: true },
                201,
            ).then((resp) => {
                assignmentId = resp.body.assignment.id;
            });
        });
    });

    after(() => {
        removeFixtures();
    });

    it("sets a volunteer who said yes back to Needs an answer and queues the message again when the day changes", () => {
        assignment().its("assignment.status").should("eq", "accepted");

        api("POST", `/api/events/${eventId}/time`, { startTime: `${isoDate(7)} 10:00:00`, endTime: `${isoDate(7)} 11:00:00` });

        assignment().then((body) => {
            expect(body.assignment.status).to.eq("pending");
            const messages = body.notifications.filter((n) => n.type === "assignment");
            expect(messages).to.have.length(1);
            expect(messages[0].status).to.eq("pending");
        });
    });

    it("asks again when only the time changes", () => {
        api("POST", `${VOLUNTEER_URL}/assignments/${assignmentId}/status`, { status: "accepted" });
        assignment().its("assignment.status").should("eq", "accepted");

        api("POST", `/api/events/${eventId}/time`, { startTime: `${isoDate(7)} 14:00:00`, endTime: `${isoDate(7)} 15:00:00` });

        assignment().its("assignment.status").should("eq", "pending");
    });
});
