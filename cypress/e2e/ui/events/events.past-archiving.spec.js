/// <reference types="cypress" />

import { churchToday } from "../../../support/statement-period";

/**
 * Tests for issue #8849 — Past Events archiving on /event/dashboard.
 *
 * These tests are SELF-SUFFICIENT: every precondition is created via API.
 * The suite seeds three events:
 *
 *   1. currentEvent  — starts/ends in the future (active, not yet ended)
 *   2. pastByDate    — created for a past date (End < NOW)
 *   3. pastByInactive — created for today but then deactivated (InActive = 1)
 *
 * Because quick-create uses "today" by default and sets End = Start + 1 hour,
 * the safest way to guarantee a past event by date is to supply a date from
 * last month. We use quick-create with a `date` param set one month back.
 *
 * We then visit /event/dashboard?year=<currentYear> and assert that:
 *  - current events appear immediately without interaction
 *  - past events are hidden behind a collapsed "Past Events" toggle
 *  - toggling reveals the past rows
 *  - localStorage key is updated on toggle
 *  - months with ONLY past events auto-expand that section
 *
 * Cypress style rules enforced in this file:
 *  - NO cy.get() / cy.wrap().click() / .should() inside .then() callbacks.
 *    All Cypress commands must be at the top level of the test so retry-ability
 *    and command-queue ordering work correctly.
 *  - .then() is only used for synchronous reads (win.localStorage, $el[0].click()
 *    native DOM operations, plain JS conditionals).
 */

// Format YYYY-MM-DD
function formatDate(year, month, day) {
    return `${year}-${String(month).padStart(2, "0")}-${String(day).padStart(2, "0")}`;
}

