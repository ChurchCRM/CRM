/// <reference types="cypress" />

/**
 * Volunteer v2 — S4, the occurrence / staffing view (#9709, design §5.5).
 *
 * The workhorse coordinator screen: requirements with live/gap counts, the
 * assignment rows under each, the eligible picker, the I7 double-duty warning
 * (D16), cancel through the shared action menu and the swap queue — plus the
 * §5.8 states every V2 screen must have.
 *
 * The cart sink is NOT here any more: "Assign everyone in the cart" was removed by
 * the product owner along with its route, because assigning is a per-person act with
 * per-person eligibility rules and a bulk button that half-succeeds is worse than
 * the picker beside it. One case below stops the button coming back.
 *
 * `cy.dbQuery()` is available here (all three docker configs register `dbTasks`
 * now, not just `docker.config.ts` as #9715's notes had it) but is deliberately
 * not used: everything is built and torn down through the very API this page
 * calls, so a shape change breaks the fixture as loudly as it breaks the page.
 *
 * Order inside every hook is API setup → freshAdminLogin() → cy.visit(),
 * because cy.request() rotates the PHP session cookie (cypress-testing.md).
 * Fixtures are removed in `before` as well as `after`.
 */

const VOLUNTEER_URL = "/api/ministries";

const PREFIX = "UI9709";
const MINISTRY_NAME = `${PREFIX} Coffee Bar`;
const TEAM_NAME = `${PREFIX} Coffee Bar Team`;
const POSITION_ESPRESSO = `${PREFIX} Espresso`;
const POSITION_MILK = `${PREFIX} Milk Station`;
/** Min 0 / Max 1, and never assigned by any test — the reliable empty state. */
const POSITION_EXPEDITOR = `${PREFIX} Expeditor`;
const EVENT_TITLE = `${PREFIX} Coffee Bar Service`;

const POOL_MEMBER_A = 8;
const POOL_MEMBER_B = 9;
const CHURCH_SERVICE_TYPE = 1;

let ministryId = 0;
let teamId = 0;
let posEspresso = 0;
let posMilk = 0;
let posExpeditor = 0;
let scheduleId = 0;
let occurrenceId = 0;
let seriesStart = "";
let seriesEnd = "";

// Local helper — NOT a cy.* command (cypress-testing.md).
function freshAdminLogin() {
    cy.clearCookies();
    cy.visit("/session/begin");
    cy.get("input[name=User]").type(Cypress.testEnv("admin.username"));
    cy.get("input[name=Password]").type(Cypress.testEnv("admin.password") + "{enter}");
    // One retry: in CI a login page occasionally reloads while the name is being
    // typed (the submit then goes out with an empty user and bounces back here).
    cy.url().then((url) => {
        if (/\/admin\/$|\/session\/begin$/.test(new URL(url).pathname)) {
            cy.get("input[name=User]").clear().type(Cypress.testEnv("admin.username"));
            cy.get("input[name=Password]").clear().type(Cypress.testEnv("admin.password") + "{enter}");
        }
    });
    cy.location("pathname").should("not.match", /\/admin\/$/);
}

function occurrenceUrl() {
    return `/ministries/occurrences/${occurrenceId}`;
}

/**
 * Open the assign modal for a position, with its picker's dropdown showing.
 *
 * The picker is built when the eligible list arrives, and the modal focuses it, which
 * opens it a task after `shown.bs.modal`. Clicking the control would toggle it shut if
 * that open lands first, so the dropdown is opened with TomSelect's own `open()`,
 * which does nothing when it is already open.
 */
function openAssignPicker(positionId) {
    cy.intercept("GET", "**/api/ministries/occurrences/*/eligible*").as("eligible");
    cy.window().then((win) => {
        win.__assignModalShown = false;
        win.document.getElementById("volunteer-assign-modal").addEventListener(
            "shown.bs.modal",
            () => {
                win.__assignModalShown = true;
            },
            { once: true },
        );
    });

    cy.get(`.volunteer-assign-btn[data-position-id="${positionId}"]`).click();
    cy.wait("@eligible");
    cy.window().its("__assignModalShown").should("eq", true);
    cy.get("#assign-person-select")
        .should(($select) => {
            expect($select[0].tomselect, "the picker is built").to.exist;
        })
        .then(($select) => {
            $select[0].tomselect.open();
        });
    cy.get(".ts-dropdown:visible").should("have.length", 1);
}

