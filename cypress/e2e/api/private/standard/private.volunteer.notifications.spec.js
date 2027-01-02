/// <reference types="cypress" />

/**
 * Volunteer v2 — the notification outbox and its drain (#9710, epic #9701).
 *
 * Normative sections of `docs/design/volunteer-v2.md`:
 * §2.14 (the outbox columns, the dedupe keys, the amended retry rule and what
 * `skipped` means), §3.4 (`VolunteerNotificationService`), §3.6 (the trigger
 * table, Reply-To resolution and the four-step drain), Appendix B
 * (`iVolunteerReminderLeadHours`, `iVolunteerGapAlertLeadHours`,
 * `sVolunteerGapAlertBatchTime`), Appendix C (the seven `BaseEmail`
 * subclasses) and §6.6 ("duplicate notification enqueue", which is what
 * `GET /api/ministries/assignments/{id}/notifications` exists for).
 *
 * #9709 built the ENQUEUE half: the real workflow already writes outbox rows at
 * every §3.6 trigger. This spec proves the other half — that those rows are
 * turned into mail, once, with the right content, and that a delivery failure
 * changes nothing about the assignment.
 *
 * What #9710 promises, and where each promise is proven:
 *
 *   "existing email infrastructure is reused"        → the delivery block: a real
 *        BaseEmail subclass through the real PHPMailer reaches Mailpit
 *   "duplicate notifications avoided on retry"       → the idempotency block
 *   "failed delivery does not corrupt assignment state" → the retry block: the
 *        assignment is re-read after five failures and is untouched
 *   "coordinator gap notifications are scoped"       → the trigger block
 *   "notification content is localized"              → every string is gettext();
 *        the body assertions read the rendered message, not a hard-coded one
 *
 * **The drain is driven through the real `POST /api/background/timerjobs`**, not
 * through a test-only endpoint — §7.2 says a coordinator drain endpoint is not
 * in the design, and driving the supported path is the only way to prove the
 * timer-job hook exists. #9724 rate limits that endpoint, so `drain()` clears
 * `sLastTimerJobsRunDateTime` first (the same bypass
 * `private.system.timerjobs.spec.js` uses) and asserts `ran: true`, so a
 * silently skipped run can never be mistaken for a drain that found nothing.
 *
 * **Mailpit is optional.** The `test` docker profile runs it; the `ci-root` and
 * `ci-subdir` profiles bring up no mail server at all. The delivery assertions
 * therefore skip themselves when `mail:available` says no — but every
 * outbox-state assertion (skipped / pending / failed / attempts) runs
 * everywhere, because those need no mail server to be meaningful.
 *
 * Cleanup runs in `before` as well as `after` (cypress-testing.md): an `after`
 * hook does not run when the runner crashes mid-spec.
 */

const EMAIL_ENABLED_URL = "/admin/api/system/config/bEnabledEmail";
const SMTP_HOST_URL = "/admin/api/system/config/sSMTPHost";
const LEAD_HOURS_URL = "/admin/api/system/config/iVolunteerReminderLeadHours";
const GAP_LEAD_HOURS_URL = "/admin/api/system/config/iVolunteerGapAlertLeadHours";
const BATCH_TIME_URL = "/admin/api/system/config/sVolunteerGapAlertBatchTime";
const BATCH_DATE_URL = "/admin/api/system/config/sLastVolunteerGapAlertBatchDate";
const DO_NOT_EMAIL_URL = "/admin/api/system/config/iDoNotEmailPropertyId";
/**
 * Read, never assumed (#9714). Every `BaseEmail` subject is prefixed with
 * `sChurchName`, and `private.admin.system.config.spec.js` sets that config to
 * "Example Church Name" to prove trimming and never restores it — so asserting
 * the seeded "Main St. Cathedral" passes in isolation and fails in a full-suite
 * run. The subject shape is what this spec is about; the church's name is not.
 */
const CHURCH_NAME_URL = "/admin/api/system/config/sChurchName";
const TIMERJOBS_LAST_RUN_URL =
    "/admin/api/system/config/sLastTimerJobsRunDateTime";

const ADMIN_KEY = "admin.api.key";
const COORDINATOR_KEY = "user.api.key";
const PLAINAUTH_KEY = "plainauth.api.key";
const SELFEDIT_KEY = 99;

const VOLUNTEER_URL = "/api/ministries";

const PERSON_COORDINATOR = 3; // tony.wade@example.com — coordinates ministry A
const PERSON_PLAIN = 900; // john.plainauth — no volunteer rights at all
const PERSON_VOLUNTEER = 99; // THE volunteer persona (D14), a member session

/** The people this spec puts in the ministry's own pool Group (D19). */
const POOL_MEMBER_A = 8; // herminia.bennett@example.com
const POOL_MEMBER_B = 9; // jean.williams@example.com
const POOL_MEMBER_C = 63; // julie.gregory@example.com — the "no email" case

const COORDINATOR_EMAIL = "tony.wade@example.com";
const MEMBER_A_EMAIL = "herminia.bennett@example.com";

/** A person property to borrow as the do-not-email marker (seed.sql, class 'p'). */
const DO_NOT_EMAIL_PROPERTY = 1;

const CHURCH_SERVICE_TYPE = 1; // seed.sql — weekly, Sunday, 10:30

const FIXTURE_PREFIX = "NTF9710";
const EVENT_TITLE = `${FIXTURE_PREFIX} Coffee Bar Service`;
const MINISTRY_NAME = `${FIXTURE_PREFIX} Coffee Bar`;
const ESPRESSO_NAME = `${FIXTURE_PREFIX} Espresso`;

let ministryA = 0;
let ministryB = 0;
let teamA = 0;
let posEspresso = 0;
let posMilk = 0;
let scheduleA = 0;
let occurrenceOne = 0;
let occurrenceTwo = 0;
let occurrenceOneStart = "";
let occurrenceTwoStart = "";
// `null` until the `before` hook has actually read them. A run whose fixture
// dies early must not let `after` "restore" an empty string over a real
// setting — SystemConfig::setValue() DELETES the row when the value equals the
// item's default, so a bogus restore of sSMTPHost silently disables email for
// every spec that runs afterwards.
let originalSmtpHost = null;
let originalLeadHours = null;
let originalGapLeadHours = null;
let originalBatchTime = null;
let originalDoNotEmail = null;
let churchName = "";
let seriesStart = "";
let seriesEnd = "";
let mailpitAvailable = false;

// ── helpers ────────────────────────────────────────────────────────────────

/** Run SQL and fail the test if the database rejected it. */
function dbOk(sql, params = []) {
    return cy.dbQuery(sql, params).then((result) => {
        if (result.error !== null) {
            throw new Error(
                `Unexpected SQL failure.\n  SQL: ${sql}\n  ${result.error.code}: ${result.error.message}`,
            );
        }
        return result.rows;
    });
}

/** A person id is a member, in their portal session; anything else names an API key. */
function api(key, method, url, body, expectedStatus = 200) {
    if (typeof key === "number") {
        return cy.makeMemberAPICall(key, method, url, body, expectedStatus);
    }
    return cy.makePrivateAPICall(Cypress.testEnv(key), method, url, body, expectedStatus);
}

function setConfig(url, value) {
    return cy.makePrivateAdminAPICall("POST", url, { value }, 200);
}

function readConfig(url) {
    return cy
        .makePrivateAdminAPICall("GET", url, null, 200)
        .then((resp) => resp.body.value ?? "");
}

/**
 * Run the timer jobs for real.
 *
 * #9724 rate limits `POST /api/background/timerjobs` to one run per
 * `iTimerJobsMinIntervalMinutes`, so the recorded last run is cleared first —
 * the bypass `private.system.timerjobs.spec.js` already uses, and the reason
 * this spec does not touch that interval setting itself (leaving it at its
 * default keeps the rate-limit regression spec honest). `ran` is asserted
 * because a skipped run and a drain that found nothing look identical from the
 * outbox.
 */
function drain() {
    setConfig(TIMERJOBS_LAST_RUN_URL, "");

    return cy
        .makePrivateAdminAPICall("POST", "/api/background/timerjobs", {}, 200)
        .then((resp) => {
            expect(resp.body.ran, "the rate limit must not swallow the drain").to
                .be.true;
        });
}

/** The administrator's "Run background jobs now": past the rate limit and today's daily runs. */
function runJobsNow() {
    return cy
        .makePrivateAdminAPICall("POST", "/api/background/timerjobs", { force: true }, 200)
        .then((resp) => {
            expect(resp.body.ran).to.be.true;
        });
}

/** Hours from now to a church wall-clock time; the browser runs in the church's zone. */
function hoursUntil(wallClock) {
    const [datePart, timePart] = wallClock.split(" ");
    const [y, mo, d] = datePart.split("-").map(Number);
    const [h, mi, s] = timePart.split(":").map(Number);

    return (new Date(y, mo - 1, d, h, mi, s).getTime() - Date.now()) / 3600000;
}

