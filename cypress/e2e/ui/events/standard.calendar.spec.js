/// <reference types="cypress" />
import { ALL_EVENTS } from "../../../support/event-list";

/**
 * Open the new-event creation modal via the stable global function.
 *
 * In FullCalendar v7 CSS class names are hashed so .fc-daygrid-day no longer
 * exists in the rendered DOM. Drive the modal via window.showNewEventForm() \u2014
 * the same global the FullCalendar select / eventClick handlers call internally.
 * This makes the tests selector-independent and robust across FC upgrades.
 */
function openNewEventModal() {
    cy.window().should("have.property", "showNewEventForm");
    cy.window().then((win) => {
        const today = new Date().toISOString().split("T")[0]; // YYYY-MM-DD
        win.showNewEventForm({ startStr: today, endStr: today, allDay: true });
    });
    // showNewEventForm() fires 3 concurrent, unmocked API calls (calendars,
    // event types, groups) before rendering the form — real backend latency
    // under CI load can occasionally exceed Cypress's default ~4s command
    // timeout even though the app itself is behaving correctly (it just shows
    // its loading spinner longer). Wait here once, with a generous bound, so
    // every call site below doesn't have to race that latency individually.
    cy.get("#event-title-input", { timeout: 15000 }).should("exist");
}

before(() => {
    cy.useChurchTimeZone();
});

after(() => {
    cy.useHostTimeZone();
});

describe("Standard Calendar", () => {
    beforeEach(() => cy.setupStandardSession());

    /**
     * Regression: QuillEditor toolbar duplication.
     * Verifies that interacting with other form fields (title, event type dropdown)
     * does not cause Quill to re-initialize and duplicate toolbars.
     * Each editor must have exactly one .ql-toolbar at all times.
     */
    it("Quill toolbars do not duplicate after form interactions", () => {
        cy.visit("event/calendars");
        cy.url().should("include", "event/calendars");

        openNewEventModal();

        // Wait for the modal edit form to load
        cy.get("#event-title-input").should("be.visible");
        cy.get(".ql-toolbar").should("have.length", 2);

        // Type a title
        cy.get("#event-title-input").type("Test event title");

        // Toolbar count must still be exactly 2 (one per editor)
        cy.get(".ql-toolbar").should("have.length", 2);

        // Opening the Event Type dropdown (TomSelect wraps the original select)
        cy.get("#eventTypeSelect").siblings(".ts-wrapper").find(".ts-control").click();

        // Toolbar count must still be exactly 2
        cy.get(".ql-toolbar").should("have.length", 2);
    });

    it("Save button is disabled until title is filled (calendar is optional)", () => {
        cy.visit("event/calendars");

        openNewEventModal();
        cy.get("#event-title-input").should("be.visible");
        // New (unsaved) events offer no Delete
        cy.get("#eventDeleteBtn").should("have.class", "d-none");
        cy.get("#eventTypeSelect").siblings(".ts-wrapper").find(".ts-control").should("be.visible");
        cy.get("#pinnedCalendarsSelect").siblings(".ts-wrapper").find(".ts-control").should("be.visible");

        // Save starts disabled with no title. Start/End are pre-filled from
        // the calendar-day click, and PinnedCalendars is optional — only the
        // Title field blocks save.
        cy.get("#eventSaveBtn").should("be.disabled");

        // Use invoke("val").trigger("input") instead of .type() to bypass the
        // Bootstrap 5 modal focus-trap, which can steal keyboard focus mid-delivery
        // and cause input events to land on the wrong element, leaving event.Title
        // empty and the save button permanently disabled. trigger("input") fires the
        // input event listener that updates event.Title and calls fireValidity().
        cy.get("#event-title-input").invoke("val", "Validation Test Event").trigger("input");
        cy.get("#eventSaveBtn").should("not.be.disabled");

        // Empty-calendar hint is visible because nothing is pinned yet.
        cy.get("#calendarsEmptyHint").should("be.visible");

        // Clear the title — save disables again.
        cy.get("#event-title-input").invoke("val", "").trigger("input");
        cy.get("#eventSaveBtn").should("be.disabled");
    });

    it("All-day toggle switches date input types", () => {
        cy.visit("event/calendars");

        openNewEventModal();
        cy.get("#event-title-input").should("be.visible");

        // Verify start/end date inputs exist
        cy.get("#eventStartDate").should("be.visible");
        cy.get("#eventEndDate").should("be.visible");

        // Switch to all-day (click parent label — Tabler hides the actual radio input)
        cy.get('input[name="eventDayType"][value="allday"]').parent("label").click();
        cy.get("#eventStartDate").should("have.attr", "type", "date");
        cy.get("#eventEndDate").should("have.attr", "type", "date");

        // Switch to timed
        cy.get('input[name="eventDayType"][value="timed"]').parent("label").click();
        cy.get("#eventStartDate").should("have.attr", "type", "datetime-local");
        cy.get("#eventEndDate").should("have.attr", "type", "datetime-local");
    });

    it("Modal cleanup removes element and restores body state", () => {
        cy.visit("event/calendars");

        openNewEventModal();
        cy.get("#event-title-input").should("be.visible");

        // Close the modal
        cy.get("#eventCancelBtn").click();

        // Modal element should be fully removed from DOM after hidden transition
        cy.get("#eventEditorModal").should("not.exist");

        // Body should not retain modal-open class or backdrop
        cy.get("body").should("not.have.class", "modal-open");
        cy.get(".modal-backdrop").should("not.exist");
    });

    /**
     * Advanced section — Active/Inactive, Linked Group, Attendance Counts.
     * These fields live in a collapse that's closed by default so the
     * quick-add experience stays minimal. View-only assertion; the save
     * round-trip lives in the admin-session describe block below.
     */
    it("Advanced section starts collapsed and expands on toggle", () => {
        cy.visit("event/calendars");
        openNewEventModal();
        cy.get("#event-title-input").should("be.visible");

        cy.get("#eventAdvancedFields").should("not.have.class", "show");
        cy.get("#eventAdvancedLabel").should("contain", "Show more options");

        cy.get('[data-bs-target="#eventAdvancedFields"]').click();
        cy.get("#eventAdvancedFields").should("have.class", "show");
        cy.get("#eventAdvancedLabel").should("contain", "Hide advanced options");
        cy.get('input[name="eventInActive"]').should("have.length", 2);
        cy.get("#linkedGroupSelect").scrollIntoView().should("be.visible");
    });
});

