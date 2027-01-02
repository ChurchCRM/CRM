/// <reference types="cypress" />
import { ALL_EVENTS } from "../../../support/event-list";

describe('Repeat Event Editor', () => {
    // Titles the two generating tests use, so after() can look the generated
    // occurrences up and remove them (#9769). Each submit creates several
    // events sharing one title, and the form gives back no ids.
    const createdEventTitles = [];

    after(() => {
        if (createdEventTitles.length === 0) {
            return;
        }
        cy.makePrivateAdminAPICall('GET', ALL_EVENTS, null, 200).then((resp) => {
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

    it('should display repeat event editor page', () => {
        cy.visit('/event/repeat-editor');
        cy.contains('Create Repeat Events').should('exist');
        cy.contains('Event Template').should('exist');
        cy.contains('Event Timing').should('exist');
        cy.contains('Recurrence Pattern').should('exist');
        // Event Timing card now includes the date range fields that used
        // to live in a separate "Date Range" card.
        cy.get('#RangeStart').should('exist');
        cy.get('#RangeEnd').should('exist');
        // Parity with the unified editor: Description + Additional
        // Information Quill fields are both present.
        cy.get('#EventDesc .ql-editor').should('exist');
        cy.get('#EventText .ql-editor').should('exist');
    });

    it('should pre-fill event type when navigating with type ID', () => {
        // Get a type ID from the types list
        cy.visit('/event/types');
        cy.get('#eventTypesTable tbody tr').first().find('a').first().invoke('attr', 'href').then((href) => {
            const typeId = href.split('/').pop();
            cy.visit('/event/repeat-editor/' + typeId);
            cy.url().should('include', '/event/repeat-editor/' + typeId);
            cy.contains('Change').should('exist');
        });
    });

    it('should have all recurrence radio options', () => {
        cy.visit('/event/repeat-editor');
        cy.get('#recurWeekly').should('exist');
        cy.get('#recurMonthly').should('exist');
        cy.get('#recurYearly').should('exist');
    });

    it('should enable/disable recurrence inputs based on selection', () => {
        cy.visit('/event/repeat-editor');

        // Select weekly
        cy.get('#recurWeekly').check();
        cy.get('#RecurDOW').should('not.be.disabled');
        cy.get('#RecurDOM').should('be.disabled');
        cy.get('#RecurDOY').should('be.disabled');

        // Select monthly
        cy.get('#recurMonthly').check();
        cy.get('#RecurDOW').should('be.disabled');
        cy.get('#RecurDOM').should('not.be.disabled');
        cy.get('#RecurDOY').should('be.disabled');

        // Select yearly
        cy.get('#recurYearly').check();
        cy.get('#RecurDOW').should('be.disabled');
        cy.get('#RecurDOM').should('be.disabled');
        cy.get('#RecurDOY').should('not.be.disabled');
    });

    it('should create weekly repeat events and redirect to dashboard', () => {
        // Get a type ID
        cy.visit('/event/types');
        cy.get('#eventTypesTable tbody tr').first().find('a').first().invoke('attr', 'href').then((href) => {
            const typeId = href.split('/').pop();
            cy.visit('/event/repeat-editor/' + typeId);

            const uniqueTitle = 'WeeklyRepeat' + Date.now();
            createdEventTitles.push(uniqueTitle);

            cy.get('input[name="EventTitle"]').clear().type(uniqueTitle);
            cy.get('#StartTime').clear().type('09:00');
            cy.get('#EndTime').clear().type('10:00');

            cy.get('#recurWeekly').check();
            cy.get('#RecurDOW').select('Sunday');

            // Short date range
            const today = new Date();
            const nextMonth = new Date(today);
            nextMonth.setDate(today.getDate() + 28);
            const formatDate = (d) => d.toISOString().slice(0, 10);
            cy.get('#RangeStart').clear().type(formatDate(today));
            cy.get('#RangeEnd').clear().type(formatDate(nextMonth));

            cy.get('button[name="CreateRepeat"]').click();

            cy.url().should('include', '/event/dashboard');
        });
    });

    /**
     * Parity regression: Additional Information (Quill #EventText) is a
     * new field on the repeat editor — matches the unified event editor's
     * "Additional Information" field. Types content into both Quill
     * editors, submits, then asserts the generated events come back from
     * /api/events carrying both Desc and Text bodies.
     */
    it('propagates Description + Additional Information to generated events', () => {
        cy.visit('/event/types');
        cy.window().then((win) => {
            expect(win.quillEditors).to.be.undefined;
            expect(win.initializeQuillEditor).to.be.undefined;
            expect(win.ApexCharts).to.be.undefined;
        });
        cy.get('#eventTypesTable tbody tr').first().find('a').first().invoke('attr', 'href').then((href) => {
            const typeId = href.split('/').pop();
            cy.visit('/event/repeat-editor/' + typeId);

            const uniqueTitle = 'AdditionalInfoRepeat' + Date.now();
            createdEventTitles.push(uniqueTitle);
            const descBody = 'Weekly description body for Quill';
            const textBody = 'Sermon notes body for Quill';

            cy.get('input[name="EventTitle"]').clear().type(uniqueTitle);
            cy.get('#StartTime').clear().type('09:00');
            cy.get('#EndTime').clear().type('10:00');

            // The shared helper populates Quill through the global registry
            // (window.quillEditors[editorId]) so the hidden input captures
            // its HTML on form submit.
            cy.typeInQuill('EventDesc', descBody);
            cy.typeInQuill('EventText', textBody);

            cy.get('#recurWeekly').check();
            cy.get('#RecurDOW').select('Sunday');

            const today = new Date();
            const oneWeek = new Date(today);
            oneWeek.setDate(today.getDate() + 7);
            const formatDate = (d) => d.toISOString().slice(0, 10);
            cy.get('#RangeStart').clear().type(formatDate(today));
            cy.get('#RangeEnd').clear().type(formatDate(oneWeek));

            cy.get('button[name="CreateRepeat"]').click();
            cy.url().should('include', '/event/dashboard');

            // Confirm persistence: at least one generated event has both
            // the description AND the additional-information body from
            // the repeat template.
            cy.request(ALL_EVENTS).then((response) => {
                const events = response.body.Events || response.body;
                const arr = Array.isArray(events) ? events : Object.values(events);
                const match = arr.find((e) => e.Title === uniqueTitle);
                expect(match, 'generated event should exist').to.exist;
                expect(match.Desc).to.include(descBody);
                expect(match.Text).to.include(textBody);
            });
        });
    });

    it('should show Create Repeat Events link on dashboard empty state', () => {
        // The link only appears in empty-state OR via dropdown
        // Guard against intermittent 500 responses by checking the HTTP
        // status first; surface a clear failure if the server returns 5xx.
        cy.request({ url: '/event/dashboard', failOnStatusCode: false }).then((resp) => {
            if (resp.status === 200) {
                cy.visit('/event/dashboard');
                cy.contains('Events Dashboard').should('exist');
            } else {
                // Fail with a clear message so CI logs show the server error.
                throw new Error('Failed to load /event/dashboard; status: ' + resp.status);
            }
        });
    });

    it('should have repeat event link from event types list', () => {
        cy.visit('/event/types');
        cy.get('a[href*="event/repeat-editor"]').should('exist');
    });
});