/** `YYYY-MM-DD`, `offsetDays` from today. */
function isoDate(offsetDays) {
    const d = new Date();
    d.setHours(12, 0, 0, 0);
    d.setDate(d.getDate() + offsetDays);
    const pad = (n) => String(n).padStart(2, "0");
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

/** Days from today to the next occurrence of `dow` (0 = Sunday). Never 0. */
function daysToNext(dow) {
    const today = new Date().getDay();
    return ((dow - today + 7) % 7) || 7;
}

/**
 * `start` minus `leadHours`, as the naive wall-clock string the outbox stores.
 *
 * Parsed and formatted by hand rather than through `new Date(...)` maths on a
 * space-separated string: the occurrence start is wall-clock in `sTimeZone`
 * (timezone-handling.md), and letting the browser's zone near it is exactly how
 * a one-hour drift gets asserted as correct.
 */
function minusHours(wallClock, leadHours) {
    const [datePart, timePart] = wallClock.split(" ");
    const [y, mo, d] = datePart.split("-").map(Number);
    const [h, mi, s] = timePart.split(":").map(Number);
    const asUtc = Date.UTC(y, mo - 1, d, h, mi, s) - leadHours * 3600 * 1000;
    const out = new Date(asUtc);
    const pad = (n) => String(n).padStart(2, "0");

    return (
        `${out.getUTCFullYear()}-${pad(out.getUTCMonth() + 1)}-${pad(out.getUTCDate())}` +
        ` ${pad(out.getUTCHours())}:${pad(out.getUTCMinutes())}:${pad(out.getUTCSeconds())}`
    );
}

function assign(key, occurrenceId, positionId, personId, extra = {}, status = 201) {
    return api(
        key,
        "POST",
        `${VOLUNTEER_URL}/occurrences/${occurrenceId}/assignments`,
        { positionId, personId, ...extra },
        status,
    ).then((resp) => resp.body.assignment);
}

/** The outbox through the read endpoint this issue adds (§6.6). */
function notifications(assignmentId, key = ADMIN_KEY, status = 200) {
    return api(
        key,
        "GET",
        `${VOLUNTEER_URL}/assignments/${assignmentId}/notifications`,
        null,
        status,
    );
}

/** The outbox row straight from the table — the columns the API does not expose. */
function outboxRow(dedupeKey) {
    return dbOk(
        `SELECT vntf_ID, vntf_Type, vntf_Channel, vntf_per_ID, vntf_Status,
                vntf_Attempts, vntf_LastError, vntf_SentDate, vntf_LastAttemptDate,
                vntf_ScheduledFor, vntf_vasg_ID, vntf_vocc_ID
           FROM volunteer_notification_vntf
          WHERE vntf_DedupeKey = ?`,
        [dedupeKey],
    ).then((rows) => {
        expect(rows, `outbox row ${dedupeKey}`).to.have.length(1);
        return rows[0];
    });
}

function outboxRowsOfType(type) {
    return dbOk(
        `SELECT vntf_ID, vntf_DedupeKey, vntf_Status, vntf_per_ID, vntf_ScheduledFor
           FROM volunteer_notification_vntf vntf
           LEFT JOIN volunteer_occurrence_vocc vocc ON vocc.vocc_ID = vntf.vntf_vocc_ID
           LEFT JOIN volunteer_schedule_vsch vsch ON vsch.vsch_ID = vocc.vocc_vsch_ID
           LEFT JOIN volunteer_ministry_vmin vmin ON vmin.vmin_ID = vsch.vsch_vmin_ID
          WHERE vntf.vntf_Type = ? AND vmin.vmin_Name LIKE ?`,
        [type, `${FIXTURE_PREFIX}%`],
    );
}

/** Force outbox columns the API deliberately cannot write (§2.14's retry counter). */
function forceOutbox(dedupeKey, assignments) {
    const sets = Object.keys(assignments)
        .map((column) => `${column} = ?`)
        .join(", ");

    return dbOk(
        `UPDATE volunteer_notification_vntf SET ${sets} WHERE vntf_DedupeKey = ?`,
        [...Object.values(assignments), dedupeKey],
    );
}

// ── Mailpit ────────────────────────────────────────────────────────────────

function clearMail() {
    return cy.task("mail:clear");
}

/** Every stored message, newest first. `[]` when Mailpit is not running. */
function listMail() {
    return cy.task("mail:list", { limit: 100 }).then((result) => {
        if (!result.ok) {
            return [];
        }
        return result.body.messages || [];
    });
}

/**
 * The one delivered message addressed to `address`, in full (Text/HTML/ReplyTo).
 *
 * `subjectFragment` narrows it when a single drain legitimately sends the same
 * person more than one message — a volunteer's decline both alerts the
 * coordinator AND opens a gap on the occurrence, so that coordinator receives a
 * `decline_alert` and a `gap_alert` from the same run (§3.6). Matching on the
 * address alone would make that correct behaviour look like a duplicate.
 */
function mailTo(address, subjectFragment = null) {
    return listMail().then((messages) => {
        const matches = messages.filter(
            (message) =>
                (message.To || []).some(
                    (to) => (to.Address || "").toLowerCase() === address.toLowerCase(),
                ) &&
                (subjectFragment === null ||
                    (message.Subject || "")
                        .toLowerCase()
                        .includes(subjectFragment.toLowerCase())),
        );
        expect(
            matches,
            `one delivered message addressed to ${address}` +
                (subjectFragment === null ? "" : ` about "${subjectFragment}"`),
        ).to.have.length(1);

        return cy.task("mail:get", { id: matches[0].ID }).then((result) => {
            expect(result.ok, `reading message ${matches[0].ID}`).to.be.true;
            return result.body;
        });
    });
}

/**
 * Skip the calling test when the stack has no mail server.
 *
 * Delivery cannot be asserted without one, and refusing to run is honest where
 * pretending the absence is a pass is not. Everything that can be proven from
 * the outbox alone is asserted outside these guarded tests.
 */
function requireMailpit(ctx) {
    if (!mailpitAvailable) {
        ctx.skip();
    }
}

// ── cleanup ────────────────────────────────────────────────────────────────

function cleanupWorkflowRows() {
    const scoped = `
        JOIN volunteer_occurrence_vocc vocc ON vocc.vocc_ID = vasg.vasg_vocc_ID
        JOIN volunteer_schedule_vsch vsch ON vsch.vsch_ID = vocc.vocc_vsch_ID
        JOIN volunteer_ministry_vmin vmin ON vmin.vmin_ID = vsch.vsch_vmin_ID
       WHERE vmin.vmin_Name LIKE ?`;

    dbOk(
        `DELETE vntf FROM volunteer_notification_vntf vntf
           JOIN volunteer_assignment_vasg vasg ON vasg.vasg_ID = vntf.vntf_vasg_ID
           ${scoped}`,
        [`${FIXTURE_PREFIX}%`],
    );
    dbOk(
        `DELETE vntf FROM volunteer_notification_vntf vntf
           JOIN volunteer_occurrence_vocc vocc ON vocc.vocc_ID = vntf.vntf_vocc_ID
           JOIN volunteer_schedule_vsch vsch ON vsch.vsch_ID = vocc.vocc_vsch_ID
           JOIN volunteer_ministry_vmin vmin ON vmin.vmin_ID = vsch.vsch_vmin_ID
          WHERE vmin.vmin_Name LIKE ?`,
        [`${FIXTURE_PREFIX}%`],
    );
    dbOk(
        `DELETE vswp FROM volunteer_swap_vswp vswp
           JOIN volunteer_assignment_vasg vasg ON vasg.vasg_ID = vswp.vswp_vasg_ID
           ${scoped}`,
        [`${FIXTURE_PREFIX}%`],
    );
    dbOk(
        `DELETE vrsp FROM volunteer_response_vrsp vrsp
           JOIN volunteer_assignment_vasg vasg ON vasg.vasg_ID = vrsp.vrsp_vasg_ID
           ${scoped}`,
        [`${FIXTURE_PREFIX}%`],
    );
    dbOk(
        `UPDATE volunteer_assignment_vasg vasg ${scoped.replace("WHERE", "SET vasg.vasg_Replaces_vasg_ID = NULL WHERE")}`,
        [`${FIXTURE_PREFIX}%`],
    );
    dbOk(`DELETE vasg FROM volunteer_assignment_vasg vasg ${scoped}`, [
        `${FIXTURE_PREFIX}%`,
    ]);
}

function cleanupFixtures() {
    cleanupWorkflowRows();

    dbOk(
        `DELETE vreq FROM volunteer_requirement_vreq vreq
           JOIN volunteer_schedule_vsch vsch ON vsch.vsch_ID = vreq.vreq_vsch_ID
           JOIN volunteer_ministry_vmin vmin ON vmin.vmin_ID = vsch.vsch_vmin_ID
          WHERE vmin.vmin_Name LIKE ?`,
        [`${FIXTURE_PREFIX}%`],
    );
    dbOk(
        `DELETE vreq FROM volunteer_requirement_vreq vreq
           JOIN volunteer_occurrence_vocc vocc ON vocc.vocc_ID = vreq.vreq_vocc_ID
           JOIN volunteer_schedule_vsch vsch ON vsch.vsch_ID = vocc.vocc_vsch_ID
           JOIN volunteer_ministry_vmin vmin ON vmin.vmin_ID = vsch.vsch_vmin_ID
          WHERE vmin.vmin_Name LIKE ?`,
        [`${FIXTURE_PREFIX}%`],
    );
    dbOk(
        `DELETE vocc FROM volunteer_occurrence_vocc vocc
           JOIN volunteer_schedule_vsch vsch ON vsch.vsch_ID = vocc.vocc_vsch_ID
           JOIN volunteer_ministry_vmin vmin ON vmin.vmin_ID = vsch.vsch_vmin_ID
          WHERE vmin.vmin_Name LIKE ?`,
        [`${FIXTURE_PREFIX}%`],
    );
    dbOk(
        `DELETE vsch FROM volunteer_schedule_vsch vsch
           JOIN volunteer_ministry_vmin vmin ON vmin.vmin_ID = vsch.vsch_vmin_ID
          WHERE vmin.vmin_Name LIKE ?`,
        [`${FIXTURE_PREFIX}%`],
    );
    dbOk(
        `DELETE vqal FROM volunteer_qualification_vqal vqal
           JOIN volunteer_position_vpos vpos ON vpos.vpos_ID = vqal.vqal_vpos_ID
           JOIN volunteer_ministry_vmin vmin ON vmin.vmin_ID = vpos.vpos_vmin_ID
          WHERE vmin.vmin_Name LIKE ?`,
        [`${FIXTURE_PREFIX}%`],
    );
    dbOk(
        `DELETE vpos FROM volunteer_position_vpos vpos
           JOIN volunteer_ministry_vmin vmin ON vmin.vmin_ID = vpos.vpos_vmin_ID
          WHERE vmin.vmin_Name LIKE ?`,
        [`${FIXTURE_PREFIX}%`],
    );
    // D19: the pool is the ministry's own Group, and `grp_ministry_id` is ON DELETE
    // SET NULL — so the group and its memberships go BEFORE the ministry row, or the
    // installation is left with an orphan group nobody recognises.
    dbOk(
        `DELETE r FROM person2group2role_p2g2r r
           JOIN group_grp g ON g.grp_ID = r.p2g2r_grp_ID
           JOIN volunteer_ministry_vmin m ON m.vmin_ID = g.grp_ministry_id
          WHERE m.vmin_Name LIKE ?`,
        [`${FIXTURE_PREFIX}%`],
    );
    dbOk(
        `DELETE g FROM group_grp g
           JOIN volunteer_ministry_vmin m ON m.vmin_ID = g.grp_ministry_id
          WHERE m.vmin_Name LIKE ?`,
        [`${FIXTURE_PREFIX}%`],
    );
    dbOk(
        `DELETE vtem FROM volunteer_team_vtem vtem
           JOIN volunteer_ministry_vmin vmin ON vmin.vmin_ID = vtem.vtem_vmin_ID
          WHERE vmin.vmin_Name LIKE ?`,
        [`${FIXTURE_PREFIX}%`],
    );
    dbOk(`DELETE FROM volunteer_scope_vscp WHERE vscp_per_ID IN (?, ?)`, [
        PERSON_COORDINATOR,
        PERSON_PLAIN,
    ]);
    // #9869: a ministry created through the API now comes with its own calendar,
    // named after the ministry. `calendars.ministry_id` is ON DELETE SET NULL, so
    // deleting the ministry row directly would leave the calendar behind as an
    // unowned church calendar. It goes first, matched on the same prefix.
    dbOk(`DELETE FROM calendars WHERE name LIKE ?`, [
        `${FIXTURE_PREFIX}%`,
    ]);
    dbOk(`DELETE FROM volunteer_ministry_vmin WHERE vmin_Name LIKE ?`, [
        `${FIXTURE_PREFIX}%`,
    ]);
    dbOk(`DELETE FROM events_event WHERE event_title LIKE ?`, [`${EVENT_TITLE}%`]);
    // Anything this spec borrowed from a seeded person is put back by hand.
    dbOk(`DELETE FROM record2property_r2p WHERE r2p_pro_ID = ? AND r2p_record_ID IN (?, ?)`, [
        DO_NOT_EMAIL_PROPERTY,
        POOL_MEMBER_A,
        POOL_MEMBER_B,
    ]);
}

function createMinistry(name) {
    return api(ADMIN_KEY, "POST", `${VOLUNTEER_URL}/ministries`, {
        name: `${FIXTURE_PREFIX} ${name}`,
        description: "volunteer v2 notification fixture",
    }, 201).then((resp) => resp.body.ministry.id);
}

function createTeam(ministryId, name) {
    return api(ADMIN_KEY, "POST", `${VOLUNTEER_URL}/ministries/${ministryId}/teams`, {
        name: `${FIXTURE_PREFIX} ${name}`,
        description: "volunteer v2 notification fixture",
    }, 201).then((resp) => resp.body.team.id);
}

/**
 * The team a ministry was born with.
 *
 * Every ministry is created with one team already in it, named "{Ministry} Team",
 * so this fixture adopts that team instead of creating a second one with the same
 * name — which the API now answers 409 to, correctly.
 */
function defaultTeam(ministryId) {
    return api(ADMIN_KEY, "GET", `${VOLUNTEER_URL}/ministries/${ministryId}`, null, 200).then(
        (resp) => resp.body.teams[0].id,
    );
}

function createPosition(ministryId, teamId, name, order) {
    return api(ADMIN_KEY, "POST", `${VOLUNTEER_URL}/ministries/${ministryId}/positions`, {
        name: `${FIXTURE_PREFIX} ${name}`,
        description: "volunteer v2 notification fixture",
        teamId,
        order,
    }, 201).then((resp) => resp.body.position.id);
}

function qualify(positionId, personId) {
    return api(
        ADMIN_KEY,
        "POST",
        `${VOLUNTEER_URL}/positions/${positionId}/qualifications`,
        { personId, notes: "" },
        201,
    );
}

function upsertRequirement(scheduleId, positionId, minCount, maxCount) {
    return api(
        ADMIN_KEY,
        "POST",
        `${VOLUNTEER_URL}/schedules/${scheduleId}/requirements`,
        { positionId, minCount, maxCount },
        [200, 201],
    );
}

function resetWorkflow() {
    cleanupWorkflowRows();
    clearMail();
    dbOk("DELETE FROM volunteer_scope_vscp WHERE vscp_per_ID = ?", [PERSON_PLAIN]);
}

// ── fixture ────────────────────────────────────────────────────────────────

before(() => {
    cy.rememberTestEnv(["admin.api.key", "user.api.key", "plainauth.api.key"]);
    cy.useChurchTimeZone();
});

after(() => {
    cy.useHostTimeZone();
});

describe("Volunteer v2 — the notification outbox and its drain (#9710, epic #9701)", () => {
    before(() => {
        cy.task("mail:available").then((result) => {
            mailpitAvailable = result.available;
            cy.log(
                result.available
                    ? `Mailpit reachable at ${result.url}`
                    : `Mailpit NOT reachable at ${result.url} (${result.error}) — delivery assertions will skip`,
            );
        });

        readConfig(SMTP_HOST_URL).then((value) => {
            originalSmtpHost = value;
        });
        readConfig(LEAD_HOURS_URL).then((value) => {
            originalLeadHours = value;
        });
        readConfig(GAP_LEAD_HOURS_URL).then((value) => {
            originalGapLeadHours = value;
        });
        readConfig(BATCH_TIME_URL).then((value) => {
            originalBatchTime = value;
        });
        readConfig(DO_NOT_EMAIL_URL).then((value) => {
            originalDoNotEmail = value;
        });
        readConfig(CHURCH_NAME_URL).then((value) => {
            churchName = value || "";
        });

        setConfig(EMAIL_ENABLED_URL, "1");
        // Reminders and gap alerts are opt-in per test: a lead of 0 means "schedule
        // none", so a fixture occurrence that happens to fall inside the default 48
        // hours cannot seed rows into an unrelated assertion.
        setConfig(LEAD_HOURS_URL, "0");
        setConfig(GAP_LEAD_HOURS_URL, "0");
        setConfig(DO_NOT_EMAIL_URL, String(DO_NOT_EMAIL_PROPERTY));

        cleanupFixtures();

        createMinistry("Coffee Bar").then((id) => {
            ministryA = id;
        });
        createMinistry("Sound Booth").then((id) => {
            ministryB = id;
        });

        cy.then(() => {
            defaultTeam(ministryA).then((id) => {
                teamA = id;
            });
        });

        cy.then(() => {
            createPosition(ministryA, teamA, "Espresso", 1).then((id) => {
                posEspresso = id;
            });
            createPosition(ministryA, teamA, "Milk Station", 2).then((id) => {
                posMilk = id;
            });
        });

        // D19: the ministry came with its own pool Group, empty. Filled through the
        // API — there is no /api/groups write to work around any more.
        cy.then(() => {
            for (const personId of [
                POOL_MEMBER_A,
                POOL_MEMBER_B,
                POOL_MEMBER_C,
                PERSON_VOLUNTEER,
            ]) {
                api(
                    ADMIN_KEY,
                    "POST",
                    `${VOLUNTEER_URL}/ministries/${ministryA}/pool/${personId}`,
                    null,
                    [200, 201],
                );
            }
        });

        cy.then(() => {
            qualify(posEspresso, POOL_MEMBER_A);
            qualify(posEspresso, POOL_MEMBER_B);
            qualify(posEspresso, POOL_MEMBER_C);
            qualify(posEspresso, PERSON_VOLUNTEER);
            qualify(posMilk, POOL_MEMBER_A);
            qualify(posMilk, POOL_MEMBER_B);
        });

        cy.then(() => {
            seriesStart = isoDate(daysToNext(0));
            seriesEnd = isoDate(daysToNext(0) + 14);

            api(ADMIN_KEY, "POST", "/api/events/repeat", {
                Title: EVENT_TITLE,
                Type: CHURCH_SERVICE_TYPE,
                StartTime: "10:30:00",
                EndTime: "11:45:00",
                RecurType: "weekly",
                RecurDOW: "Sunday",
                RangeStart: seriesStart,
                RangeEnd: seriesEnd,
            }, 200).then((resp) => {
                expect(resp.body.eventIds.length).to.eq(3);
            });
        });

        cy.then(() => {
            api(ADMIN_KEY, "POST", `${VOLUNTEER_URL}/ministries/${ministryA}/schedules`, {
                name: `${FIXTURE_PREFIX} Coffee Bar — Sunday`,
                linkMode: "event_type",
                eventTypeId: CHURCH_SERVICE_TYPE,
                titleFilter: EVENT_TITLE,
                windowStart: seriesStart,
                teamId: teamA,
            }, 201).then((resp) => {
                scheduleA = resp.body.schedule.id;
            });
        });

        cy.then(() => {
            upsertRequirement(scheduleA, posEspresso, 1, 1);
            upsertRequirement(scheduleA, posMilk, 1, 1);
        });

        cy.then(() => {
            api(ADMIN_KEY, "POST", `${VOLUNTEER_URL}/schedules/${scheduleA}/generate`, {
                through: seriesEnd,
            }, 200);
        });

        cy.then(() => {
            api(
                ADMIN_KEY,
                "GET",
                `${VOLUNTEER_URL}/occurrences?from=${seriesStart}&to=${seriesEnd}&ministryId=${ministryA}`,
            ).then((resp) => {
                const rows = resp.body.occurrences;
                expect(rows.length).to.be.greaterThan(1);
                occurrenceOne = rows[0].id;
                occurrenceOneStart = rows[0].start;
                occurrenceTwo = rows[1].id;
                occurrenceTwoStart = rows[1].start;
            });
        });

        // Person 3 coordinates Coffee Bar and nothing else — this is also the person
        // §3.6's Reply-To resolution must land on, since the schedule's team has no
        // leader of its own.
        cy.then(() => {
            api(ADMIN_KEY, "POST", `${VOLUNTEER_URL}/scopes`, {
                personId: PERSON_COORDINATOR,
                scopeType: "ministry",
                scopeId: ministryA,
            }, [200, 201]);
        });
    });

    /** Put a setting back only if this run got far enough to learn what it was. */
    function restoreConfig(url, captured) {
        if (captured === null) {
            return;
        }
        setConfig(url, captured);
    }

    after(() => {
        cleanupFixtures();
        setConfig(EMAIL_ENABLED_URL, "1");
        restoreConfig(SMTP_HOST_URL, originalSmtpHost);
        restoreConfig(LEAD_HOURS_URL, originalLeadHours);
        restoreConfig(GAP_LEAD_HOURS_URL, originalGapLeadHours);
        restoreConfig(BATCH_TIME_URL, originalBatchTime);
        setConfig(BATCH_DATE_URL, "");
        restoreConfig(DO_NOT_EMAIL_URL, originalDoNotEmail);
        clearMail();
    });

    // ───────────────────────────────────────────────────────────────────────────

    describe("Volunteer v2 — outbox enqueue is idempotent (§2.14, §6.6)", () => {
        beforeEach(resetWorkflow);

        it("notifying twice reuses the one row, and the read endpoint shows one", () => {
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A).then(
                (assignment) => {
                    const url = `${VOLUNTEER_URL}/assignments/${assignment.id}/notify`;

                    api(COORDINATOR_KEY, "POST", url, {}).then((first) => {
                        // assign() already enqueued it, so even the first explicit
                        // notify finds the existing row — that IS the dedupe key
                        // doing its job (§2.14).
                        expect(first.body.created).to.be.false;

                        api(COORDINATOR_KEY, "POST", url, {}).then((second) => {
                            expect(second.body.created).to.be.false;
                            expect(second.body.notification.id).to.eq(
                                first.body.notification.id,
                            );
                        });
                    });

                    notifications(assignment.id).then((resp) => {
                        expect(resp.body.notifications).to.have.length(1);
                        const row = resp.body.notifications[0];
                        expect(row.type).to.eq("assignment");
                        expect(row.channel).to.eq("email");
                        expect(row.status).to.eq("pending");
                        expect(row.attempts).to.eq(0);
                        expect(row.personId).to.eq(POOL_MEMBER_A);
                        expect(row.dedupeKey).to.eq(
                            `assignment:${assignment.id}:${POOL_MEMBER_A}`,
                        );
                    });
                },
            );
        });

        it("?force=1 re-arms the same row rather than adding a second", () => {
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A).then(
                (assignment) => {
                    const key = `assignment:${assignment.id}:${POOL_MEMBER_A}`;
                    forceOutbox(key, { vntf_Status: "sent", vntf_Attempts: 2 });

                    api(
                        COORDINATOR_KEY,
                        "POST",
                        `${VOLUNTEER_URL}/assignments/${assignment.id}/notify?force=1`,
                        {},
                    );

                    notifications(assignment.id).then((resp) => {
                        expect(resp.body.notifications).to.have.length(1);
                        expect(resp.body.notifications[0].status).to.eq("pending");
                        expect(resp.body.notifications[0].attempts).to.eq(0);
                    });
                },
            );
        });

        it("a drained row is not re-sent by the next drain", function () {
            requireMailpit(this);

            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A).then(
                (assignment) => {
                    const key = `assignment:${assignment.id}:${POOL_MEMBER_A}`;

                    drain();
                    outboxRow(key).then((row) => {
                        expect(row.vntf_Status).to.eq("sent");
                    });
                    listMail().then((messages) => {
                        expect(messages).to.have.length(1);
                    });

                    drain();
                    listMail().then((messages) => {
                        expect(
                            messages,
                            "a sent row is never re-selected (§3.6 step 1)",
                        ).to.have.length(1);
                    });
                },
            );
        });
    });

    describe("Volunteer v2 — the drain delivers (§3.6, Appendix C)", () => {
        beforeEach(resetWorkflow);

        it("sends the assignment mail with the position, the ministry and the coordinator Reply-To", function () {
            requireMailpit(this);

            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A).then(
                (assignment) => {
                    drain();

                    outboxRow(`assignment:${assignment.id}:${POOL_MEMBER_A}`).then(
                        (row) => {
                            expect(row.vntf_Status).to.eq("sent");
                            expect(row.vntf_SentDate).to.not.be.null;
                            expect(row.vntf_LastError).to.be.null;
                        },
                    );

                    mailTo(MEMBER_A_EMAIL).then((message) => {
                        // The sender name is the church, so the subject does not repeat it.
                        expect(message.Subject).to.not.contain(`${churchName}:`);
                        expect(message.Subject.toLowerCase()).to.contain("serve");

                        const body = `${message.Text || ""}\n${message.HTML || ""}`;
                        expect(body, "the position name").to.contain(ESPRESSO_NAME);
                        expect(body, "the ministry name").to.contain(MINISTRY_NAME);
                        expect(body, "the church wall-clock time").to.contain("10:30 AM");
                        // The CTA points into the Member Portal since #9867 — that is
                        // where a volunteer's schedule is.
                        expect(body, "the CTA into my schedule").to.contain(
                            "/portal/volunteer/schedule",
                        );

                        // N10 / CR6: replies reach the coordinator, not the office.
                        const replyTo = (message.ReplyTo || []).map((r) => r.Address);
                        expect(replyTo).to.deep.eq([COORDINATOR_EMAIL]);
                        // The From stays the church address (BaseEmail.php).
                        expect(message.From.Address).to.eq("demo@churchcrm.io");
                    });
                },
            );
        });

        it("alerts every coordinator when a VOLUNTEER declines, and nobody when the coordinator records it", function () {
            requireMailpit(this);

            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, PERSON_VOLUNTEER).then(
                (assignment) => {
                    api(
                        SELFEDIT_KEY,
                        "POST",
                        `${VOLUNTEER_URL}/me/assignments/${assignment.id}/respond`,
                        { response: "declined", comment: "Out of town that weekend" },
                    );

                    drain();

                    outboxRow(
                        `decline_alert:${assignment.id}:${PERSON_COORDINATOR}`,
                    ).then((row) => {
                        expect(row.vntf_Status).to.eq("sent");
                    });

                    mailTo(COORDINATOR_EMAIL, "declined").then((message) => {
                        const body = `${message.Text || ""}\n${message.HTML || ""}`;
                        expect(body, "who declined").to.contain("Amanda");
                        expect(body, "the reason they gave").to.contain(
                            "Their reason: Out of town that weekend",
                        );
                        expect(body, "nobody has taken the slot yet").to.not.contain(
                            "now assigned to",
                        );
                        expect(body, "the position still short").to.contain(
                            ESPRESSO_NAME,
                        );
                        expect(body, "the gap link").to.contain("/ministries/occurrences/");
                        expect(body, "how many are still needed").to.contain(
                            "Volunteers still needed for this position: 1",
                        );
                        expect(body, "the slot is open").to.contain("Fill this gap");
                        // §3.6: a coordinator-facing decline alert replies to the
                        // volunteer who declined.
                        const replyTo = (message.ReplyTo || []).map((r) => r.Address);
                        expect(replyTo).to.deep.eq(["amanda.black@example.com"]);
                    });

                    // The same decline also opened a gap, so the coordinator gets the
                    // occurrence-scoped alert too — and THAT one carries no Reply-To,
                    // because it names no single volunteer (§3.6).
                    outboxRowsOfType("gap_alert").then((rows) => {
                        expect(rows).to.have.length(1);
                        expect(rows[0].vntf_Status).to.eq("sent");
                        expect(Number(rows[0].vntf_per_ID)).to.eq(PERSON_COORDINATOR);
                    });

                    mailTo(COORDINATOR_EMAIL, "still need to be filled").then(
                        (message) => {
                            expect(message.ReplyTo || []).to.have.length(0);
                            const body = `${message.Text || ""}\n${message.HTML || ""}`;
                            expect(body, "which positions are short").to.contain(
                                ESPRESSO_NAME,
                            );
                            expect(body, "Espresso and Milk Station").to.contain(
                                "Volunteers still needed for this occurrence: 2",
                            );
                            expect(body).to.contain("Fill this gap");
                        },
                    );
                },
            );
        });

        it("links a team leader without Manage My Ministries to the portal's copy of the date", function () {
            requireMailpit(this);

            api(ADMIN_KEY, "POST", `${VOLUNTEER_URL}/scopes`, {
                personId: PERSON_PLAIN,
                scopeType: "team",
                scopeId: teamA,
            }, [200, 201]).then(() => {
                assign(COORDINATOR_KEY, occurrenceOne, posEspresso, PERSON_VOLUNTEER).then((assignment) => {
                    api(SELFEDIT_KEY, "POST", `${VOLUNTEER_URL}/me/assignments/${assignment.id}/respond`, {
                        response: "declined",
                    });
                    drain();

                    mailTo("john.plainauth@example.com", "declined").then((message) => {
                        const body = `${message.Text || ""}\n${message.HTML || ""}`;
                        expect(body).to.contain(`/portal/teams/${teamA}/occurrences/${occurrenceOne}`);
                        expect(body).to.not.contain("/ministries/occurrences/");
                    });
                });
            });
        });

        it("escapes the decline reason in the mailed alert", function () {
            requireMailpit(this);

            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, PERSON_VOLUNTEER).then(
                (assignment) => {
                    api(
                        SELFEDIT_KEY,
                        "POST",
                        `${VOLUNTEER_URL}/me/assignments/${assignment.id}/respond`,
                        { response: "declined", comment: "<b>Away</b> & busy" },
                    );

                    drain();

                    mailTo(COORDINATOR_EMAIL, "declined").then((message) => {
                        // The API strips the tags on input; the template escapes the rest.
                        expect(message.HTML).to.contain("Their reason: Away &amp; busy");
                        expect(message.HTML).to.not.contain("<b>Away</b>");
                    });
                },
            );
        });

        it("skips the decline alert when the volunteer signs back up before it is sent", () => {
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, PERSON_VOLUNTEER).then(
                (assignment) => {
                    api(
                        SELFEDIT_KEY,
                        "POST",
                        `${VOLUNTEER_URL}/me/assignments/${assignment.id}/respond`,
                        { response: "declined" },
                    );
                    api(
                        SELFEDIT_KEY,
                        "POST",
                        `${VOLUNTEER_URL}/me/signup`,
                        { occurrenceId: occurrenceOne, positionId: posEspresso },
                        201,
                    );

                    drain();

                    notifications(assignment.id).then((resp) => {
                        const alerts = resp.body.notifications.filter(
                            (row) => row.type === "decline_alert",
                        );
                        expect(alerts).to.have.length.greaterThan(0);
                        for (const alert of alerts) {
                            expect(alert.status).to.eq("skipped");
                            expect(alert.lastError).to.eq(
                                "the volunteer is back on this position",
                            );
                        }
                    });
                    listMail().then((messages) => {
                        const declined = messages.filter((message) =>
                            (message.Subject || "").toLowerCase().includes("declined"),
                        );
                        expect(declined).to.have.length(0);
                    });
                },
            );
        });

        it("sends the decline alert again when the volunteer declines after signing back up", function () {
            requireMailpit(this);

            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, PERSON_VOLUNTEER).then(
                (assignment) => {
                    const respond = (comment) =>
                        api(
                            SELFEDIT_KEY,
                            "POST",
                            `${VOLUNTEER_URL}/me/assignments/${assignment.id}/respond`,
                            { response: "declined", comment },
                        );
                    const declineAlerts = () =>
                        notifications(assignment.id).then((resp) =>
                            resp.body.notifications.filter((row) => row.type === "decline_alert"),
                        );

                    respond("First answer");
                    api(
                        SELFEDIT_KEY,
                        "POST",
                        `${VOLUNTEER_URL}/me/signup`,
                        { occurrenceId: occurrenceOne, positionId: posEspresso },
                        201,
                    );
                    drain();
                    declineAlerts().then((alerts) => {
                        expect(alerts.map((row) => row.status)).to.include("skipped");
                    });

                    respond("Second answer");
                    declineAlerts().then((alerts) => {
                        expect(alerts.map((row) => row.status)).to.deep.eq(
                            alerts.map(() => "pending"),
                        );
                    });
                    drain();
                    declineAlerts().then((alerts) => {
                        expect(alerts).to.have.length.greaterThan(0);
                        for (const alert of alerts) {
                            expect(alert.status).to.eq("sent");
                        }
                    });
                },
            );
        });

        it("names who has taken the declined slot and whether they have accepted", function () {
            requireMailpit(this);

            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, PERSON_VOLUNTEER).then(
                (assignment) => {
                    api(
                        SELFEDIT_KEY,
                        "POST",
                        `${VOLUNTEER_URL}/me/assignments/${assignment.id}/respond`,
                        { response: "declined" },
                    );
                    assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A);
                    assign(COORDINATOR_KEY, occurrenceOne, posMilk, POOL_MEMBER_B);

                    drain();

                    mailTo(COORDINATOR_EMAIL, "declined").then((message) => {
                        const body = `${message.Text || ""}\n${message.HTML || ""}`;
                        expect(body).to.contain(
                            "The position is now assigned to Herminia Hart, who has not yet accepted it.",
                        );
                        expect(body, "the replacement has not confirmed").to.not.contain(
                            "still covered",
                        );
                        expect(body, "no reason was given").to.not.contain("Their reason");
                        expect(body).to.contain("View Assignments");
                        expect(body).to.not.contain("Fill this gap");
                    });

                    mailTo(COORDINATOR_EMAIL, "still need to be filled").then((message) => {
                        const body = `${message.Text || ""}\n${message.HTML || ""}`;
                        expect(body).to.contain(
                            "Volunteers still needed for this occurrence: 0",
                        );
                        expect(body).to.contain("View Assignments");
                        expect(body).to.not.contain("Fill this gap");
                    });
                },
            );
        });

        it("says when the person who took the declined slot has accepted it", function () {
            requireMailpit(this);

            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, PERSON_VOLUNTEER).then(
                (assignment) => {
                    api(
                        SELFEDIT_KEY,
                        "POST",
                        `${VOLUNTEER_URL}/me/assignments/${assignment.id}/respond`,
                        { response: "declined" },
                    );
                    assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_B, {
                        accepted: true,
                    });

                    drain();

                    mailTo(COORDINATOR_EMAIL, "declined").then((message) => {
                        const body = `${message.Text || ""}\n${message.HTML || ""}`;
                        expect(body).to.contain(
                            "The position is now assigned to Jean Hart, who has accepted it.",
                        );
                        expect(body).to.contain("The position is still covered");
                    });
                },
            );
        });

        it("a coordinator-recorded decline enqueues and sends no decline alert", () => {
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A).then(
                (assignment) => {
                    api(
                        COORDINATOR_KEY,
                        "POST",
                        `${VOLUNTEER_URL}/assignments/${assignment.id}/status`,
                        { status: "declined" },
                    );

                    drain();

                    outboxRowsOfType("decline_alert").then((rows) => {
                        expect(rows).to.have.length(0);
                    });
                },
            );
        });

        it("a decline removes the volunteer's own pending row before it can be sent", () => {
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, PERSON_VOLUNTEER).then(
                (assignment) => {
                    outboxRow(`assignment:${assignment.id}:${PERSON_VOLUNTEER}`);

                    api(
                        SELFEDIT_KEY,
                        "POST",
                        `${VOLUNTEER_URL}/me/assignments/${assignment.id}/respond`,
                        { response: "declined" },
                    );

                    // cancelPendingFor() deleted it (§3.6) — so nothing is owed to
                    // somebody who has already said no.
                    dbOk(
                        `SELECT vntf_ID FROM volunteer_notification_vntf WHERE vntf_DedupeKey = ?`,
                        [`assignment:${assignment.id}:${PERSON_VOLUNTEER}`],
                    ).then((rows) => {
                        expect(rows).to.have.length(0);
                    });
                },
            );
        });
    });

    describe("Volunteer v2 — skipped is not failed (§2.14, N2/N3)", () => {
        beforeEach(resetWorkflow);

        afterEach(() => {
            setConfig(EMAIL_ENABLED_URL, "1");
            dbOk(`UPDATE person_per SET per_Email = ? WHERE per_ID = ?`, [
                "julie.gregory@example.com",
                POOL_MEMBER_C,
            ]);
            dbOk(`DELETE FROM record2property_r2p WHERE r2p_pro_ID = ? AND r2p_record_ID = ?`, [
                DO_NOT_EMAIL_PROPERTY,
                POOL_MEMBER_A,
            ]);
        });

        it("skips every row while email is switched off, without an attempt", () => {
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A).then(
                (assignment) => {
                    setConfig(EMAIL_ENABLED_URL, "0");
                    drain();

                    outboxRow(`assignment:${assignment.id}:${POOL_MEMBER_A}`).then(
                        (row) => {
                            expect(row.vntf_Status).to.eq("skipped");
                            expect(
                                row.vntf_Attempts,
                                "isEmailEnabled() is checked BEFORE sending (N2)",
                            ).to.eq(0);
                            expect(row.vntf_SentDate).to.be.null;
                        },
                    );

                    listMail().then((messages) => {
                        expect(messages).to.have.length(0);
                    });
                },
            );
        });

        it("skips a recipient who has no email address", () => {
            dbOk(`UPDATE person_per SET per_Email = NULL WHERE per_ID = ?`, [
                POOL_MEMBER_C,
            ]);

            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_C).then(
                (assignment) => {
                    drain();

                    outboxRow(`assignment:${assignment.id}:${POOL_MEMBER_C}`).then(
                        (row) => {
                            expect(row.vntf_Status).to.eq("skipped");
                            expect(row.vntf_Attempts).to.eq(0);
                        },
                    );
                },
            );
        });

        it("honours the do-not-email opt-out (N3)", () => {
            dbOk(
                `INSERT INTO record2property_r2p (r2p_pro_ID, r2p_record_ID, r2p_Value)
             VALUES (?, ?, '')`,
                [DO_NOT_EMAIL_PROPERTY, POOL_MEMBER_A],
            );

            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A).then(
                (assignment) => {
                    drain();

                    outboxRow(`assignment:${assignment.id}:${POOL_MEMBER_A}`).then(
                        (row) => {
                            expect(row.vntf_Status).to.eq("skipped");
                            expect(row.vntf_Attempts).to.eq(0);
                        },
                    );

                    listMail().then((messages) => {
                        const addressed = messages.filter((m) =>
                            (m.To || []).some((t) => t.Address === MEMBER_A_EMAIL),
                        );
                        expect(addressed).to.have.length(0);
                    });
                },
            );
        });

        it("skips a reminder whose occurrence has already ended", () => {
            // The occurrence is re-anchored to a past event of its own, which is the
            // only way to put a generated occurrence in the past without rewriting a
            // shared church event: its window comes from the event it points at
            // (VolunteerScheduleService::resolveOccurrenceWindow).
            let savedEventId = null;
            let pastEventId = null;

            dbOk(`SELECT vocc_event_id FROM volunteer_occurrence_vocc WHERE vocc_ID = ?`, [
                occurrenceTwo,
            ]).then((rows) => {
                savedEventId = rows[0].vocc_event_id;
            });
            dbOk(
                `INSERT INTO events_event (event_type, event_title, event_desc, event_text, event_start, event_end, inactive)
             VALUES (?, ?, '', '', DATE_SUB(NOW(), INTERVAL 3 DAY), DATE_SUB(NOW(), INTERVAL 3 DAY), 0)`,
                [CHURCH_SERVICE_TYPE, `${EVENT_TITLE} Past`],
            ).then((result) => {
                pastEventId = result.insertId;
            });

            assign(COORDINATOR_KEY, occurrenceTwo, posMilk, POOL_MEMBER_B).then(
                (assignment) => {
                    const key = `reminder:${assignment.id}:${POOL_MEMBER_B}`;

                    dbOk(`UPDATE volunteer_occurrence_vocc SET vocc_event_id = ? WHERE vocc_ID = ?`, [
                        pastEventId,
                        occurrenceTwo,
                    ]);

                    dbOk(
                        `INSERT INTO volunteer_notification_vntf
                        (vntf_Type, vntf_Channel, vntf_per_ID, vntf_vasg_ID, vntf_vocc_ID,
                         vntf_DedupeKey, vntf_ScheduledFor, vntf_Status, vntf_Attempts)
                     VALUES ('reminder', 'email', ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 1 DAY), 'pending', 0)`,
                        [POOL_MEMBER_B, assignment.id, occurrenceTwo, key],
                    );

                    drain();

                    outboxRow(key).then((row) => {
                        expect(row.vntf_Status).to.eq("skipped");
                        expect(row.vntf_Attempts).to.eq(0);
                    });

                    cy.then(() => {
                        dbOk(`UPDATE volunteer_occurrence_vocc SET vocc_event_id = ? WHERE vocc_ID = ?`, [
                            savedEventId,
                            occurrenceTwo,
                        ]);
                        dbOk(`DELETE FROM events_event WHERE event_id = ?`, [pastEventId]);
                    });
                },
            );
        });

        describe("a cancelled occurrence (#10387)", () => {
            const setStatus = (status) =>
                api(ADMIN_KEY, "POST", `/api/ministries/occurrences/${occurrenceTwo}/status`, { status });

            afterEach(() => setStatus("scheduled"));

            it("holds a queued reminder while its occurrence is cancelled and sends it once restored", () => {
                assign(COORDINATOR_KEY, occurrenceTwo, posMilk, POOL_MEMBER_B).then((assignment) => {
                    const key = `reminder:${assignment.id}:${POOL_MEMBER_B}`;
                    dbOk(
                        `INSERT INTO volunteer_notification_vntf
                            (vntf_Type, vntf_Channel, vntf_per_ID, vntf_vasg_ID, vntf_vocc_ID,
                             vntf_DedupeKey, vntf_ScheduledFor, vntf_Status, vntf_Attempts)
                         VALUES ('reminder', 'email', ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 1 DAY), 'pending', 0)`,
                        [POOL_MEMBER_B, assignment.id, occurrenceTwo, key],
                    );

                    setStatus("cancelled");
                    drain();
                    outboxRow(key).then((row) => {
                        expect(row.vntf_Status, "held while cancelled").to.eq("pending");
                        expect(row.vntf_Attempts).to.eq(0);
                    });

                    setStatus("scheduled");
                    drain();
                    outboxRow(key).then((row) => {
                        expect(row.vntf_Status, "sent once restored").to.eq("sent");
                    });
                });
            });
        });
    });

    describe("Volunteer v2 — the retry rule (§2.14, amended)", () => {
        beforeEach(() => {
            resetWorkflow();
            // Nothing is listening on port 2, so PHPMailer fails to connect and
            // send() returns false with an ErrorInfo — a genuine delivery failure,
            // while isEmailEnabled() stays true so the row cannot be `skipped`.
            setConfig(SMTP_HOST_URL, "127.0.0.1:2");
        });

        afterEach(() => {
            restoreConfig(SMTP_HOST_URL, originalSmtpHost);
        });

        it("leaves a failed row pending with Attempts 1 and the error recorded", () => {
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A).then(
                (assignment) => {
                    const key = `assignment:${assignment.id}:${POOL_MEMBER_A}`;

                    drain();

                    outboxRow(key).then((row) => {
                        expect(
                            row.vntf_Status,
                            "a failure below the cap stays selectable (§2.14)",
                        ).to.eq("pending");
                        expect(row.vntf_Attempts).to.eq(1);
                        expect(row.vntf_LastError).to.be.a("string").and.not.be.empty;
                        expect(row.vntf_LastAttemptDate).to.not.be.null;
                        expect(row.vntf_SentDate).to.be.null;
                    });

                    // The state change committed and stays committed: a delivery
                    // failure never rolls the assignment back.
                    api(
                        ADMIN_KEY,
                        "GET",
                        `${VOLUNTEER_URL}/assignments/${assignment.id}`,
                    ).then((resp) => {
                        expect(resp.body.assignment.status).to.eq("pending");
                    });
                },
            );
        });

        it("retries on the next drain, counting up", () => {
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A).then(
                (assignment) => {
                    const key = `assignment:${assignment.id}:${POOL_MEMBER_A}`;

                    drain();
                    drain();

                    outboxRow(key).then((row) => {
                        expect(row.vntf_Status).to.eq("pending");
                        expect(row.vntf_Attempts).to.eq(2);
                    });
                },
            );
        });

        it("gives up at the fifth attempt, and failed is terminal", () => {
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A).then(
                (assignment) => {
                    const key = `assignment:${assignment.id}:${POOL_MEMBER_A}`;

                    // Four failures already recorded; the next one is the cap.
                    forceOutbox(key, { vntf_Attempts: 4 });
                    drain();

                    outboxRow(key).then((row) => {
                        expect(row.vntf_Status).to.eq("failed");
                        expect(row.vntf_Attempts).to.eq(5);
                    });

                    // Terminal: the drain never selects it again, so the counter
                    // cannot keep climbing.
                    drain();
                    outboxRow(key).then((row) => {
                        expect(row.vntf_Status).to.eq("failed");
                        expect(row.vntf_Attempts).to.eq(5);
                    });

                    notifications(assignment.id).then((resp) => {
                        expect(resp.body.notifications[0].status).to.eq("failed");
                        expect(resp.body.notifications[0].lastError).to.be.a("string");
                    });
                },
            );
        });
    });

    describe("Volunteer v2 — reminders (D11, Appendix B, §3.6)", () => {
        beforeEach(resetWorkflow);

        afterEach(() => {
            setConfig(LEAD_HOURS_URL, "0");
        });

        it("schedules no reminder for an occurrence outside the lead window", () => {
            assign(COORDINATOR_KEY, occurrenceTwo, posEspresso, POOL_MEMBER_A).then(
                () => {
                    setConfig(LEAD_HOURS_URL, "1");
                    drain();

                    outboxRowsOfType("reminder").then((rows) => {
                        expect(rows).to.have.length(0);
                    });
                },
            );
        });

        it("schedules one reminder per live assignment inside the lead window, at start minus the lead", () => {
            // 21 days covers every occurrence the fixture generates, so the window
            // question is decided by the setting rather than by which weekday the
            // suite happens to run on.
            const lead = 21 * 24;

            assign(COORDINATOR_KEY, occurrenceTwo, posEspresso, POOL_MEMBER_A).then(
                (assignment) => {
                    setConfig(LEAD_HOURS_URL, String(lead));
                    drain();

                    outboxRow(`reminder:${assignment.id}:${POOL_MEMBER_A}`).then(
                        (row) => {
                            expect(row.vntf_Type).to.eq("reminder");
                            expect(row.vntf_ScheduledFor).to.eq(
                                minusHours(occurrenceTwoStart, lead),
                            );
                            expect(Number(row.vntf_vasg_ID)).to.eq(assignment.id);
                        },
                    );

                    // Idempotent on the dedupe key: a second timer-job run adds none.
                    drain();
                    outboxRowsOfType("reminder").then((rows) => {
                        expect(rows).to.have.length(1);
                    });
                },
            );
        });

        it("counts the lead back from the SHIFT start, the schedule's offsets included (D21)", () => {
            const lead = 21 * 24;

            api(ADMIN_KEY, "POST", `${VOLUNTEER_URL}/schedules/${scheduleA}`, { startOffsetMinutes: -45 });
            assign(COORDINATOR_KEY, occurrenceTwo, posEspresso, POOL_MEMBER_A).then(
                (assignment) => {
                    api(ADMIN_KEY, "GET", `${VOLUNTEER_URL}/occurrences/${occurrenceTwo}`).then((resp) => {
                        expect(resp.body.occurrence.start).to.eq(minusHours(occurrenceTwoStart, 0.75));
                    });

                    setConfig(LEAD_HOURS_URL, String(lead));
                    drain();

                    outboxRow(`reminder:${assignment.id}:${POOL_MEMBER_A}`).then((row) => {
                        expect(row.vntf_ScheduledFor).to.eq(minusHours(occurrenceTwoStart, lead + 0.75));
                    });
                },
            );
            cy.then(() => {
                api(ADMIN_KEY, "POST", `${VOLUNTEER_URL}/schedules/${scheduleA}`, { startOffsetMinutes: 0 });
            });
        });

        it("schedules no reminder for an assignment that is no longer live", () => {
            assign(COORDINATOR_KEY, occurrenceTwo, posEspresso, POOL_MEMBER_A).then(
                (assignment) => {
                    api(
                        COORDINATOR_KEY,
                        "POST",
                        `${VOLUNTEER_URL}/assignments/${assignment.id}/status`,
                        { status: "cancelled" },
                    );

                    setConfig(LEAD_HOURS_URL, String(21 * 24));
                    drain();

                    outboxRowsOfType("reminder").then((rows) => {
                        expect(rows).to.have.length(0);
                    });
                },
            );
        });

        it("delivers the reminder with the occurrence details", function () {
            requireMailpit(this);

            assign(COORDINATOR_KEY, occurrenceTwo, posEspresso, POOL_MEMBER_A).then(
                (assignment) => {
                    // Drain the assignment mail first, so the only message left to
                    // find is the reminder.
                    drain();
                    clearMail();

                    setConfig(LEAD_HOURS_URL, String(21 * 24));
                    drain();

                    outboxRow(`reminder:${assignment.id}:${POOL_MEMBER_A}`).then(
                        (row) => {
                            expect(row.vntf_Status).to.eq("sent");
                        },
                    );

                    mailTo(MEMBER_A_EMAIL).then((message) => {
                        expect(message.Subject.toLowerCase()).to.contain("reminder");
                        const body = `${message.Text || ""}\n${message.HTML || ""}`;
                        expect(body).to.contain(ESPRESSO_NAME);
                        expect(body).to.contain(MINISTRY_NAME);
                        const replyTo = (message.ReplyTo || []).map((r) => r.Address);
                        expect(replyTo).to.deep.eq([COORDINATOR_EMAIL]);
                    });
                },
            );
        });
    });

    describe("Volunteer v2 — a queued message outlived by its occurrence (#10373)", () => {
        let anchoredEventId = null;

        beforeEach(resetWorkflow);

        afterEach(() => {
            setConfig(LEAD_HOURS_URL, "0");
            if (anchoredEventId !== null) {
                dbOk(`UPDATE volunteer_occurrence_vocc SET vocc_event_id = ? WHERE vocc_ID = ?`, [anchoredEventId, occurrenceTwo]);
                dbOk(`DELETE FROM events_event WHERE event_title = ?`, [`${EVENT_TITLE} Paused Past`]);
                anchoredEventId = null;
            }
        });

        function assignmentStatus(assignmentId) {
            return dbOk(`SELECT vasg_Status FROM volunteer_assignment_vasg WHERE vasg_ID = ?`, [assignmentId]).then(
                (rows) => rows[0].vasg_Status,
            );
        }

        it("does not send a queued message late once its occurrence is over", () => {
            dbOk(`SELECT vocc_event_id FROM volunteer_occurrence_vocc WHERE vocc_ID = ?`, [occurrenceTwo]).then((rows) => {
                anchoredEventId = rows[0].vocc_event_id;
            });

            assign(COORDINATOR_KEY, occurrenceTwo, posMilk, POOL_MEMBER_B).then((assignment) => {
                const key = `assignment:${assignment.id}:${POOL_MEMBER_B}`;

                dbOk(
                    `INSERT INTO events_event (event_type, event_title, event_desc, event_text, event_start, event_end, inactive)
                     VALUES (?, ?, '', '', DATE_SUB(NOW(), INTERVAL 3 DAY), DATE_SUB(NOW(), INTERVAL 3 DAY), 0)`,
                    [CHURCH_SERVICE_TYPE, `${EVENT_TITLE} Paused Past`],
                ).then((result) => {
                    dbOk(`UPDATE volunteer_occurrence_vocc SET vocc_event_id = ? WHERE vocc_ID = ?`, [result.insertId, occurrenceTwo]);
                });
                drain();
                outboxRow(key).then((row) => {
                    expect(row.vntf_Status).to.eq("skipped");
                    expect(row.vntf_LastError).to.eq("the occurrence has already ended");
                    expect(row.vntf_Attempts).to.eq(0);
                });
                assignmentStatus(assignment.id).then((status) => {
                    expect(status).to.eq("completed");
                });
            });
        });
    });

    describe("Volunteer v2 — the alert about positions never filled (#10372, §3.6)", () => {
        beforeEach(resetWorkflow);
        beforeEach(() => {
            setConfig(BATCH_DATE_URL, isoDate(0));
        });

        afterEach(() => {
            setConfig(EMAIL_ENABLED_URL, "1");
            setConfig(LEAD_HOURS_URL, "0");
            setConfig(GAP_LEAD_HOURS_URL, "0");
            setConfig(BATCH_DATE_URL, "");
            restoreConfig(SMTP_HOST_URL, originalSmtpHost);
            dbOk(`UPDATE volunteer_occurrence_vocc SET vocc_Status = 'scheduled' WHERE vocc_ID = ?`, [occurrenceOne]);
            dbOk("UPDATE volunteer_position_vpos SET vpos_Name = ? WHERE vpos_ID = ?", [ESPRESSO_NAME, posEspresso]);
        });

        /** The delivered unfilled-position alerts addressed to `address`. */
        function gapAlertMailTo(address) {
            return listMail().then((messages) =>
                messages.filter(
                    (message) =>
                        (message.To || []).some((to) => (to.Address || "").toLowerCase() === address) &&
                        (message.Subject || "").toLowerCase().includes("still need to be filled"),
                ),
            );
        }

        function gapAlerts(occurrenceId) {
            return dbOk(
                `SELECT vntf_DedupeKey AS dedupeKey, vntf_per_ID AS personId, vntf_vasg_ID AS assignmentId,
                        vntf_Status AS status, vntf_Attempts AS attempts
                   FROM volunteer_notification_vntf
                  WHERE vntf_Type = 'gap_alert' AND vntf_vocc_ID = ?`,
                [occurrenceId],
            );
        }

        function alertKey(occurrenceId, positionId) {
            return `gap_alert:${occurrenceId}:${positionId}:${PERSON_COORDINATOR}`;
        }

        /** A lead that reaches the first Sunday and stops a week short of the second. */
        function hoursToOccurrenceOne() {
            return String(Math.ceil(hoursUntil(occurrenceOneStart)) + 1);
        }

        function leadToOccurrenceOne(url = GAP_LEAD_HOURS_URL) {
            return cy.then(() => setConfig(url, hoursToOccurrenceOne()));
        }

        it("queues one alert per unfilled position inside the lead window, and a second run adds none", () => {
            leadToOccurrenceOne();
            runJobsNow();

            gapAlerts(occurrenceOne).then((rows) => {
                expect(rows.map((row) => row.dedupeKey)).to.have.members([
                    alertKey(occurrenceOne, posEspresso),
                    alertKey(occurrenceOne, posMilk),
                ]);
                for (const row of rows) {
                    expect(Number(row.personId)).to.eq(PERSON_COORDINATOR);
                    expect(row.assignmentId).to.be.null;
                }
            });
            gapAlerts(occurrenceTwo).then((rows) => {
                expect(rows, "outside the lead window").to.have.length(0);
            });

            runJobsNow();
            gapAlerts(occurrenceOne).then((rows) => {
                expect(rows, "a gap that stays open is alerted once").to.have.length(2);
            });
        });

        it("alerts only the position still short, and nothing for a fully staffed occurrence", () => {
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A);
            leadToOccurrenceOne();
            runJobsNow();
            gapAlerts(occurrenceOne).then((rows) => {
                expect(rows.map((row) => row.dedupeKey)).to.deep.eq([alertKey(occurrenceOne, posMilk)]);
            });

            cy.then(resetWorkflow);
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A);
            assign(COORDINATOR_KEY, occurrenceOne, posMilk, POOL_MEMBER_B);
            runJobsNow();
            gapAlerts(occurrenceOne).then((rows) => {
                expect(rows).to.have.length(0);
            });
        });

        it("has a lead of its own: a reminder lead of 0 leaves the alerts on (#10526)", function () {
            requireMailpit(this);
            setConfig(LEAD_HOURS_URL, "0");
            leadToOccurrenceOne();
            runJobsNow();
            gapAlertMailTo(COORDINATOR_EMAIL).should("have.length", 2);
        });

        it("sends none at a gap-alert lead of 0 while reminders are still scheduled (#10526)", function () {
            requireMailpit(this);
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A).then((assignment) => {
                setConfig(GAP_LEAD_HOURS_URL, "0");
                leadToOccurrenceOne(LEAD_HOURS_URL);
                runJobsNow();
                gapAlertMailTo(COORDINATOR_EMAIL).should("have.length", 0);
                notifications(assignment.id).then((resp) => {
                    expect(resp.body.notifications.map((n) => n.type), "the reminder is still scheduled").to.include(
                        "reminder",
                    );
                });
            });
        });

        it("skips a cancelled occurrence", () => {
            dbOk(`UPDATE volunteer_occurrence_vocc SET vocc_Status = 'cancelled' WHERE vocc_ID = ?`, [occurrenceOne]);
            leadToOccurrenceOne();
            runJobsNow();
            gapAlerts(occurrenceOne).then((rows) => {
                expect(rows).to.have.length(0);
            });
        });

        it("alerts a gap at the next ordinary run once it comes inside the window", () => {
            setConfig(GAP_LEAD_HOURS_URL, "1");
            drain();
            gapAlerts(occurrenceOne).then((rows) => {
                expect(rows, "outside a one-hour window").to.have.length(0);
            });

            leadToOccurrenceOne();
            drain();
            gapAlerts(occurrenceOne).then((rows) => {
                expect(rows).to.have.length(2);
            });

            drain();
            gapAlerts(occurrenceOne).then((rows) => {
                expect(rows, "a later run repeats nothing").to.have.length(2);
            });
        });

        it("does not repeat the positions a decline's alert already listed", () => {
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, PERSON_VOLUNTEER).then((assignment) => {
                api(SELFEDIT_KEY, "POST", `${VOLUNTEER_URL}/me/assignments/${assignment.id}/respond`, {
                    response: "declined",
                });
            });
            leadToOccurrenceOne();
            drain();

            gapAlerts(occurrenceOne).then((rows) => {
                expect(rows, "only the decline's occurrence-wide alert").to.have.length(1);
                expect(rows[0].dedupeKey).to.match(
                    new RegExp(`^gap_alert:${occurrenceOne}:${PERSON_COORDINATOR}:\\d{4}-\\d{2}-\\d{2}$`),
                );
            });
        });

        it("records the alerts as skipped, without an attempt, while email is switched off", () => {
            setConfig(EMAIL_ENABLED_URL, "0");
            leadToOccurrenceOne();
            runJobsNow();
            gapAlerts(occurrenceOne).then((rows) => {
                expect(rows).to.have.length(2);
                for (const row of rows) {
                    expect(row.status).to.eq("skipped");
                    expect(row.attempts).to.eq(0);
                }
            });
        });

        it("drops an alert whose position was filled before it could be sent", () => {
            setConfig(SMTP_HOST_URL, "127.0.0.1:2");
            leadToOccurrenceOne();
            runJobsNow();
            gapAlerts(occurrenceOne).then((rows) => {
                expect(rows.map((row) => row.status)).to.deep.eq(["pending", "pending"]);
            });

            assign(COORDINATOR_KEY, occurrenceOne, posMilk, POOL_MEMBER_B);
            cy.then(() => restoreConfig(SMTP_HOST_URL, originalSmtpHost));
            drain();
            outboxRow(alertKey(occurrenceOne, posMilk)).then((row) => {
                expect(row.vntf_Status).to.eq("skipped");
                expect(row.vntf_Attempts, "the failed attempt before it was filled").to.eq(1);
            });
            outboxRow(alertKey(occurrenceOne, posEspresso)).then((row) => {
                expect(row.vntf_Status, "still short, so still sent").to.not.eq("skipped");
            });
        });

        it("mails each alert naming only its own position, with no Reply-To", function () {
            requireMailpit(this);

            leadToOccurrenceOne();
            runJobsNow();

            listMail().then((messages) => {
                const alerts = messages.filter(
                    (message) =>
                        (message.To || []).some((to) => (to.Address || "").toLowerCase() === COORDINATOR_EMAIL) &&
                        (message.Subject || "").toLowerCase().includes("still need to be filled"),
                );
                expect(alerts).to.have.length(2);

                const bodies = [];
                for (const alert of alerts) {
                    cy.task("mail:get", { id: alert.ID }).then((result) => {
                        expect(result.body.ReplyTo || []).to.have.length(0);
                        bodies.push(`${result.body.Text || ""}\n${result.body.HTML || ""}`);
                    });
                }
                cy.then(() => {
                    const espresso = bodies.filter((body) => body.includes(ESPRESSO_NAME));
                    const milk = bodies.filter((body) => body.includes(`${FIXTURE_PREFIX} Milk Station`));
                    expect(espresso, "one message names Espresso").to.have.length(1);
                    expect(milk, "the other names Milk Station").to.have.length(1);
                    expect(espresso[0]).to.not.contain(`${FIXTURE_PREFIX} Milk Station`);
                });
            });
        });

        it("escapes the position name in the mailed alert", function () {
            requireMailpit(this);
            dbOk("UPDATE volunteer_position_vpos SET vpos_Name = ? WHERE vpos_ID = ?", [
                `${FIXTURE_PREFIX} <b>Espresso</b>`,
                posEspresso,
            ]);

            leadToOccurrenceOne();
            runJobsNow();

            listMail().then((messages) => {
                const alerts = messages.filter(
                    (message) =>
                        (message.To || []).some((to) => (to.Address || "").toLowerCase() === COORDINATOR_EMAIL) &&
                        (message.Subject || "").toLowerCase().includes("still need to be filled"),
                );
                expect(alerts).to.have.length(2);

                const htmls = [];
                for (const alert of alerts) {
                    cy.task("mail:get", { id: alert.ID }).then((result) => htmls.push(result.body.HTML || ""));
                }
                cy.then(() => {
                    const espresso = htmls.filter((html) => html.includes("Espresso"));
                    expect(espresso, "the Espresso alert").to.have.length(1);
                    expect(espresso[0]).to.contain("&lt;b&gt;Espresso&lt;/b&gt;");
                    expect(espresso[0]).to.not.contain("<b>Espresso</b>");
                });
            });
        });
    });

    describe("Volunteer v2 — the daily batch of unfilled positions (#10529, §3.6)", () => {
        const SUMMARY_SUBJECT = "Volunteer positions to fill in the coming days";
        const MILK_NAME = `${FIXTURE_PREFIX} Milk Station`;
        let plainScopeId = null;

        beforeEach(function () {
            requireMailpit(this);
        });
        beforeEach(resetWorkflow);
        beforeEach(() => {
            setConfig(BATCH_DATE_URL, isoDate(-1));
        });

        afterEach(() => {
            setConfig(GAP_LEAD_HOURS_URL, "0");
            setConfig(BATCH_TIME_URL, "07:00");
            setConfig(BATCH_DATE_URL, "");
            restoreConfig(SMTP_HOST_URL, originalSmtpHost);
            renamePosition(posEspresso, ESPRESSO_NAME);
            api(ADMIN_KEY, "DELETE", `${VOLUNTEER_URL}/occurrences/${occurrenceOne}/requirements`);
            api(ADMIN_KEY, "DELETE", `${VOLUNTEER_URL}/occurrences/${occurrenceTwo}/requirements`);
            cy.then(() => {
                if (plainScopeId !== null) {
                    api(ADMIN_KEY, "DELETE", `${VOLUNTEER_URL}/scopes/${plainScopeId}`);
                    plainScopeId = null;
                }
            });
        });

        function minuteOfDay() {
            const now = new Date();
            return now.getHours() * 60 + now.getMinutes();
        }

        /** Church wall-clock `HH:MM`, `minutes` from now, kept inside today. */
        function batchTime(minutes) {
            const at = Math.min(23 * 60 + 59, Math.max(0, minuteOfDay() + minutes));
            const pad = (n) => String(n).padStart(2, "0");
            return `${pad(Math.floor(at / 60))}:${pad(at % 60)}`;
        }

        /** The batch is due now: its time has passed and yesterday's went out. */
        function batchDue() {
            setConfig(BATCH_TIME_URL, batchTime(-60));
        }

        /** A lead that holds the first Sunday and leaves the second 12 hours outside it, inside lead + 24 h. */
        function leadShortOfOccurrenceTwo() {
            return cy.then(() =>
                setConfig(GAP_LEAD_HOURS_URL, String(Math.floor(hoursUntil(occurrenceTwoStart)) - 12)),
            );
        }

        /** A lead whose lead + 24 h holds the first Sunday and stops a week short of the second. */
        function leadToOccurrenceOne() {
            return cy.then(() => setConfig(GAP_LEAD_HOURS_URL, String(Math.ceil(hoursUntil(occurrenceOneStart)) + 1)));
        }

        function raiseNeed(occurrenceId, positionId, count) {
            return api(ADMIN_KEY, "POST", `${VOLUNTEER_URL}/occurrences/${occurrenceId}/requirements`, {
                positionId,
                minCount: count,
                maxCount: count,
            }, [200, 201]);
        }

        function renamePosition(positionId, name) {
            return api(ADMIN_KEY, "POST", `${VOLUNTEER_URL}/positions/${positionId}`, { name });
        }

        function summariesTo(address) {
            return listMail().then((messages) =>
                messages.filter(
                    (message) =>
                        (message.To || []).some((to) => (to.Address || "").toLowerCase() === address) &&
                        (message.Subject || "").includes(SUMMARY_SUBJECT),
                ),
            );
        }

        function singleAlertsTo(address) {
            return listMail().then((messages) =>
                messages.filter(
                    (message) =>
                        (message.To || []).some((to) => (to.Address || "").toLowerCase() === address) &&
                        (message.Subject || "").includes("still need to be filled"),
                ),
            );
        }

        function body(message) {
            return cy.task("mail:get", { id: message.ID }).then((result) => {
                expect(result.ok).to.be.true;
                return result.body;
            });
        }

        /** The HTML of every daily email to `address`. */
        function summaryHtml(address) {
            const pages = [];
            return summariesTo(address)
                .then((mail) => {
                    for (const message of mail) {
                        body(message).then((full) => pages.push(full.HTML || ""));
                    }
                })
                .then(() => pages);
        }

        function linksOccurrence(html, occurrenceId) {
            return new RegExp(`/ministries/occurrences/${occurrenceId}(?!\\d)`).test(html);
        }

        it("queues the batch at the first run at or after the batch time, never before, and once a day", function () {
            if (minuteOfDay() >= 23 * 60 + 58) {
                this.skip();
            }
            assign(COORDINATOR_KEY, occurrenceTwo, posMilk, POOL_MEMBER_B);
            leadShortOfOccurrenceTwo();
            setConfig(BATCH_TIME_URL, batchTime(60));
            setConfig(BATCH_DATE_URL, isoDate(-3));
            runJobsNow();
            summariesTo(COORDINATOR_EMAIL).then((mail) =>
                expect(mail, "no batch before the batch time, not even a missed day's").to.have.length(0),
            );
            singleAlertsTo(COORDINATOR_EMAIL).then((mail) => expect(mail, "inside the lead, one by one").to.have.length(2));

            batchDue();
            runJobsNow();
            summaryHtml(COORDINATOR_EMAIL).then((pages) => {
                expect(pages).to.have.length(1);
                expect(pages[0]).to.contain(`${ESPRESSO_NAME} — still needed: 1`);
                expect(pages[0]).to.not.contain(MILK_NAME);
                expect(linksOccurrence(pages[0], occurrenceOne), "the first Sunday went out one by one").to.be.false;
            });
            readConfig(BATCH_DATE_URL).should("eq", isoDate(0));

            raiseNeed(occurrenceTwo, posMilk, 2);
            runJobsNow();
            summariesTo(COORDINATOR_EMAIL).then((mail) => expect(mail, "no second batch today").to.have.length(1));

            setConfig(BATCH_DATE_URL, isoDate(-1));
            runJobsNow();
            summaryHtml(COORDINATOR_EMAIL).then((pages) => {
                expect(pages, "the next batch").to.have.length(2);
                const next = pages.find((html) => html.includes(MILK_NAME));
                expect(next, "the next batch lists Milk Station").to.not.eq(undefined);
                expect(next).to.contain(`${MILK_NAME} — still needed: 1`);
                expect(next, "Espresso was listed yesterday").to.not.contain(ESPRESSO_NAME);
            });
            singleAlertsTo(COORDINATOR_EMAIL).then((mail) => expect(mail).to.have.length(2));
        });

        it("lists every position starting within the lead + 24 hours in one email, and nothing beyond", () => {
            leadShortOfOccurrenceTwo();
            batchDue();
            runJobsNow();

            summariesTo(COORDINATOR_EMAIL).then((mail) => {
                expect(mail).to.have.length(1);
                body(mail[0]).then((message) => {
                    expect(message.ReplyTo || []).to.have.length(0);
                    const html = message.HTML || "";
                    expect(html).to.contain(MINISTRY_NAME);
                    expect(html).to.contain(`${ESPRESSO_NAME} — still needed: 1`);
                    expect(html).to.contain(`${MILK_NAME} — still needed: 1`);
                    expect(html).to.contain("Volunteers still needed for these upcoming occurrences: 4");
                    const first = html.search(new RegExp(`/ministries/occurrences/${occurrenceOne}(?!\\d)`));
                    const second = html.search(new RegExp(`/ministries/occurrences/${occurrenceTwo}(?!\\d)`));
                    expect(first, "the first Sunday's link").to.be.greaterThan(-1);
                    expect(second, "after it, the second Sunday's").to.be.greaterThan(first);
                    expect(html).to.contain("/ministries/dashboard");
                });
            });
            singleAlertsTo(COORDINATOR_EMAIL).then((mail) =>
                expect(mail, "the batch covered the lead window too").to.have.length(0),
            );
        });

        it("escapes the position name in the daily email", () => {
            renamePosition(posEspresso, `${FIXTURE_PREFIX} Tea & "Espresso"`);
            leadShortOfOccurrenceTwo();
            batchDue();
            runJobsNow();

            summariesTo(COORDINATOR_EMAIL).then((mail) => {
                expect(mail).to.have.length(1);
                body(mail[0]).then((message) => {
                    const html = message.HTML || "";
                    expect(html).to.contain("Tea &amp; &quot;Espresso&quot;");
                    expect(html).to.not.contain('Tea & "Espresso"');
                });
            });
        });

        it("alerts a gap that opens after the batch on its own, and never one the batch listed", () => {
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A);
            leadShortOfOccurrenceTwo();
            batchDue();
            runJobsNow();
            summaryHtml(COORDINATOR_EMAIL).then((pages) => {
                expect(pages).to.have.length(1);
                expect(pages[0]).to.contain("Volunteers still needed for these upcoming occurrences: 3");
            });

            drain();
            singleAlertsTo(COORDINATOR_EMAIL).then((mail) =>
                expect(mail, "Milk Station is short inside the lead, but was listed").to.have.length(0),
            );

            raiseNeed(occurrenceOne, posEspresso, 2);
            drain();
            singleAlertsTo(COORDINATOR_EMAIL).then((mail) => {
                expect(mail).to.have.length(1);
                body(mail[0]).then((message) => expect(message.HTML || "").to.contain(ESPRESSO_NAME));
            });
            summariesTo(COORDINATOR_EMAIL).then((mail) => expect(mail).to.have.length(1));
        });

        it("drops a position filled before the batch could be sent", () => {
            setConfig(SMTP_HOST_URL, "127.0.0.1:2");
            leadToOccurrenceOne();
            batchDue();
            runJobsNow();
            summariesTo(COORDINATOR_EMAIL).then((mail) => expect(mail, "the SMTP server refused it").to.have.length(0));

            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A);
            cy.then(() => restoreConfig(SMTP_HOST_URL, originalSmtpHost));
            drain();
            summaryHtml(COORDINATOR_EMAIL).then((pages) => {
                expect(pages).to.have.length(1);
                expect(pages[0]).to.contain(`${MILK_NAME} — still needed: 1`);
                expect(pages[0]).to.not.contain(ESPRESSO_NAME);
            });
        });

        it("sends nothing when every position in the batch was filled first", () => {
            setConfig(SMTP_HOST_URL, "127.0.0.1:2");
            leadToOccurrenceOne();
            batchDue();
            runJobsNow();

            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A);
            assign(COORDINATOR_KEY, occurrenceOne, posMilk, POOL_MEMBER_B);
            cy.then(() => restoreConfig(SMTP_HOST_URL, originalSmtpHost));
            clearMail();
            drain();

            summariesTo(COORDINATOR_EMAIL).then((mail) => expect(mail, "no empty batch").to.have.length(0));
            singleAlertsTo(COORDINATOR_EMAIL).then((mail) => expect(mail).to.have.length(0));
        });

        it("lists nothing on an occurrence whose decline already alerted the coordinator", () => {
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, PERSON_VOLUNTEER).then((assignment) => {
                api(SELFEDIT_KEY, "POST", `${VOLUNTEER_URL}/me/assignments/${assignment.id}/respond`, {
                    response: "declined",
                });
            });
            leadShortOfOccurrenceTwo();
            batchDue();
            runJobsNow();
            summaryHtml(COORDINATOR_EMAIL).then((pages) => {
                expect(pages).to.have.length(1);
                expect(pages[0]).to.contain("Volunteers still needed for these upcoming occurrences: 2");
                expect(linksOccurrence(pages[0], occurrenceTwo)).to.be.true;
                expect(linksOccurrence(pages[0], occurrenceOne), "the decline's alert covered it").to.be.false;
            });
        });

        it("links a team leader without Manage My Ministries to the portal", () => {
            api(ADMIN_KEY, "POST", `${VOLUNTEER_URL}/scopes`, {
                personId: PERSON_PLAIN,
                scopeType: "team",
                scopeId: teamA,
            }, [200, 201]).then((resp) => {
                plainScopeId = resp.body.scope.id;
            });
            leadToOccurrenceOne();
            batchDue();
            runJobsNow();

            summariesTo("john.plainauth@example.com").then((mail) => {
                expect(mail).to.have.length(1);
                body(mail[0]).then((message) => {
                    const html = message.HTML || "";
                    expect(html).to.contain(`/portal/teams/${teamA}/occurrences/${occurrenceOne}`);
                    expect(html).to.contain("/portal/teams\"");
                    expect(html).to.not.contain("/ministries/occurrences/");
                });
            });
        });
    });

    describe("Volunteer v2 — Record they accepted (#10528)", () => {
        beforeEach(resetWorkflow);

        afterEach(() => {
            setConfig(LEAD_HOURS_URL, "0");
        });

        function assignmentDetail(assignmentId) {
            return api(ADMIN_KEY, "GET", `${VOLUNTEER_URL}/assignments/${assignmentId}`).then((resp) => resp.body);
        }

        it("creates it accepted, answered by the coordinator, with a confirmation instead of the please-respond message", () => {
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A, { accepted: true }).then(
                (assignment) => {
                    expect(assignment).to.include({
                        status: "accepted",
                        source: "coordinator",
                        assignedByPersonId: PERSON_COORDINATOR,
                    });
                    expect(assignment.respondedDate).to.not.be.null;

                    assignmentDetail(assignment.id).then((detail) => {
                        expect(detail.responses).to.have.length(1);
                        expect(detail.responses[0]).to.include({
                            response: "accepted",
                            channel: "coordinator",
                            personId: PERSON_COORDINATOR,
                        });
                        expect(detail.notifications.map((n) => n.type)).to.deep.eq(["signup_confirm"]);
                    });
                },
            );
        });

        it("still schedules the reminder before the date", () => {
            assign(COORDINATOR_KEY, occurrenceTwo, posEspresso, POOL_MEMBER_A, { accepted: true }).then(
                (assignment) => {
                    setConfig(LEAD_HOURS_URL, String(21 * 24));
                    drain();

                    notifications(assignment.id).then((resp) => {
                        expect(resp.body.notifications.map((n) => n.type)).to.have.members([
                            "signup_confirm",
                            "reminder",
                        ]);
                    });
                },
            );
        });

        it("mails the volunteer one short confirmation that names the coordinator", function () {
            requireMailpit(this);

            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A, { accepted: true }).then(() => {
                drain();

                mailTo(MEMBER_A_EMAIL).then((message) => {
                    expect(message.Subject).to.contain("You are on the schedule");
                    const body = `${message.Text || ""}\n${message.HTML || ""}`;
                    expect(body).to.contain("Tony");
                    expect(body).to.contain("recorded that you will serve");
                    expect(body).to.not.contain("signing up");
                    expect(body).to.contain(ESPRESSO_NAME);
                    expect(body).to.contain("/portal/volunteer/schedule");
                    const replyTo = (message.ReplyTo || []).map((r) => r.Address);
                    expect(replyTo).to.deep.eq([COORDINATOR_EMAIL]);
                });
            });
        });

        it("leaves an unticked assignment pending, asking for an answer, with no confirmation", () => {
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A, { accepted: false }).then(
                (assignment) => {
                    expect(assignment.status).to.eq("pending");
                    expect(assignment.respondedDate).to.be.null;

                    assignmentDetail(assignment.id).then((detail) => {
                        expect(detail.responses).to.have.length(0);
                        expect(detail.notifications.map((n) => n.type)).to.deep.eq(["assignment"]);
                    });
                },
            );
        });

        it("is refused to a team leader of another ministry's team", () => {
            defaultTeam(ministryB).then((otherTeam) => {
                api(ADMIN_KEY, "POST", `${VOLUNTEER_URL}/scopes`, {
                    personId: PERSON_PLAIN,
                    scopeType: "team",
                    scopeId: otherTeam,
                }, [200, 201]);
            });
            assign(PLAINAUTH_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A, { accepted: true }, 403);

            api(ADMIN_KEY, "GET", `${VOLUNTEER_URL}/occurrences/${occurrenceOne}/staffing`).then((resp) => {
                const assigned = resp.body.requirements.flatMap((r) => r.assignments);
                expect(assigned.filter((a) => a.personId === POOL_MEMBER_A)).to.have.length(0);
            });
        });
    });

    describe("Volunteer v2 — GET /assignments/{id}/notifications is scoped (§4.8)", () => {
        let assignmentId = 0;

        before(() => {
            cleanupWorkflowRows();
            assign(COORDINATOR_KEY, occurrenceOne, posEspresso, POOL_MEMBER_A).then(
                (assignment) => {
                    assignmentId = assignment.id;
                },
            );
        });

        after(cleanupWorkflowRows);

        it("is refused without authentication", () => {
            cy.request({
                method: "GET",
                url: `${VOLUNTEER_URL}/assignments/${assignmentId}/notifications`,
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status).to.eq(401);
            });
        });

        it("is refused to a caller with no volunteer rights", () => {
            notifications(assignmentId, PLAINAUTH_KEY, 403);
        });

        it("is refused to the volunteer whose assignment it is", () => {
            // The member surface is /api/ministries/me; the coordinator read is not
            // a self-service endpoint (§3.3.3).
            notifications(assignmentId, SELFEDIT_KEY, 403);
        });

        it("is allowed to the coordinator of that ministry", () => {
            notifications(assignmentId, COORDINATOR_KEY).then((resp) => {
                expect(resp.body.notifications).to.have.length(1);
                expect(resp.body.notifications[0].assignmentId).to.eq(assignmentId);
            });
        });

        it("404s for an assignment that does not exist", () => {
            notifications(99999999, ADMIN_KEY, 404);
        });
    });

    describe("Volunteer v2 — midnight in notification emails (#14860)", () => {
        const dateFormatUrl = "/admin/api/system/config/sDateFormatLong";
        const dateTimeFormatUrl = "/admin/api/system/config/sDateTimeFormat";
        let originalDateFormat = null;
        let originalDateTimeFormat = null;

        beforeEach(resetWorkflow);

        afterEach(() => {
            restoreConfig(dateFormatUrl, originalDateFormat);
            restoreConfig(dateTimeFormatUrl, originalDateTimeFormat);
            originalDateFormat = null;
            originalDateTimeFormat = null;
        });

        for (const allDay of [false, true]) {
            it(allDay ? "keeps all-day shifts date-only" : "shows midnight for a timed shift", function () {
                requireMailpit(this);
                readConfig(dateFormatUrl).then((value) => {
                    originalDateFormat = value;
                });
                readConfig(dateTimeFormatUrl).then((value) => {
                    originalDateTimeFormat = value;
                });
                setConfig(LEAD_HOURS_URL, "0");
                setConfig(GAP_LEAD_HOURS_URL, "0");
                setConfig(dateFormatUrl, "m/d/Y");
                setConfig(dateTimeFormatUrl, "m/d/Y H:i");

                const day = isoDate(daysToNext(0) + 7);
                const nextDay = isoDate(daysToNext(0) + 8);
                const [year, month, date] = day.split("-");
                const monthName = new Intl.DateTimeFormat("en-US", {
                    month: "long",
                    timeZone: "UTC",
                }).format(new Date(Date.UTC(Number(year), Number(month) - 1, 1)));
                const expectedWhen = `${monthName} ${date} ${year}${allDay ? "" : " 00:00"}`;

                api(ADMIN_KEY, "POST", "/api/events", {
                    Title: `${EVENT_TITLE} ${allDay ? "all day" : "timed midnight"}`,
                    Type: CHURCH_SERVICE_TYPE,
                    Start: `${day} ${allDay ? "00:00:00" : "01:00:00"}`,
                    End: allDay ? `${nextDay} 00:00:00` : `${day} 02:00:00`,
                    PinnedCalendars: [],
                }).then(({ body }) => {
                    api(
                        ADMIN_KEY,
                        "POST",
                        `${VOLUNTEER_URL}/ministries/${ministryA}/staffed-events`,
                        {
                            eventId: body.eventId,
                            teamId: teamA,
                            startOffsetMinutes: -60,
                            requirements: [{ positionId: posEspresso, minCount: 1, maxCount: 1 }],
                        },
                        201,
                    ).then(({ body: staffed }) => {
                        expect(staffed.occurrence.start).to.eq(`${day} 00:00:00`);
                        assign(COORDINATOR_KEY, staffed.occurrence.id, posEspresso, POOL_MEMBER_A).then(
                            () => {
                                drain();
                                mailTo(MEMBER_A_EMAIL, "scheduled to serve").then((message) => {
                                    const when = (message.HTML || "").match(/When: ([^<\r\n]+)/);
                                    expect(when, "rendered When line").to.not.be.null;
                                    expect(when[1].trim()).to.eq(expectedWhen);
                                });
                            },
                        );
                    });
                });
            });
        }
    });
});