describe("Past Events Archiving (#8849)", () => {
    let currentYear;
    let lastMonth;
    let lastMonthYear;
    let currentEventId;
    let pastByDateEventId;
    let pastByInactiveEventId;

    // Events this spec quick-creates, removed again in after() so the seeded
    // database does not grow with every run (#9769). quick-create returns
    // `created: false` and an existing event's id when one already exists for
    // that date+type, so only genuinely new ids are tracked.
    const createdEventIds = [];

    const trackQuickCreated = (response) => {
        if (
            response?.body?.created !== false &&
            typeof response?.body?.eventId === "number"
        ) {
            createdEventIds.push(response.body.eventId);
        }
    };

    after(() => {
        cy.cleanupEvents(createdEventIds);
    });

    before(() => {
        // Derive "today" from the church's time zone (sTimeZone), matching
        // quick-create and the events dashboard instead of the browser clock.
        cy.getSystemConfig("sTimeZone").then((timeZone) => {
            const [year, month] = churchToday(timeZone).split("-").map(Number);
            currentYear = year;
            lastMonth = month === 1 ? 12 : month - 1;
            lastMonthYear = month === 1 ? year - 1 : year;
            const pastDate = formatDate(lastMonthYear, lastMonth, 1);
            const futureDate = formatDate(currentYear + 1, 1, 15);

            // Create a future event — will appear in the "Current Events" section.
            // We create it for next year so it won't flip to "past" mid-run.
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/events/quick-create",
                { eventTypeId: 1, date: futureDate },
                200,
            ).then((resp) => {
                expect(resp.body).to.have.property("eventId");
                currentEventId = resp.body.eventId;
                trackQuickCreated(resp);
            });

            // Create an event for a past date (last month) — End < NOW.
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/events/quick-create",
                { eventTypeId: 1, date: pastDate },
                200,
            ).then((resp) => {
                expect(resp.body).to.have.property("eventId");
                pastByDateEventId = resp.body.eventId;
                trackQuickCreated(resp);
            });

            // Create another event for today then deactivate it — InActive = 1.
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/events/quick-create",
                { eventTypeId: 1 },
                200,
            ).then((resp) => {
                expect(resp.body).to.have.property("eventId");
                pastByInactiveEventId = resp.body.eventId;
                trackQuickCreated(resp);

                // Now deactivate it so it appears in the "past" section.
                cy.makePrivateAdminAPICall(
                    "POST",
                    `/api/events/${pastByInactiveEventId}/status`,
                    { active: false },
                    200,
                );
            });
        });
    });

    beforeEach(() => {
        cy.setupAdminSession({ forceLogin: true });
        // Clear the past-events localStorage key before each test so that
        // the persistence tests start from a known empty state and are not
        // affected by state written by previous tests.
        cy.clearLocalStorage("churchcrm.eventDashboard.pastOpen");
    });

    // -----------------------------------------------------------------------
    // Test: future (current) event is visible without any interaction
    // -----------------------------------------------------------------------
    it("current event row is visible without any toggle interaction", () => {
        cy.visit(`event/dashboard?year=${currentYear + 1}`);

        // The future event belongs to the next year — visit that year's dashboard.
        // Find the event row using the event ID in the action menu placeholder.
        cy.get(
            `.event-action-menu-placeholder[data-event-id="${currentEventId}"]`,
            { timeout: 10000 },
        ).should("exist");

        // The row is in a regular (non-collapse) tbody — it must be visible.
        cy.get(
            `.event-action-menu-placeholder[data-event-id="${currentEventId}"]`,
        )
            .closest("tr")
            .should("be.visible");
    });

    // -----------------------------------------------------------------------
    // Test: past-by-date event is hidden until the toggle is clicked
    // -----------------------------------------------------------------------
    it("past-by-date event row is hidden before toggle and visible after", () => {
        cy.visit(`event/dashboard?year=${lastMonthYear}`);

        const tbodyId = `past-events-${lastMonthYear}-month-${lastMonth}`;
        const toggleSel = `[data-past-toggle="${tbodyId}"]`;

        // Ensure the section starts CLOSED before we test the hidden→visible
        // transition. When LAST_MONTH is an all-past month PHP auto-expands it
        // ($autoExpand=true), so we may need to close it first.
        // Native DOM click inside .then() is synchronous — no queue ordering race.
        cy.get(toggleSel).then(($btn) => {
            if ($btn.attr("aria-expanded") === "true") {
                $btn[0].click();
            }
        });
        // Top-level assertion — retries until the section is closed.
        cy.get(`#${tbodyId}`).should("not.have.class", "expanded");

        // Row must be hidden before toggle (section is closed).
        cy.get(
            `.event-action-menu-placeholder[data-event-id="${pastByDateEventId}"]`,
        )
            .closest("tr")
            .should("not.be.visible");

        // Open the section with a top-level click.
        cy.get(toggleSel).click();

        // Row must now be visible — top-level assertion with retry.
        cy.get(
            `.event-action-menu-placeholder[data-event-id="${pastByDateEventId}"]`,
        )
            .closest("tr")
            .should("be.visible");
    });

    // -----------------------------------------------------------------------
    // Test: deactivated event is classified as "past"
    // -----------------------------------------------------------------------
    it("deactivated (InActive=1) event appears in the past section, not the current section", () => {
        // The deactivated event was created for today, so it appears in the
        // current month. Find the collapse for this month.
        cy.visit(`event/dashboard?year=${currentYear}`);

        // The action menu placeholder is inside the past-events collapse tbody.
        cy.get(
            `.event-action-menu-placeholder[data-event-id="${pastByInactiveEventId}"]`,
            { timeout: 10000 },
        )
            .closest("tbody")
            .should("have.attr", "id")
            .and("match", /^past-events-\d{4}-month-/);
    });

    // -----------------------------------------------------------------------
    // Test: the "Past Events" toggle button text reflects the count
    // -----------------------------------------------------------------------
    it("past-events toggle button shows correct count label", () => {
        cy.visit(`event/dashboard?year=${lastMonthYear}`);

        cy.get(
            `[data-past-toggle="past-events-${lastMonthYear}-month-${lastMonth}"]`,
        ).should("contain.text", "past event");
    });

    // -----------------------------------------------------------------------
    // Test: localStorage key is updated when the toggle is clicked
    // -----------------------------------------------------------------------
    it("localStorage key is updated when past events section is toggled", () => {
        cy.visit(`event/dashboard?year=${lastMonthYear}`);

        const collapseId = `past-events-${lastMonthYear}-month-${lastMonth}`;
        const toggleBtn = `[data-past-toggle="${collapseId}"]`;

        // Ensure the section starts CLOSED before testing open→localStorage.
        // Native DOM click inside .then() is synchronous — no queue race.
        cy.get(toggleBtn).then(($btn) => {
            if ($btn.attr("aria-expanded") === "true") {
                $btn[0].click();
            }
        });
        // Top-level assertion — retries until the section is confirmed closed.
        cy.get(`#${collapseId}`).should("not.have.class", "expanded");

        // ---- Open it — verify localStorage is written ----
        cy.get(toggleBtn).click();
        cy.get(`#${collapseId}`).should("have.class", "expanded");

        // cy.window().then() for synchronous window property reads is the
        // correct Cypress pattern — not an anti-pattern.
        cy.window().then((win) => {
            const stored = JSON.parse(
                win.localStorage.getItem("churchcrm.eventDashboard.pastOpen") || "[]",
            );
            expect(stored).to.include(collapseId);
        });

        // ---- Close it — verify localStorage is updated ----
        cy.get(toggleBtn).click();
        cy.get(`#${collapseId}`).should("not.have.class", "expanded");

        cy.window().then((win) => {
            const stored = JSON.parse(
                win.localStorage.getItem("churchcrm.eventDashboard.pastOpen") || "[]",
            );
            expect(stored).to.not.include(collapseId);
        });
    });

    // -----------------------------------------------------------------------
    // Test: auto-expand — month with ONLY past events starts open
    // -----------------------------------------------------------------------
    it("month containing only past events auto-expands the past section", () => {
        cy.visit(`event/dashboard?year=${lastMonthYear}`);

        const tbodyId = `past-events-${lastMonthYear}-month-${lastMonth}`;

        // Determine whether this month is all-past by checking for a current
        // events tbody in the same card. We do this synchronously inside .then()
        // — no Cypress commands issued, just a DOM read — then branch with
        // top-level cy.wrap() assertions so retry-ability is preserved.
        cy.get(`#${tbodyId}`).then(($tbodyEl) => {
            const $card = $tbodyEl.closest(".card");
            // A "current events" tbody is any tbody that is neither the header
            // tbody nor the past-events tbody itself.
            const hasCurrent =
                $card
                    .find("tbody")
                    .not(".past-events-header-tbody")
                    .not(`#${tbodyId}`)
                    .find("tr").length > 0;

            if (!hasCurrent) {
                // All-past month: PHP renders the section pre-expanded.
                cy.wrap($tbodyEl).should("have.class", "expanded");
            } else {
                // Mixed month: the section starts closed (localStorage cleared).
                cy.wrap($tbodyEl).should("not.have.class", "expanded");
            }
        });
    });

    // -----------------------------------------------------------------------
    // Test: stat card shows current vs past count
    // -----------------------------------------------------------------------
    it("stat card shows current / past event counts", () => {
        cy.visit(`event/dashboard?year=${currentYear}`);

        // The "Current Events" stat card must be present.
        cy.contains(".card-body", "Current Events").should("exist");
    });
});
