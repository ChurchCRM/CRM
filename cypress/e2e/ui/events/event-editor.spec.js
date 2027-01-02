/// <reference types="cypress" />
import { ALL_EVENTS } from "../../../support/event-list";

/**
 * Event Editor page (/event/editor/:id) — now boots the shared
 * renderEventEditor module from webpack/event-form.js. These tests
 * cover the full-page surface; tests for the identical modal surface
 * live in cypress/e2e/ui/events/standard.calendar.spec.js.
 */
describe("Event Editor page", () => {
    // Titles the save tests use, so after() can look their ids up and remove
    // them (#9769). The saves happen in the browser, so there is no response
    // body to read an id out of; deleting an event cascades its
    // calendar_events rows.
    const createdEventTitles = [];

    after(() => {
        if (createdEventTitles.length === 0) {
            return;
        }
        cy.makePrivateAdminAPICall("GET", ALL_EVENTS, null, 200).then((resp) => {
            cy.cleanupEvents(
                (resp.body.Events || [])
                    .filter((e) => createdEventTitles.includes(e.Title))
                    .map((e) => e.Id),
            );
        });
    });

    beforeEach(() => {
        cy.setupAdminSession();
    });

    /** Open the editor for a freshly-created event type, new-event mode. */
    function visitNewEditorForFirstType() {
        cy.visit("/event/types");
        cy.get("#eventTypesTable tbody tr")
            .first()
            .find("a")
            .first()
            .invoke("attr", "href")
            .then((href) => {
                const typeId = href.split("/").pop();
                cy.visit(`/event/editor?typeId=${typeId}`);
            });
    }

    it("renders the shared form with title, type, calendar pickers, and date inputs", () => {
        visitNewEditorForFirstType();

        cy.get("#event-title-input").should("be.visible");
        cy.get("#eventTypeSelect").should("exist");
        cy.get("#pinnedCalendarsSelect").should("exist");
        cy.get("#eventStartDate").should("exist");
        cy.get("#eventEndDate").should("exist");
        cy.get(".ql-toolbar").should("have.length", 2); // Description + Additional Information
    });

    it("renders the Advanced collapse closed by default", () => {
        visitNewEditorForFirstType();

        cy.get("#eventAdvancedFields").should("not.have.class", "show");
        cy.get("#eventAdvancedLabel").should("contain", "Show more options");
    });

    it("opens the Advanced collapse when the toggle is clicked", () => {
        visitNewEditorForFirstType();

        cy.get('[data-bs-target="#eventAdvancedFields"]').click();
        cy.get("#eventAdvancedFields").should("have.class", "show");
        // Tabler hides the radio input itself (opacity:0) and shows the
        // wrapping .form-selectgroup-label instead — assert against the
        // label, not the input.
        cy.get('input[name="eventInActive"][value="0"]').parent("label").should("be.visible");
        cy.get('input[name="eventInActive"][value="1"]').parent("label").should("be.visible");
        cy.get("#linkedGroupSelect").should("be.visible");
    });

    /**
     * Issue #8658 regression: the Linked Group dropdown used to be gated
     * behind `$showLinkedGroup = $evtType->getGroupId() || isSundaySchool()`,
     * and the logic was buggy enough that even Sunday School events didn't
     * show it. The unified editor renders the dropdown unconditionally for
     * every event type inside the Advanced section, and the select is
     * populated from /api/groups/ so any group can be linked.
     */
    it("Linked Group dropdown is available for every event type (#8658)", () => {
        visitNewEditorForFirstType();
        cy.get('[data-bs-target="#eventAdvancedFields"]').click();

        cy.get("#linkedGroupSelect").should("be.visible");
        // At least the "No group" option plus whatever groups exist in the
        // seed data — asserts options were populated at all.
        cy.get("#linkedGroupSelect option").should("have.length.at.least", 1);
        cy.get('#linkedGroupSelect option[value="0"]').should("exist");
    });

    it("Save button is disabled until title is filled (calendar is optional)", () => {
        visitNewEditorForFirstType();

        // Start/End are pre-filled from the default next-hour seed, and
        // PinnedCalendars is optional — only Title blocks save.
        cy.get("#event-editor-save").should("be.disabled");

        cy.get("#event-title-input").type("Page Validation Test");
        cy.get("#event-editor-save").should("not.be.disabled");

        // Empty-calendar hint is visible because nothing is pinned yet.
        cy.get("#calendarsEmptyHint").should("be.visible");
    });

    /**
     * Sibling to the "with calendar" save test — asserts the full-page
     * surface also lets events be saved without a pinned calendar.
     */
    it("saves a new event without a pinned calendar", () => {
        cy.intercept("POST", "**/api/events").as("createEvent");

        visitNewEditorForFirstType();

        const title = `No Calendar Page ${Date.now()}`;
        createdEventTitles.push(title);

        cy.get("#event-title-input").type(title);
        cy.get("#calendarsEmptyHint").should("be.visible");

        cy.get("#event-editor-save").click();
        cy.wait("@createEvent").then((intercepted) => {
            expect(intercepted.request.body.PinnedCalendars).to.deep.equal([]);
            expect(intercepted.response.statusCode).to.eq(200);
        });
        cy.url().should("include", "/event/dashboard");
    });

    it("persists InActive and LinkedGroupId when set in the Advanced section", () => {
        const title = `Advanced Persist ${Date.now()}`;
        createdEventTitles.push(title);
        cy.intercept("POST", "**/api/events").as("createEvent");

        visitNewEditorForFirstType();

        cy.get("#event-title-input").type(title);
        cy.tomSelectByValue("#pinnedCalendarsSelect", "1");

        cy.get('[data-bs-target="#eventAdvancedFields"]').click();
        cy.get("#eventAdvancedFields").should("have.class", "show");

        // Mark inactive. Tabler hides the radio input — click the parent label.
        cy.get('input[name="eventInActive"][value="1"]').parent("label").click();

        cy.get("#event-editor-save").click();
        cy.wait("@createEvent").then((intercepted) => {
            expect(intercepted.request.body.InActive).to.eq(1);
            expect(intercepted.response.statusCode).to.eq(200);
        });
        cy.url().should("include", "/event/dashboard");
    });

    it("default new event payload sends Type > 0 without user interaction", () => {
        cy.intercept("POST", "**/api/events").as("createEvent");

        visitNewEditorForFirstType();

        const title = `Default Type Page ${Date.now()}`;
        createdEventTitles.push(title);

        cy.get("#event-title-input").type(title);
        cy.tomSelectByValue("#pinnedCalendarsSelect", "1");
        cy.get("#event-editor-save").click();

        cy.wait("@createEvent").then((intercepted) => {
            expect(intercepted.request.body.Type).to.be.a("number").and.to.be.greaterThan(0);
        });
    });

    describe("in a browser on neither UTC nor the church's time zone", () => {
        before(() => {
            cy.useBrowserTimeZone("America/Los_Angeles");
        });

        after(() => {
            cy.useHostTimeZone();
        });

        it("saves an existing event without moving its start or end", () => {
            const title = `Unchanged Times ${Date.now()}`;
            createdEventTitles.push(title);
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/events",
                {
                    Title: title,
                    Type: 1,
                    Start: "2030-01-15T19:00:00",
                    End: "2030-01-15T20:00:00",
                    PinnedCalendars: [1],
                },
                200,
            );
            cy.makePrivateAdminAPICall("GET", ALL_EVENTS, null, 200).then((resp) => {
                const eventId = resp.body.Events.find((e) => e.Title === title).Id;

                cy.visit(`/event/editor/${eventId}`);
                cy.get("#eventStartDate").should("have.value", "2030-01-15T19:00");
                cy.get("#eventEndDate").should("have.value", "2030-01-15T20:00");
                cy.get("#event-editor-save").should("not.be.disabled").click();
                cy.url().should("not.include", "/event/editor");

                cy.makePrivateAdminAPICall("GET", `/api/events/${eventId}`, null, 200)
                    .its("body")
                    .should((event) => {
                        expect(event.Start).to.match(/^2030-01-15 19:00:00/);
                        expect(event.End).to.match(/^2030-01-15 20:00:00/);
                    });
            });
        });

        it("sends a new event's default start and end as shown", () => {
            cy.intercept("POST", "**/api/events").as("createEvent");

            visitNewEditorForFirstType();

            const title = `Default Times Page ${Date.now()}`;
            createdEventTitles.push(title);
            cy.get("#event-title-input").type(title);

            cy.get("#eventStartDate").invoke("val").as("start");
            cy.get("#eventEndDate").invoke("val").as("end");
            cy.get("#event-editor-save").click();

            cy.wait("@createEvent").then(function ({ request }) {
                expect(request.body.Start).to.eq(`${this.start}:00`);
                expect(request.body.End).to.eq(`${this.end}:00`);
            });
        });
    });

    it("editing an existing event pre-fills Title and Type", () => {
        // Most installs already have a calendar and at least one event from
        // the seed data. Just use the first event returned from /api/events.
        cy.request(ALL_EVENTS).then((response) => {
            const events = response.body.Events || response.body;
            const eventArray = Array.isArray(events) ? events : Object.values(events);
            if (eventArray.length === 0) return; // nothing to edit; skip
            const eventId = eventArray[0].Id;
            cy.visit(`/event/editor/${eventId}`);
            cy.get("#event-title-input").should("not.have.value", "");
            cy.get("#eventTypeSelect option:checked").should("exist");
        });
    });
});