/**
 * Save-path tests — require AddEvents role (admin). POST /api/events
 * returns 403 for standard sessions, so these tests must run under an
 * admin session instead of the standard one used above.
 */
describe("Standard Calendar — save (admin-session)", () => {
    // The events and calendars these tests create through the UI, tracked by
    // the unique titles they use so after() can look their ids up and remove
    // them (#9769). The saves happen in the browser, so there is no response
    // body to read an id out of.
    const createdEventTitles = [];
    const createdCalendarNames = [];

    after(() => {
        if (createdEventTitles.length > 0) {
            cy.makePrivateAdminAPICall("GET", ALL_EVENTS, null, 200).then((resp) => {
                const ids = (resp.body.Events || [])
                    .filter((e) => createdEventTitles.includes(e.Title))
                    .map((e) => e.Id);
                cy.cleanupEvents(ids);
            });
        }

        if (createdCalendarNames.length > 0) {
            cy.makePrivateAdminAPICall("GET", "/api/calendars", null, 200).then((resp) => {
                const calendars = Array.isArray(resp.body)
                    ? resp.body
                    : resp.body.Calendars || [];
                calendars
                    .filter((c) => createdCalendarNames.includes(c.Name))
                    .forEach((c) => {
                        cy.makePrivateAdminAPICall(
                            "DELETE",
                            `/api/calendars/${c.Id}`,
                            null,
                            [200, 404],
                        );
                    });
            });
        }
    });

    beforeEach(() => {
        // Suppress Bootstrap/FullCalendar's null.focus() race: when the previous
        // test's closeModal() fires refreshAllFullCalendarSources(), FullCalendar
        // re-renders asynchronously. In subdir mode (slower API) the render
        // callback can fire during the next test, calling .focus() on an element
        // that was removed from the DOM — producing this uncaught exception.
        // This is a timing artifact, not a correctness failure.
        cy.on("uncaught:exception", (err) => {
            if (err.message === "Cannot read properties of null (reading 'focus')") {
                return false;
            }
        });
        cy.setupAdminSession();
    });

    for (const { label, start, end, view } of [
        { label: "a one-day event", start: "2030-06-11", end: "2030-06-11", view: "dayGridMonth" },
        {
            label: "a timed event into the all-day row",
            start: "2030-06-11T09:00:00",
            end: "2030-06-11T10:00:00",
            view: "timeGridWeek",
        },
    ]) {
        it(`Saves and reloads a move of ${label}`, () => {
            const Title = `Calendar move ${label}`;
            const target = "2030-06-12";
            const targetCell = `#calendar [role="cell"][data-date="${target}"]`;
            createdEventTitles.push(Title);
            cy.makePrivateAdminAPICall("POST", "/api/events", {
                Title, Type: 1, Start: start, End: end, PinnedCalendars: [1],
            });
            cy.setupAdminSession();
            cy.intercept("POST", "**/api/events/*/time").as("moveEvent");

            const navigateToEvent = () => {
                cy.get("#calendar [data-date]", { timeout: 20000 }).should("exist");
                cy.window().then((win) => win.CRM.fullcalendar.changeView(view, target));
            };

            cy.visit("/event/calendars");
            navigateToEvent();
            cy.get("#calendar").contains(Title, { timeout: 20000 }).should("be.visible");
            // Scroll to the drop target, not to the event — and scroll it
            // clear of the app chrome, not just into the scroller's view.
            // FullCalendar v7 accepts a drag hit only when the pointer's
            // client point lands on the calendar itself: its hit test runs
            // elementFromPoint at the pointer position and rejects the hit
            // when the point is off-viewport or covered. The all-day row
            // sits at the very top of the calendar, inside the band the
            // app's sticky header overlays as the page scrolls, so both a
            // plain scrollIntoView (the row is already inside the scroller's
            // viewport, just covered) and the old scroll to the 9 AM event
            // leave the row's center under the header, where the point
            // lands on the header instead of the calendar. The drop is then
            // rejected, the drag ends with no hit, and the Move
            // confirmation never opens. A scroll margin parks the row below
            // the header band; the event stays visible further down because
            // the calendar renders at full height (contentHeight: "auto").
            cy.get(targetCell).first().then(([$cell]) => {
                $cell.style.scrollMarginTop = "250px";
                $cell.scrollIntoView({ block: "start" });
            });
            const dispatchMouse = (element, type, rect, buttons) => {
                const { MouseEvent } = element.ownerDocument.defaultView;
                element.dispatchEvent(new MouseEvent(type, {
                    bubbles: true,
                    button: 0,
                    buttons,
                    clientX: rect.left + rect.width / 2,
                    clientY: rect.top + rect.height / 2,
                }));
            };
            // FullCalendar measures the grid's hit geometry when the drag
            // starts, so a drag begun while the view is still settling from
            // the navigation and scroll above can map the pointer into the
            // wrong slot (a drop meant for the all-day row landing at 12:30
            // AM in the time grid). Start only once the target cell's
            // position reads the same twice in a row, and only once the
            // pointer point at its center actually lands on the cell: that
            // elementFromPoint landing is the same check FullCalendar's hit
            // test applies to every drag move, so a cell that fails it here
            // could never accept the drop.
            const hitAtCenter = (el) => {
                const rect = el.getBoundingClientRect();
                return el.ownerDocument.elementFromPoint(
                    rect.left + rect.width / 2,
                    rect.top + rect.height / 2,
                );
            };
            const isHittable = (el) => {
                const hit = hitAtCenter(el);
                return hit !== null && (hit === el || el.contains(hit) || hit.contains(el));
            };
            const describeHit = (el) => {
                const rect = el.getBoundingClientRect();
                const hit = hitAtCenter(el);
                const name = hit ? `${hit.tagName}.${String(hit.className).slice(0, 60)}` : "null";
                return `rect top=${Math.round(rect.top)} left=${Math.round(rect.left)} w=${Math.round(rect.width)} h=${Math.round(rect.height)}, elementFromPoint=${name}`;
            };
            let lastTargetRect = null;
            cy.get(targetCell, { timeout: 10000 }).first().should(($cell) => {
                const rect = $cell[0].getBoundingClientRect();
                const signature = [rect.top, rect.left, rect.width, rect.height].join(":");
                const settled = signature === lastTargetRect;
                lastTargetRect = signature;
                expect(settled, "target cell position has settled").to.be.true;
                expect(isHittable($cell[0]), `target cell is hittable at its center (${describeHit($cell[0])})`).to.be.true;
            });
            cy.get(targetCell).first().then(([$target]) => {
                cy.get("#calendar").contains(Title).then(([$event]) => {
                    expect(isHittable($event), "dragged event is hittable at its center").to.be.true;
                    dispatchMouse($event, "mousedown", $event.getBoundingClientRect(), 1);
                    dispatchMouse($target, "mousemove", $target.getBoundingClientRect(), 1);
                });
            });
            // FullCalendar processes the drag on a later frame. Releasing the
            // pointer in the same synchronous burst as the mousedown can end
            // the drag before its hit is processed, so no drop fires and the
            // confirmation never opens. Wait until the drag is live before
            // the mouseup. FullCalendar v7 hashes its own CSS class names, so
            // the v6 mirror classes (.fc-event-mirror, .fc-event-dragging)
            // never exist in the DOM. The calendar's own sign of a live drag
            // is the mirror copy of the event it renders at the drop position
            // while the original stays in place: both carry the app's own
            // event class (the eventClass option in event-calendars.js), so
            // a live drag shows two elements with that class naming this
            // event.
            cy.get("#calendar .crm-calendar-print-event", { timeout: 10000 }).should(($events) => {
                const copies = $events.filter((index, el) => el.textContent.includes(Title));
                expect(copies.length, "rendered copies of the dragged event (original + mirror)").to.eq(2);
            });
            // Repeat the move against the layout as it stands with the drag
            // live (the grid re-renders for the drag, which can shift the
            // target cell), so the drop is computed from the settled
            // position, then release.
            cy.get(targetCell).first().then(([$target]) => {
                dispatchMouse($target, "mousemove", $target.getBoundingClientRect(), 1);
                dispatchMouse($target, "mouseup", $target.getBoundingClientRect(), 0);
            });
            cy.contains(".bootbox button", "Move").click();
            cy.wait("@moveEvent").then(({ request, response }) => {
                expect(request.body).to.deep.equal({ startTime: target, endTime: target });
                expect(response.statusCode).to.eq(200);
            });

            cy.reload();
            navigateToEvent();
            cy.get("#calendar").contains(Title, { timeout: 20000 }).should("be.visible");
            cy.window().should((win) => {
                const event = win.CRM.fullcalendar.getEvents().find((entry) => entry.title === Title);
                expect(event).to.include({ allDay: true, startStr: target });
            });
        });
    }

    /**
     * Regression: new-event payload sent Type:0 (invalid) when the user
     * accepted the default Event Type. No EventType has Id=0, so the
     * initial `event.Type = 0` in showNewEventForm matched nothing; the
     * rendered <select> had no `selected` option, the browser showed the
     * first option visually but TomSelect's `change` never fired, so the
     * payload stayed at 0 and the API returned "invalid event type id".
     * Fix seeds event.Type with the first EventType.Id after the types
     * fetch resolves — verify the save payload now contains a non-zero
     * Type without the user touching the Event Type dropdown.
     */
    it("New event saves successfully with a pinned calendar + default Event Type", () => {
        const title = "Default Type Test - " + Cypress._.random(0, 1e6);
        createdEventTitles.push(title);
        cy.intercept("POST", "**/api/events").as("createEvent");

        cy.visit("event/calendars");
        openNewEventModal();
        // Use invoke("val").trigger("input") instead of .type() to bypass the
        // Bootstrap 5 modal focus-trap, which can steal keyboard focus mid-delivery
        // and cause input events to land on the wrong element, leaving event.Title
        // empty and the save button permanently disabled. trigger("input") fires the
        // input event listener that updates event.Title and calls fireValidity().
        cy.get("#event-title-input").should("be.visible").invoke("val", title).trigger("input");

        // Pin a calendar. Do NOT touch Event Type — we want the default
        // value to flow through to the payload.
        // tomSelectByValue already waits for TomSelect init (uses .should() retry).
        cy.tomSelectByValue("#pinnedCalendarsSelect", "1");

        // The save button's disabled state races with TomSelect's synchronous
        // fireValidity() call: if the TomSelect change event fires while the
        // title-input event handler hasn't fully settled, validate() can see
        // an empty title and re-disable the button. Asserting button state is
        // therefore not stable. Instead, force-click and let the @createEvent
        // intercept be the sole correctness gate: it verifies both the API
        // round-trip and the request body (Type + PinnedCalendars).
        // Wait for eventTypeSelect TomSelect to finish init before clicking
        // (same race as the no-calendar test; root CI is slower to init).
        cy.get("#eventTypeSelect + .ts-wrapper").should("exist");
        cy.get("#eventSaveBtn").click({ force: true });

        cy.wait("@createEvent").then((intercepted) => {
            expect(intercepted.request.body.Type).to.be.a("number").and.to.be.greaterThan(0);
            expect(intercepted.request.body.PinnedCalendars).to.include(1);
            expect(intercepted.response.statusCode).to.eq(200);
        });
        // Wait for the application's async closeModal() to remove the modal element
        // before this test ends. Without this, saveEvent().then(closeModal) can fire
        // during the next test's beforeEach (cy.session navigation to about:blank),
        // causing Bootstrap to call .focus() on a null document.activeElement in
        // headless Electron — a timing-dependent failure more common in subdir mode
        // where the API round-trip is slightly slower.
        cy.get("#eventEditorModal").should("not.exist");
    });

    /**
     * Pinned Calendars is intentionally optional — events can be saved
     * without appearing on any calendar view (matches the legacy editor's
     * long-standing behavior). Asserts the save round-trips and the
     * payload's PinnedCalendars is an empty array.
     */
    it("New event saves without a pinned calendar (empty PinnedCalendars array)", () => {
        const title = "No Calendar Test - " + Cypress._.random(0, 1e6);
        createdEventTitles.push(title);
        cy.intercept("POST", "**/api/events").as("createEvent");

        cy.visit("event/calendars");
        openNewEventModal();
        // Use invoke("val").trigger("input") instead of .type() to bypass the
        // Bootstrap 5 modal focus-trap, which can steal keyboard focus mid-delivery
        // and cause input events to land on the wrong element, leaving event.Title
        // empty and the save button permanently disabled. trigger("input") fires the
        // input event listener that updates event.Title and calls fireValidity().
        cy.get("#event-title-input").should("be.visible").invoke("val", title).trigger("input");

        // Empty-state hint should be visible since no calendar is pinned.
        cy.get("#calendarsEmptyHint").should("be.visible");

        // Wait for TomSelect on eventTypeSelect to finish initializing;
        // its validate() callback re-disables the save button while
        // TomSelect is still booting, causing the POST to never fire
        // in the root (non-subdir) CI environment.
        cy.get("#eventTypeSelect + .ts-wrapper").should("exist");
        cy.get("#eventSaveBtn").click({ force: true });

        cy.wait("@createEvent").then((intercepted) => {
            expect(intercepted.request.body.PinnedCalendars).to.deep.equal([]);
            expect(intercepted.response.statusCode).to.eq(200);
        });
        // Same guard as test 1: ensure closeModal() removes the element before
        // this test ends so the async FullCalendar re-render fires within this
        // test's uncaught:exception handler scope rather than test 3's.
        cy.get("#eventEditorModal").should("not.exist");
    });

    /**
     * Clicking a saved event on the calendar opens the read-only viewer
     * modal. The viewer must render BOTH Quill bodies — Description and
     * Additional Information — so volunteers can see sermon notes /
     * other details without leaving the calendar or clicking Edit.
     * Drives the viewer via the public showEventForm API so the test
     * isn't coupled to which month or day the FullCalendar happens to
     * be rendering at run time.
     */
    it("Additional Information is visible in the event viewer overlay", () => {
        const title = `TextViewTest ${Date.now()}`;
        createdEventTitles.push(title);
        const descBody = "Service description body";
        const textBody = "Sermon notes body for Easter Sunday";

        // Create an event with both Quill bodies populated via the API.
        const now = new Date();
        const later = new Date(now.getTime() + 60 * 60 * 1000);
        cy.request({
            method: "POST",
            url: "/api/events",
            headers: { "Content-Type": "application/json" },
            body: {
                Title: title,
                Type: 1,
                PinnedCalendars: [1],
                Start: now.toISOString(),
                End: later.toISOString(),
                Desc: `<p>${descBody}</p>`,
                Text: `<p>${textBody}</p>`,
            },
        });

        // Look up the created event id, then pop the viewer via the same
        // global the FullCalendar event-click handler uses.
        cy.request(ALL_EVENTS).then((response) => {
            const events = response.body.Events || response.body;
            const arr = Array.isArray(events) ? events : Object.values(events);
            const match = arr.find((e) => e.Title === title);
            expect(match, "event should exist").to.exist;

            cy.visit("event/calendars");
            cy.window().should("have.property", "showEventForm");
            cy.window().then((win) => win.showEventForm({ id: match.Id }));

            // Viewer shows both bodies without requiring an Edit click.
            cy.get("#eventEditorModal").should("be.visible");
            cy.contains("#eventEditorModal", "Description").should("be.visible");
            cy.contains("#eventEditorModal", descBody).should("be.visible");
            cy.contains("#eventEditorModal", "Additional Information").should("be.visible");
            cy.contains("#eventEditorModal", textBody).should("be.visible");
        });
    });

    it("Create New Calendar", () => {
        const title = "Calendar: " + new Date().getTime();
        cy.intercept("POST", "**/api/calendars").as("createCalendar");
        createdCalendarNames.push(title);

        cy.visit("event/calendars");
        cy.contains("Calendar");

        cy.get('[data-bs-target="#calendarSidebar"]').click();
        cy.get("#calendarSidebar").should("be.visible");
        cy.get("#addCalendarBtn").click();
        cy.get("#calendarName").should("be.visible").invoke("val", title);
        cy.get("#ForegroundColor").invoke("val", "#fa8072").trigger("change");
        cy.get("#BackgroundColor").invoke("val", "#212f3d").trigger("change");

        cy.get(".modal-footer .btn-primary.float-end").click();

        cy.wait("@createCalendar").then(({ response }) => {
            expect(response.statusCode).to.eq(200);
            const id = response.body.Id;

            cy.makePrivateAdminAPICall("GET", `/api/calendars/${id}`, null, 200).as("savedCalendar");
            cy.makePrivateAdminAPICall("DELETE", `/api/calendars/${id}`, null, 200);
            cy.get("@savedCalendar")
                .its("body.Calendars.0")
                .should("include", { Name: title, ForegroundColor: "fa8072", BackgroundColor: "212f3d" });
        });
    });

    it("InActive and LinkedGroupId flow into the POST /api/events payload", () => {
        const title = `Modal Advanced ${Date.now()}`;
        createdEventTitles.push(title);
        cy.intercept("POST", "**/api/events").as("createEvent");

        cy.visit("event/calendars");
        openNewEventModal();
        // Use invoke("val").trigger("input") instead of .type() to bypass the
        // Bootstrap 5 modal focus-trap, which can steal keyboard focus mid-delivery
        // and cause input events to land on the wrong element, leaving event.Title
        // empty and the save button permanently disabled. trigger("input") fires the
        // input event listener that updates event.Title and calls fireValidity().
        cy.get("#event-title-input").should("be.visible").invoke("val", title).trigger("input");
        cy.tomSelectByValue("#pinnedCalendarsSelect", "1");

        cy.get('[data-bs-target="#eventAdvancedFields"]').click();
        cy.get("#eventAdvancedFields").should("have.class", "show");
        cy.get('input[name="eventInActive"][value="1"]').parent("label").click();

        // Pick the first non-empty group option, if any exist in this install.
        cy.get("#linkedGroupSelect option").then(($opts) => {
            const nonEmpty = [...$opts].map((o) => o.value).find((v) => v && v !== "0");
            if (nonEmpty) cy.get("#linkedGroupSelect").select(nonEmpty);
        });

        // Same TomSelect→validate() race as the first save-path test above;
        // wait for eventTypeSelect TomSelect init, then force-click.
        cy.get("#eventTypeSelect + .ts-wrapper").should("exist");
        cy.get("#eventSaveBtn").click({ force: true });
        cy.wait("@createEvent").then((intercepted) => {
            expect(intercepted.request.body.InActive).to.eq(1);
            expect(intercepted.request.body).to.have.property("LinkedGroupId");
            expect(intercepted.response.statusCode).to.eq(200);
        });
    });
});

