/// <reference types="cypress" />
import { ALL_EVENTS } from "../../../support/event-list";

/**
 * On paper the List layout stays white, and the Grid layout keeps the calendar colour.
 * https://github.com/ChurchCRM/CRM/issues/14458
 */
const MONTH = "2031-05";
const TITLE = "PRINTTINT Event";
const WHITE = "rgb(255, 255, 255)";
const TRANSPARENT = "rgba(0, 0, 0, 0)";

// Cypress cannot emulate print media itself, so ask the Chromium browser to.
const setMedia = (media) =>
    cy.wrap(null).then(() =>
        Cypress.automation("remote:debugger:protocol", {
            command: "Emulation.setEmulatedMedia",
            params: { media },
        }),
    );

const openPrintView = (view) => {
    cy.visit(`event/calendars/print?month=${MONTH}&calendars=user-1&view=${view}`);
    cy.get('#calendarPrintSheet[data-loaded="true"]', { timeout: 20000 }).should("exist");
};

const eventChip = () => cy.contains("#calendarPrintGrid .calendar-print-chip", TITLE);

describe("Calendar print colours by layout", () => {
    before(() => {
        cy.rememberTestEnv(["admin.api.key"]);
        cy.makePrivateAdminAPICall("POST", "/api/events", {
            Title: TITLE,
            Type: 1,
            Start: `${MONTH}-14T10:00:00`,
            End: `${MONTH}-14T11:00:00`,
            PinnedCalendars: [1],
        });
    });

    beforeEach(() => cy.setupAdminSession());

    afterEach(() => setMedia(""));

    after(() => {
        cy.makePrivateAdminAPICall("GET", ALL_EVENTS, null, 200).then(({ body }) => {
            cy.cleanupEvents(body.Events.filter((event) => event.Title === TITLE).map((event) => event.Id));
        });
    });

    it("prints List rows on a white background", () => {
        openPrintView("list");
        setMedia("print");
        eventChip().should("have.css", "background-color", WHITE);
    });

    it("keeps the calendar colour in the printed Grid", () => {
        openPrintView("grid");
        setMedia("print");
        eventChip()
            .should("have.css", "background-color")
            .and((color) => {
                expect(color).not.to.eq(WHITE);
                expect(color).not.to.eq(TRANSPARENT);
            });
    });
});