/**
 * Take the fixture occurrence back to "nobody assigned".
 *
 * `DELETE /assignments/{id}` hard-deletes a row nobody has answered and cancels
 * one that carries history (§3.3.2) — so a row this spec created and never
 * responded to genuinely disappears, and one a test declined is left as the
 * audit trail it is. Tests therefore assert on the people they put there rather
 * than on a bare row count where a leftover would matter.
 */
function clearAssignments() {
    cy.makePrivateAdminAPICall(
        "GET",
        `${VOLUNTEER_URL}/occurrences/${occurrenceId}/staffing`,
        null,
        200,
    ).then((resp) => {
        const rows = [
            ...resp.body.requirements.flatMap((r) => r.assignments),
            ...(resp.body.otherAssignments ?? []),
        ];
        for (const a of rows) {
            cy.makePrivateAdminAPICall(
                "DELETE",
                `${VOLUNTEER_URL}/assignments/${a.id}`,
                null,
                [200, 404, 409],
            );
        }
    });
}

/**
 * Find the fixture ministry, or create it.
 *
 * A ministry that still owns an assignment refuses to delete (§3.3.1), and a
 * declined row is history this issue promises to preserve — so the fixture is
 * reused across runs instead of being torn down and rebuilt. Everything it
 * contains is prefixed, so nothing here can collide with another spec.
 */
function findOrCreateMinistry() {
    return cy
        .makePrivateAdminAPICall("GET", `${VOLUNTEER_URL}/ministries`, null, 200)
        .then((resp) => {
            const existing = resp.body.ministries.find((m) => m.name === MINISTRY_NAME);
            if (existing) {
                return cy.wrap(existing.id);
            }
            return cy
                .makePrivateAdminAPICall("POST", `${VOLUNTEER_URL}/ministries`, {
                    name: MINISTRY_NAME,
                    description: "UC1 worked example",
                }, 201)
                .then((created) => created.body.ministry.id);
        });
}