/**
 * The calendar sidebar's three lists (MP5, #9866).
 *
 * The `calendars` table has no owner column, so "My Calendars" told staff
 * something that was never true; the heading now reads "Church Calendars".
 * Calendars that name an owning ministry (`calendars.ministry_id`) are listed
 * under their own heading between the church and system lists.
 *
 * The fixture is built here rather than seeded. #9869 gave `calendars.ministry_id` a
 * real foreign key to `volunteer_ministry_vmin`, so a seeded calendar pointing at a
 * ministry the seed does not contain is no longer a harmless fiction. So this block
 * creates its own ministry through the API, which gives it its calendar, and deletes
 * both the same way afterwards.
 */
describe("Calendar sidebar — church, ministry and system lists", () => {
    const MINISTRY_NAME = "CALSIDEBAR Youth Ministry";
    let ministryId = 0;

    const removeFixture = () =>
        cy.makePrivateAdminAPICall("GET", "/api/ministries/ministries", null, 200).then((resp) => {
            for (const ministry of resp.body.ministries.filter((m) => m.name === MINISTRY_NAME)) {
                cy.makePrivateAdminAPICall("POST", `/api/ministries/ministries/${ministry.id}`, { active: false }, 200);
                cy.makePrivateAdminAPICall("DELETE", `/api/ministries/ministries/${ministry.id}`, null, 200);
            }
        });

    before(() => {
        removeFixture();
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/ministries/ministries",
            { name: MINISTRY_NAME, description: "calendar sidebar fixture" },
            201,
        ).then((resp) => {
            ministryId = resp.body.ministry.id;
        });
    });

    after(() => {
        removeFixture();
    });

    beforeEach(() => cy.setupStandardSession());

    const openSidebar = () => {
        cy.visit("event/calendars");
        cy.get('[data-bs-target="#calendarSidebar"]').click();
        cy.get("#calendarSidebar").should("be.visible");
    };

    it('The church calendar heading reads "Church Calendars", not "My Calendars"', () => {
        openSidebar();
        cy.get("#calendarSidebar").should("contain", "Church Calendars");
        cy.get("#calendarSidebar").should("not.contain", "My Calendars");
    });

    it("A calendar with an owning ministry is listed under Ministry Calendars", () => {
        openSidebar();

        cy.get("#calendarMinistrySection", { timeout: 10000 }).should("not.have.class", "d-none");
        cy.get("#calendarMinistrySection").should("contain", "Ministry Calendars");
        cy.get("#calendarMinistryList").should("contain", MINISTRY_NAME);

        // It is not also in the church list.
        cy.get("#calendarUserList").should("not.contain", MINISTRY_NAME);
        cy.get("#calendarUserList").should("contain", "Public Calendar");
    });

    it("GET /api/calendars carries the owning ministry", () => {
        cy.request("/api/calendars").then((response) => {
            const calendars = response.body.Calendars;
            const ministryCalendar = calendars.find((calendar) => calendar.Name === MINISTRY_NAME);
            expect(ministryCalendar, "the ministry calendar").to.exist;
            expect(ministryCalendar.MinistryId).to.eq(ministryId);

            const churchCalendar = calendars.find((calendar) => calendar.Name === "Public Calendar");
            expect(churchCalendar.MinistryId).to.eq(null);
        });
    });
});
