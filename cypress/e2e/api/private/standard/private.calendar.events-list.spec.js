/// <reference types="cypress" />

// GET /api/events lists the events that overlap a date window, so the answer stays
// bounded as a church's calendar grows (#14030).
const prefix = "EventsList14030 ";

const isoDay = (offsetDays) => {
    const date = new Date();
    date.setDate(date.getDate() + offsetDays);
    return date.toISOString().slice(0, 10);
};

describe("API event list window (#14030)", () => {
    const eventIds = [];
    const days = { soon: isoDay(10), farFuture: isoDay(365 * 3), farPast: isoDay(-365 * 3) };

    const createEvent = (key) =>
        cy
            .makePrivateAdminAPICall(
                "POST",
                "/api/events",
                {
                    Title: `${prefix}${key}`,
                    Type: 1,
                    Start: `${days[key]}T10:00:00`,
                    End: `${days[key]}T11:00:00`,
                    PinnedCalendars: [],
                },
                200,
            )
            .then(({ body }) => {
                eventIds.push(body.eventId);
            });

    const list = (query = "") =>
        cy.makePrivateAdminAPICall("GET", `/api/events${query}`, null, 200).then(({ body }) => body.Events.map((event) => event.Title));

    before(() => {
        Object.keys(days).forEach(createEvent);
    });

    after(() => {
        cy.cleanupEvents(eventIds);
    });

    it("lists the 12 months either side of today by default", () => {
        list().then((titles) => {
            expect(titles).to.include(`${prefix}soon`);
            expect(titles).not.to.include(`${prefix}farFuture`);
            expect(titles).not.to.include(`${prefix}farPast`);
        });
    });

    it("lists a distant event when start and end ask for it", () => {
        list(`?start=${isoDay(-365 * 3 - 5)}&end=${isoDay(-365 * 3 + 5)}`).then((titles) => {
            expect(titles).to.include(`${prefix}farPast`);
            expect(titles).not.to.include(`${prefix}soon`);
        });
    });

    it("includes the end day", () => {
        list(`?start=${days.soon}&end=${days.soon}`).then((titles) => {
            expect(titles).to.include(`${prefix}soon`);
        });
    });

    it("bounds the window to 12 months from a lone start or end", () => {
        list(`?start=${days.farFuture}`).then((titles) => {
            expect(titles).to.include(`${prefix}farFuture`);
            expect(titles).not.to.include(`${prefix}soon`);
        });
        list(`?end=${days.farPast}`).then((titles) => {
            expect(titles).to.include(`${prefix}farPast`);
            expect(titles).not.to.include(`${prefix}soon`);
        });
    });

    it("keeps the groups and pinned calendars on every event", () => {
        cy.makePrivateAdminAPICall("GET", "/api/events", null, 200).then(({ body }) => {
            expect(body.Events).not.to.be.empty;
            body.Events.forEach((event) => {
                expect(event.Groups, `groups of event ${event.Id}`).to.be.an("array");
                expect(event.PinnedCalendars, `calendars of event ${event.Id}`).to.be.an("array");
            });
        });
    });

    ["abc", "2026-13-01", "2026-02-30", "2026-1-5"].forEach((bad) => {
        it(`refuses start=${bad}`, () => {
            cy.makePrivateAdminAPICall("GET", `/api/events?start=${bad}`, null, 400);
        });
    });

    it("refuses an end before the start", () => {
        cy.makePrivateAdminAPICall("GET", "/api/events?start=2026-12-31&end=2026-01-01", null, 400);
    });
});