function isoDate(offsetDays) {
    const d = new Date();
    d.setHours(12, 0, 0, 0);
    d.setDate(d.getDate() + offsetDays);
    const pad = (n) => String(n).padStart(2, "0");
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

function daysToNext(dow) {
    const today = new Date().getDay();
    return ((dow - today + 7) % 7) || 7;
}

before(() => {
    cy.rememberTestEnv(["admin.username", "admin.password"]);
    cy.useChurchTimeZone();
});

after(() => {
    cy.useHostTimeZone();
});

describe("Volunteer v2 — occurrence / staffing view (#9709)", () => {
    before(() => {
        findOrCreateMinistry().then((id) => {
            ministryId = id;
        });

        cy.then(() => {
            cy.makePrivateAdminAPICall(
                "GET",
                `${VOLUNTEER_URL}/ministries/${ministryId}`,
                null,
                200,
            ).then((resp) => {
                const team = resp.body.teams.find((t) => t.name === TEAM_NAME);
                if (team) {
                    teamId = team.id;
                    return;
                }
                cy.makePrivateAdminAPICall(
                    "POST",
                    `${VOLUNTEER_URL}/ministries/${ministryId}/teams`,
                    { name: TEAM_NAME, description: "" },
                    201,
                ).then((created) => {
                    teamId = created.body.team.id;
                });
            });
        });

        cy.then(() => {
            cy.makePrivateAdminAPICall(
                "GET",
                `${VOLUNTEER_URL}/ministries/${ministryId}/positions`,
                null,
                200,
            ).then((resp) => {
                const wanted = [
                    [POSITION_ESPRESSO, 1],
                    [POSITION_MILK, 2],
                    [POSITION_EXPEDITOR, 3],
                ];
                for (const [name, order] of wanted) {
                    const found = resp.body.positions.find((p) => p.name === name);
                    const assignId = (id) => {
                        if (name === POSITION_ESPRESSO) {
                            posEspresso = id;
                        } else if (name === POSITION_MILK) {
                            posMilk = id;
                        } else {
                            posExpeditor = id;
                        }
                    };
                    if (found) {
                        assignId(found.id);
                        continue;
                    }
                    cy.makePrivateAdminAPICall(
                        "POST",
                        `${VOLUNTEER_URL}/ministries/${ministryId}/positions`,
                        { name, description: "", teamId, order },
                        201,
                    ).then((created) => assignId(created.body.position.id));
                }
            });
        });

        cy.then(() => {
            // D19: the ministry came with its own pool Group, empty. Adding
            // somebody already in it is 200, not 409.
            for (const personId of [POOL_MEMBER_A, POOL_MEMBER_B]) {
                cy.makePrivateAdminAPICall(
                    "POST",
                    `${VOLUNTEER_URL}/ministries/${ministryId}/pool/${personId}`,
                    null,
                    [200, 201],
                );
            }
        });

        cy.then(() => {
            // Granting a qualification is idempotent (§3.3.1).
            for (const position of [posEspresso, posMilk]) {
                for (const personId of [POOL_MEMBER_A, POOL_MEMBER_B]) {
                    cy.makePrivateAdminAPICall(
                        "POST",
                        `${VOLUNTEER_URL}/positions/${position}/qualifications`,
                        { personId, notes: "" },
                        [200, 201],
                    );
                }
            }
        });

        cy.then(() => {
            seriesStart = isoDate(daysToNext(0));
            seriesEnd = isoDate(daysToNext(0) + 7);
            cy.makePrivateAdminAPICall("POST", "/api/events/repeat", {
                Title: EVENT_TITLE,
                Type: CHURCH_SERVICE_TYPE,
                StartTime: "10:30:00",
                EndTime: "11:45:00",
                RecurType: "weekly",
                RecurDOW: "Sunday",
                RangeStart: seriesStart,
                RangeEnd: seriesEnd,
            }, 200);
        });

        cy.then(() => {
            cy.makePrivateAdminAPICall(
                "GET",
                `${VOLUNTEER_URL}/ministries/${ministryId}/schedules`,
                null,
                200,
            ).then((resp) => {
                const found = resp.body.schedules.find((s) => s.titleFilter === EVENT_TITLE);
                if (found) {
                    scheduleId = found.id;
                    return;
                }
                cy.makePrivateAdminAPICall(
                    "POST",
                    `${VOLUNTEER_URL}/ministries/${ministryId}/schedules`,
                    {
                        name: `${PREFIX} Coffee Bar — Sunday`,
                        linkMode: "event_type",
                        eventTypeId: CHURCH_SERVICE_TYPE,
                        titleFilter: EVENT_TITLE,
                        windowStart: seriesStart,
                        teamId,
                    },
                    201,
                ).then((created) => {
                    scheduleId = created.body.schedule.id;
                });
            });
        });

        cy.then(() => {
            // Requirement upsert and occurrence generation are both idempotent.
            for (const positionId of [posEspresso, posMilk]) {
                cy.makePrivateAdminAPICall(
                    "POST",
                    `${VOLUNTEER_URL}/schedules/${scheduleId}/requirements`,
                    { positionId, minCount: 1, maxCount: 1 },
                    [200, 201],
                );
            }
            // §2.17's optional third person: no gap, but a slot stays open.
            cy.makePrivateAdminAPICall(
                "POST",
                `${VOLUNTEER_URL}/schedules/${scheduleId}/requirements`,
                { positionId: posExpeditor, minCount: 0, maxCount: 1 },
                [200, 201],
            );
            cy.makePrivateAdminAPICall(
                "POST",
                `${VOLUNTEER_URL}/schedules/${scheduleId}/generate`,
                { through: seriesEnd },
                200,
            );
        });

        cy.then(() => {
            cy.makePrivateAdminAPICall(
                "GET",
                `${VOLUNTEER_URL}/occurrences?from=${seriesStart}&to=${seriesEnd}&ministryId=${ministryId}`,
                null,
                200,
            ).then((resp) => {
                expect(resp.body.occurrences.length).to.be.greaterThan(0);
                occurrenceId = resp.body.occurrences[0].id;
            });
        });
    });

    after(() => {
        clearAssignments();
        // The series is re-created every run; leaving it behind trips the row-count
        // guard, and an occurrence whose event is gone would be picked up next run.
        cy.dbQuery("DELETE FROM volunteer_occurrence_vocc WHERE vocc_vsch_ID = ?", [scheduleId]);
        cy.dbQuery(
            "DELETE FROM calendar_events WHERE event_id IN (SELECT event_id FROM events_event WHERE event_title = ?)",
            [EVENT_TITLE],
        );
        cy.dbQuery("DELETE FROM events_event WHERE event_title = ?", [EVENT_TITLE]);
    });

    describe("rendering (§5.5, §5.8)", () => {
        beforeEach(() => {
            clearAssignments();
            freshAdminLogin();
        });

        it("breadcrumbs link to the dashboard and the ministry page (not relative 404s)", () => {
        // Carl's review path: from /ministries/occurrences/{id} the "Ministries" and
        // ministry crumbs resolved relative to the page and 404'd. Breadcrumb URLs
        // must be root-relative.
        cy.visit(`/ministries/occurrences/${occurrenceId}`);
        cy.get(".breadcrumb a").each(($a) => {
            expect($a.attr("href"), $a.text()).to.match(/^\//);
        });
        cy.get(".breadcrumb a").contains("Ministries").click();
        cy.url().should("include", "/ministries/dashboard");
        cy.get("#volunteer-dashboard, .page-title").should("exist");
    });

    it("shows the header, the effective event time and the requirement cards", () => {
            cy.visit(occurrenceUrl());

            cy.get("#volunteer-occurrence").should("exist");
            cy.get("#occurrence-ministry").should("contain", MINISTRY_NAME);
            cy.get("#occurrence-ministry").should("contain", TEAM_NAME);
            // D4 made visible: the time comes from the linked event.
            cy.get("#occurrence-when").should("contain", "10:30");
            // In ChurchCRM's locale; the stored wall-clock value stays on the <time>.
            cy.get("#occurrence-when time[data-format='datetime']")
                .should("have.attr", "datetime")
                .and("match", /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/);
            cy.get("#occurrence-when").invoke("text").should("not.match", /\d{4}-\d{2}-\d{2}/);
            cy.get("#occurrence-event-link").should("have.attr", "href").and("include", "/event/view/");

            cy.get("#requirements-loading").should("not.be.visible");
            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"]`)
                .should("be.visible")
                .and("contain", POSITION_ESPRESSO);
            cy.get(`.volunteer-requirement[data-position-id="${posMilk}"]`).should("exist");
        });

        it("shows the gap count while a requirement is unfilled", () => {
            cy.visit(occurrenceUrl());

            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"] .requirement-counts`)
                .should("have.text", "Needs 1 more")
                .and("have.attr", "data-tone", "danger");
            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"] .requirement-detail`)
                .should("have.text", "0 of 1");
        });

        it("renders a first-class empty state for a position with nobody assigned", () => {
            cy.visit(occurrenceUrl());

            // Expeditor is never assigned by any test here, so its card is the
            // one empty state that cannot be disturbed by a leftover row.
            cy.get(`.volunteer-requirement[data-position-id="${posExpeditor}"] .volunteer-empty`)
                .should("be.visible");
            cy.get(`.volunteer-requirement[data-position-id="${posExpeditor}"] .requirement-counts`)
                .should("have.text", "Optional · up to 1 welcome")
                .and("have.attr", "data-tone", "secondary");
        });

        it("keeps a position name containing a double quote inside its attribute", () => {
            const name = `${PREFIX} Greeter "Lead" Backup`;
            cy.intercept("GET", "**/api/ministries/occurrences/*/staffing", (req) => {
                req.continue((res) => {
                    res.body.requirements.find((r) => r.positionId === posEspresso).positionName = name;
                });
            });

            cy.visit(occurrenceUrl());

            cy.get(`.volunteer-assign-btn[data-position-id="${posEspresso}"]`)
                .should("have.attr", "data-position-name", name)
                .and(($button) => {
                    expect($button[0].getAttributeNames()).to.have.members([
                        "type",
                        "class",
                        "data-position-id",
                        "data-position-name",
                    ]);
                });
        });

        it("renders the localized page strings, never a raw key", () => {
            cy.visit(occurrenceUrl());

            cy.get("#volunteer-occurrence").should("not.contain", "undefined");
            cy.contains("Assign").should("exist");
            cy.get("#swaps-card").should("exist");
        });

        it("shows the error block with a working retry when the API fails", () => {
            // ONE stateful intercept: fail the first call, let every later one through.
            // Registering a second cy.intercept for the same pattern is unreliable here
            // — both stay registered and which one answers is not worth depending on.
            let failed = false;
            cy.intercept("**/api/ministries/occurrences/*/staffing", (req) => {
                if (failed) {
                    req.continue();

                    return;
                }
                failed = true;
                req.reply({ statusCode: 500, body: { success: false, message: "boom" } });
            }).as("staffing");

            cy.visit(occurrenceUrl());
            cy.wait("@staffing");

            cy.get("#requirements-error").should("be.visible");
            cy.get("#requirements-error .volunteer-retry").should("be.visible");

            // Retry genuinely re-runs the load — §5.8 requires the button to work,
            // not merely to exist.
            cy.get("#requirements-error .volunteer-retry").click();
            cy.wait("@staffing");
            cy.get("#requirements-error").should("not.be.visible");
            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"]`).should("be.visible");
        });
    });

    describe("assigning through the eligible picker (§5.5)", () => {
        beforeEach(() => {
            clearAssignments();
            freshAdminLogin();
        });

        it("offers only qualified people and assigns the chosen one", () => {
            cy.visit(occurrenceUrl());

            // The picker is a TomSelect, so it is driven the way a coordinator drives
            // it: open the control and click an option. Its dropdown is mounted on
            // <body> (so a modal cannot clip it), which is why the option selector is
            // not scoped to the modal.
            openAssignPicker(posEspresso);
            cy.get(".ts-dropdown .option").should("have.length.greaterThan", 0);
            cy.get(".ts-dropdown .option").first().click();

            cy.get("#assign-save").click();

            cy.get("#volunteer-assign-modal").should("not.have.class", "show");
            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"] .volunteer-assignment-row[data-status="pending"]`)
                .should("have.length", 1);
            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"] .requirement-counts`)
                .should("have.text", "Full · 1 of 1")
                .and("have.attr", "data-tone", "warning");
            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"] .volunteer-status-badge`)
                .should("contain", "Pending");
        });

        it("warns — and does not block — when the person already serves another position (I7/D16)", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                `${VOLUNTEER_URL}/occurrences/${occurrenceId}/assignments`,
                { positionId: posEspresso, personId: POOL_MEMBER_A },
                201,
            );

            freshAdminLogin();
            cy.visit(occurrenceUrl());

            openAssignPicker(posMilk);
            cy.get("@eligible")
                .its("response.body.people")
                .then((people) => {
                    const person = people.find((p) => p.personId === POOL_MEMBER_A);
                    expect(person.conflictPositionName, "the eligible list carries the other position").to.eq(
                        POSITION_ESPRESSO,
                    );
                });
            cy.get(`.ts-dropdown .option[data-value="${POOL_MEMBER_A}"]`).should("be.visible").click();

            // A Tabler alert-warning, not a bootbox gate and not a server error.
            cy.get("#assign-conflict-warning")
                .should("be.visible")
                .and("have.class", "alert-warning")
                .and("contain", POSITION_ESPRESSO);

            cy.get("#assign-save").should("not.be.disabled").click();
            cy.get(`.volunteer-requirement[data-position-id="${posMilk}"] .volunteer-assignment-row[data-status="pending"]`)
                .should("have.length", 1);
        });

        it("links each assigned person to their person record", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                `${VOLUNTEER_URL}/occurrences/${occurrenceId}/assignments`,
                { positionId: posEspresso, personId: POOL_MEMBER_A },
                201,
            );

            freshAdminLogin();
            cy.visit(occurrenceUrl());

            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"] .volunteer-assignment-row a`)
                .first()
                .should("have.attr", "href")
                .and("include", `/people/view/${POOL_MEMBER_A}`);
        });

        it("records the volunteer as accepted when Record they accepted is ticked (#10528)", () => {
            cy.intercept("POST", "**/api/ministries/occurrences/*/assignments").as("assign");
            cy.visit(occurrenceUrl());

            openAssignPicker(posEspresso);
            cy.get("#assign-accepted").should("not.be.checked");
            cy.get(`.ts-dropdown .option[data-value="${POOL_MEMBER_A}"]`).should("be.visible").click();
            cy.get("#assign-accepted").check();
            cy.get("#assign-save").click();

            cy.wait("@assign").its("request.body").should("include", { personId: POOL_MEMBER_A, accepted: true });
            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"] .volunteer-assignment-row[data-status="accepted"]`)
                .should("have.length", 1);
            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"] .volunteer-status-badge`)
                .should("contain", "Accepted");

            openAssignPicker(posMilk);
            cy.get("#assign-accepted").should("not.be.checked");
        });
    });

    describe("row actions (§5.5, CR2)", () => {
        beforeEach(() => {
            clearAssignments();
            cy.makePrivateAdminAPICall(
                "POST",
                `${VOLUNTEER_URL}/occurrences/${occurrenceId}/assignments`,
                { positionId: posEspresso, personId: POOL_MEMBER_A },
                201,
            );
            freshAdminLogin();
        });

        it("uses the shared action-menu scaffold, not a volunteer-only one", () => {
            cy.visit(occurrenceUrl());

            cy.get(".volunteer-assignment-row .dropdown > button")
                .first()
                .should("have.attr", "data-bs-display", "static")
                .find("i.fa-ellipsis-vertical")
                .should("exist");
        });

        it("cancels an assignment behind a bootbox confirm and reopens the gap", () => {
            cy.visit(occurrenceUrl());

            cy.get(".volunteer-assignment-row .dropdown > button").first().click();
            cy.get('.dropdown-item[data-action="cancel"]').first().click();

            cy.get(".bootbox.modal").should("be.visible");
            cy.get(".bootbox .btn-primary, .bootbox .btn-danger").last().click();

            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"] .requirement-counts`)
                .should("have.text", "Needs 1 more")
                .and("have.attr", "data-tone", "danger");
            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"] .volunteer-status-badge`)
                .should("contain", "Canceled");
        });

        it("records a decline on the volunteer's behalf from the menu", () => {
            cy.visit(occurrenceUrl());

            cy.get(".volunteer-assignment-row .dropdown > button").first().click();
            cy.get('.dropdown-item[data-action="declined"]').first().click();
            cy.get(".bootbox.modal").should("be.visible");
            cy.get(".bootbox .btn-primary, .bootbox .btn-danger").last().click();

            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"] .volunteer-status-badge`)
                .should("contain", "Declined");
        });
    });

    // The "Assign everyone in the cart" button is gone, and so is the route behind
    // it: assigning is a per-person act with per-person eligibility rules (I1-I5),
    // so the bulk button half-succeeded and reported a list of reasons. The Cart
    // still feeds V2 on the ministry page, where it fills the volunteer pool.
    describe("the cart sink is gone from this page", () => {
        beforeEach(() => {
            clearAssignments();
            freshAdminLogin();
        });

        it("offers only Assign on a requirement card", () => {
            cy.visit(occurrenceUrl());

            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"]`).should("be.visible");
            cy.get(".volunteer-cart-assign").should("not.exist");
            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"] .card-footer button`)
                .should("have.length", 1)
                .and("contain", "Assign");
        });
    });

    describe("cancelling and restoring the occurrence (#10374)", () => {
        function setStatus(status) {
            cy.makePrivateAdminAPICall("POST", `${VOLUNTEER_URL}/occurrences/${occurrenceId}/status`, { status }, 200);
        }

        function outboxRows() {
            return cy
                .dbQuery("SELECT COUNT(*) AS n FROM volunteer_notification_vntf WHERE vntf_vocc_ID = ?", [occurrenceId])
                .then((result) => Number(result.rows[0].n));
        }

        function openMenu() {
            cy.get("#occurrence-actions .dropdown > button").should("have.attr", "data-bs-display", "static").click();
        }

        beforeEach(() => {
            clearAssignments();
            setStatus("scheduled");
        });

        after(() => {
            setStatus("scheduled");
        });

        it("cancels behind a confirm that names who is assigned and says nobody is told, then restores", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                `${VOLUNTEER_URL}/occurrences/${occurrenceId}/assignments`,
                { positionId: posEspresso, personId: POOL_MEMBER_A },
                201,
            );
            cy.makePrivateAdminAPICall(
                "POST",
                `${VOLUNTEER_URL}/occurrences/${occurrenceId}/assignments`,
                { positionId: posMilk, personId: POOL_MEMBER_A },
                201,
            );
            freshAdminLogin();
            cy.intercept("POST", `**/api/ministries/occurrences/${occurrenceId}/status`).as("status");
            cy.visit(occurrenceUrl());

            cy.get("#occurrence-status").should("contain", "Scheduled");
            openMenu();
            cy.get('#occurrence-actions .dropdown-item[data-action="occurrence-restore"]').should("not.exist");
            cy.get('#occurrence-actions .dropdown-item[data-action="occurrence-cancel"]').should("be.visible").click();

            cy.get(".bootbox.modal")
                .should("be.visible")
                .and("contain", "Cancel this occurrence")
                .and("contain", "Volunteers assigned: 1")
                .and("contain", "Canceling tells nobody: no email is sent.");
            cy.get("#occurrence-cancel-people li")
                .should("have.length", 1)
                .and("contain", "Herminia")
                .and("contain", POSITION_ESPRESSO)
                .and("contain", POSITION_MILK);

            outboxRows().then((before) => {
                cy.get(".bootbox .btn-danger").click();
                cy.wait("@status").its("request.body").should("deep.eq", { status: "cancelled" });
                cy.get("#occurrence-status").should("contain", "Canceled").and("have.class", "bg-red-lt");
                outboxRows().should("eq", before);
            });
            cy.get(`.volunteer-assign-btn[data-position-id="${posEspresso}"]`).should("be.disabled");
            cy.get(`.volunteer-requirement[data-position-id="${posEspresso}"] .volunteer-assignment-row[data-status="pending"]`)
                .should("have.length", 1);

            cy.reload();
            cy.get("#occurrence-status").should("contain", "Canceled");
            openMenu();
            cy.get('#occurrence-actions .dropdown-item[data-action="occurrence-cancel"]').should("not.exist");
            cy.get('#occurrence-actions .dropdown-item[data-action="occurrence-restore"]').should("be.visible").click();
            cy.get(".bootbox.modal").should("be.visible").and("contain", "Nobody is told: no email is sent.");
            cy.get(".bootbox .btn-primary").click();

            cy.wait("@status").its("request.body").should("deep.eq", { status: "scheduled" });
            cy.get("#occurrence-status").should("contain", "Scheduled").and("have.class", "bg-green-lt");
            cy.get(`.volunteer-assign-btn[data-position-id="${posEspresso}"]`).should("not.be.disabled");
        });

        it("says nobody is assigned, and changes nothing when the confirm is declined", () => {
            freshAdminLogin();
            cy.intercept("POST", `**/api/ministries/occurrences/${occurrenceId}/status`).as("status");
            cy.visit(occurrenceUrl());

            openMenu();
            cy.get('#occurrence-actions .dropdown-item[data-action="occurrence-cancel"]').click();
            cy.get(".bootbox.modal").should("be.visible").and("contain", "Nobody assigned yet");
            cy.get("#occurrence-cancel-people").should("not.exist");
            cy.get(".bootbox-cancel").click();
            cy.get("#occurrence-status").should("contain", "Scheduled");
            cy.get("@status.all").should("have.length", 0);
            cy.makePrivateAdminAPICall("GET", `${VOLUNTEER_URL}/occurrences/${occurrenceId}`, null, 200)
                .its("body.occurrence.status")
                .should("eq", "scheduled");
        });
    });

    describe("the swap queue (§5.5)", () => {
        beforeEach(() => {
            clearAssignments();
            freshAdminLogin();
        });

        it("shows its own empty state when nothing is proposed", () => {
            cy.visit(occurrenceUrl());
            cy.get("#swaps-empty").should("be.visible");
            cy.get("#swaps-loading").should("not.be.visible");
        });
    });
});
