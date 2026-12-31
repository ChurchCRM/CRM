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
            format: "MM/DD/YYYY h:mm a",
            expected: [/6\/11\/2030, 10:00\sPM/, /6\/12\/2030, 10:00\sPM/],
        },
        {
            action: "resize",
            handler: "handleEventResize",
            format: "MM/DD/YYYY h:mm a",
            expected: [/6\/11\/2030, 11:00\sPM/, /6\/12\/2030, 11:00\sPM/],
        },
        {
            action: "move on a 24 hour clock",
            handler: "handleEventDrop",
            format: "DD/MM/YYYY HH:mm",
            expected: [/6\/11\/2030, 22:00/, /6\/12\/2030, 22:00/],
        },
    ]) {
        it(`shows church time when confirming a ${action}`, () => {
            cy.visit("event/calendars");
            cy.get("#calendar [data-date]", { timeout: 20000 }).should("exist");

            cy.window().then((win) => {
                const calendar = win.CRM.fullcalendar;
                win.CRM.systemConfigs.sDateTimeFormat = format;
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
