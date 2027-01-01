/// <reference types="cypress" />

/**
 * The move and resize confirmations must show the church's wall-clock time,
 * the same time the calendar grid shows (issue #14795).
 */
describe("Calendar move and resize confirmation", () => {
    before(() => cy.useChurchTimeZone());
    after(() => cy.useHostTimeZone());
    beforeEach(() => cy.setupStandardSession());

    const addEvent = (calendar, start, end) =>
        calendar.addEvent({
            title: "Late service",
            start,
            end,
            startEditable: true,
            durationEditable: true,
        });

    for (const { action, handler, format, expected } of [
        {
            action: "move",
            handler: "handleEventDrop",
            format: "m/d/Y g:i a",
            expected: [/06\/11\/2030 10:00 pm/, /06\/12\/2030 10:00 pm/],
        },
        {
            action: "resize",
            handler: "handleEventResize",
            format: "m/d/Y g:i a",
            expected: [/06\/11\/2030 11:00 pm/, /06\/12\/2030 11:00 pm/],
        },
        {
            action: "move on a 24 hour clock",
            handler: "handleEventDrop",
            format: "d/m/Y H:i",
            expected: [/11\/06\/2030 22:00/, /12\/06\/2030 22:00/],
        },
    ]) {
        it(`shows church time when confirming a ${action}`, () => {
            cy.visit("event/calendars");
            cy.get("#calendar [data-date]", { timeout: 20000 }).should("exist");

            cy.window().then((win) => {
                const calendar = win.CRM.fullcalendar;
                win.CRM.systemConfigs.sDateTimeFormatPhp = format;
                win.moveEventModal[handler]({
                    oldEvent: addEvent(calendar, "2030-06-11T22:00:00", "2030-06-11T23:00:00"),
                    event: addEvent(calendar, "2030-06-12T22:00:00", "2030-06-12T23:00:00"),
                    revert: () => {},
                });
            });

            for (const time of expected) {
                cy.get(".bootbox").contains(time).should("be.visible");
            }
        });
    }
});
