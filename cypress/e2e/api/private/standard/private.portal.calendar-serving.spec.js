/// <reference types="cypress" />

import { absoluteUrl } from "../../../../support/urls";

/**
 * Member Portal calendar feed — "My serving" (#14880). The member's own serving
 * dates in their calendar subscription, opt-in, read on every fetch.
 */
const VOLUNTEER_URL = "/api/ministries";
const MINISTRIES_URL = `${VOLUNTEER_URL}/ministries`;
const SUBSCRIPTION_URL = "/api/portal/calendar/subscription";

const PREFIX = "FEED14880";
const MINISTRY_NAME = `${PREFIX} Hospitality`;
const POSITION_NAME = `${PREFIX} Greeter`;
const MEMBER = { personId: 100, familyId: 20 };
const PUBLIC_CALENDAR_ID = 1;

let ministryId = 0;
let teamName = "";
let positionId = 0;
let feedUrl = "";
const eventIds = [];
const assignments = {};
const saved = {};

const admin = (method, url, body, status = 200) => cy.makePrivateAdminAPICall(method, url, body, status);

const isoDate = (offsetDays) => {
    const d = new Date();
    d.setHours(12, 0, 0, 0);
    d.setDate(d.getDate() + offsetDays);
    const pad = (n) => String(n).padStart(2, "0");
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
};

const withCsrfToken = (callback) => {
    cy.request("/portal/profile/edit").then((response) => {
        const match = response.body.match(/name="csrf_token"\s+value="([a-f0-9]+)"/i);
        expect(match, "csrf_token hidden field present in the portal form").to.not.be.null;
        callback(match[1]);
    });
};

const putSubscription = (body, token, status = 200) =>
    cy
        .request({
            method: "PUT",
            url: SUBSCRIPTION_URL,
            body,
            failOnStatusCode: false,
            headers: { "content-type": "application/json", "X-CSRF-Token": token },
        })
        .then((response) => {
            expect(response.status).to.eq(status);
            return response;
        });

/** Save as the member, and keep a working feed address. */
const saveAsMember = (body) => {
    cy.signInAsMember(MEMBER.personId);
    withCsrfToken((token) => {
        putSubscription(body, token).then((response) => {
            if (response.body.url) {
                feedUrl = response.body.url;
            }
        });
    });
};

const fetchFeed = (status = 200) => {
    cy.clearCookies();
    return cy.request({ method: "GET", url: feedUrl, failOnStatusCode: false }).then((response) => {
        expect(response.status).to.eq(status);
        return response.body;
    });
};

/** Each VEVENT as its unfolded lines, keyed by UID. */
const eventsByUid = (ics) => {
    const unfolded = ics.replace(/\r\n[ \t]/g, "");
    const events = {};
    for (const block of unfolded.split("BEGIN:VEVENT").slice(1)) {
        const lines = block.split("END:VEVENT")[0].split("\r\n").filter(Boolean);
        const uid = lines.find((line) => line.startsWith("UID:"))?.slice(4);
        events[uid] = lines;
    }
    return events;
};

const uidOf = (key) => `volunteer-assignment-${assignments[key]}@`;
const entry = (ics, key) => {
    const events = eventsByUid(ics);
    const uid = Object.keys(events).find((candidate) => candidate.startsWith(uidOf(key)));
    return uid ? events[uid] : null;
};

/** A staffed event `offsetDays` ahead with the member assigned, answered with `status`. */
const assignOn = (key, offsetDays, status) => {
    admin(
        "POST",
        `${MINISTRIES_URL}/${ministryId}/events`,
        { title: `${PREFIX} ${key}`, eventTypeId: 1, date: isoDate(offsetDays), startTime: "09:00", endTime: "10:00" },
        201,
    ).then((events) => {
        const eventId = events.body.events[0].id;
        eventIds.push(eventId);
        assignments[`${key}Event`] = eventId;
        admin("GET", `${MINISTRIES_URL}/${ministryId}`).then((detail) => {
            admin(
                "POST",
                `${MINISTRIES_URL}/${ministryId}/staffed-events`,
                {
                    eventId,
                    teamId: detail.body.teams[0].id,
                    startOffsetMinutes: -30,
                    endOffsetMinutes: 0,
                    requirements: [{ positionId, minCount: 1, maxCount: 1 }],
                },
                201,
            ).then((staffed) => {
                const occurrenceId = staffed.body.occurrence.id;
                assignments[`${key}Occurrence`] = occurrenceId;
                admin(
                    "POST",
                    `${VOLUNTEER_URL}/occurrences/${occurrenceId}/assignments`,
                    { positionId, personId: MEMBER.personId, allowOutsidePool: true },
                    201,
                ).then((created) => {
                    assignments[key] = created.body.assignment.id;
                    if (status !== "pending") {
                        admin("POST", `${VOLUNTEER_URL}/assignments/${created.body.assignment.id}/status`, { status });
                    }
                });
            });
        });
    });
};

const cleanupFixtures = () => {
    admin("GET", MINISTRIES_URL).then((resp) => {
        for (const ministry of resp.body.ministries) {
            if (ministry.name.startsWith(PREFIX)) {
                admin("POST", `${MINISTRIES_URL}/${ministry.id}`, { active: false }, [200, 404]);
                admin("DELETE", `${MINISTRIES_URL}/${ministry.id}`, null, [200, 404]);
            }
        }
    });
};

before(() => {
    cy.rememberTestEnv(["admin.api.key"]);
    cy.useChurchTimeZone();
    ["bPortalShowVolunteer", "iVolunteerReminderLeadHours", "bMemberSignIn"].forEach((name) => {
        cy.getSystemConfig(name).then((value) => {
            saved[name] = value;
        });
    });
});

after(() => {
    cy.useHostTimeZone();
});

describe("Member Portal calendar feed — My serving", () => {
    before(() => {
        cleanupFixtures();
        cy.setSystemConfig("bPortalShowVolunteer", "1");
        cy.setSystemConfig("iVolunteerReminderLeadHours", "48");
        admin("POST", "/admin/api/member-portal/calendars", { visible: [{ type: "calendar", id: PUBLIC_CALENDAR_ID }] });

        admin("POST", MINISTRIES_URL, { name: MINISTRY_NAME, description: "#14880 fixture" }, 201).then((resp) => {
            ministryId = resp.body.ministry.id;
            admin("GET", `${MINISTRIES_URL}/${ministryId}`).then((detail) => {
                teamName = detail.body.teams[0].name;
                admin("POST", `${MINISTRIES_URL}/${ministryId}/positions`, { name: POSITION_NAME, teamId: detail.body.teams[0].id, order: 0 }, 201).then(
                    (created) => {
                        positionId = created.body.position.id;
                        admin("POST", `${VOLUNTEER_URL}/positions/${positionId}/qualifications`, { personId: MEMBER.personId }, [200, 201]);
                        assignOn("accepted", 5, "accepted");
                        assignOn("pending", 12, "pending");
                        assignOn("declined", 19, "declined");
                        assignOn("cancelledDate", 26, "accepted");
                    },
                );
            });
        });
        cy.then(() => admin("POST", `${VOLUNTEER_URL}/occurrences/${assignments.cancelledDateOccurrence}/status`, { status: "cancelled" }));
    });

    after(() => {
        cy.restoreSystemConfig("bMemberSignIn", saved.bMemberSignIn);
        admin("POST", `/admin/api/person/${MEMBER.personId}/sign-in/enable`, null, [200, 404, 409]);
        admin("POST", `/api/person/${MEMBER.personId}/activate/true`);
        cy.restoreSystemConfig("bPortalShowVolunteer", saved.bPortalShowVolunteer);
        cy.restoreSystemConfig("iVolunteerReminderLeadHours", saved.iVolunteerReminderLeadHours);
        cy.signInAsMember(MEMBER.personId);
        withCsrfToken((token) => putSubscription({ calendars: [`calendar:${PUBLIC_CALENDAR_ID}`], serving: false }, token));
        cy.clearCookies();
        cleanupFixtures();
        cy.cleanupEvents(eventIds);
        admin("POST", "/admin/api/member-portal/calendars", { visible: [] });
    });

    it("offers My serving unticked, and leaves serving dates out until it is ticked", () => {
        cy.signInAsMember(MEMBER.personId);
        cy.request(SUBSCRIPTION_URL).its("body.serving").should("deep.equal", { selected: false });
        saveAsMember({ calendars: [`calendar:${PUBLIC_CALENDAR_ID}`] });
        cy.then(() => {
            if (!feedUrl) {
                withCsrfToken((token) =>
                    cy
                        .request({ method: "POST", url: `${SUBSCRIPTION_URL}/reset`, headers: { "X-CSRF-Token": token } })
                        .then((response) => {
                            feedUrl = response.body.url;
                        }),
                );
            }
        });
        fetchFeed().should("not.include", "volunteer-assignment-");
    });

    it("carries accepted dates as Serving and unanswered ones as Asked to serve, each with the reminder alarm", () => {
        saveAsMember({ calendars: [`calendar:${PUBLIC_CALENDAR_ID}`], serving: true });
        cy.signInAsMember(MEMBER.personId);
        cy.request(SUBSCRIPTION_URL).its("body.serving").should("deep.equal", { selected: true });

        fetchFeed().then((ics) => {
            const accepted = entry(ics, "accepted");
            expect(accepted, "accepted entry").to.not.be.null;
            expect(accepted).to.include(`SUMMARY:Serving: ${POSITION_NAME} (${teamName})`);
            expect(accepted).to.include("STATUS:CONFIRMED");
            expect(accepted).to.include("TRIGGER:-PT2880M");

            const pending = entry(ics, "pending");
            expect(pending, "pending entry").to.not.be.null;
            expect(pending).to.include(`SUMMARY:Asked to serve: ${POSITION_NAME} (${teamName})`);
            expect(pending).to.include("STATUS:TENTATIVE");
            expect(pending).to.include("TRIGGER:-PT2880M");
            expect(pending.find((line) => line.startsWith("DESCRIPTION:"))).to.include(absoluteUrl("/portal/volunteer/schedule"));

            expect(entry(ics, "declined"), "a declined date is left out").to.be.null;
        });
    });

    it("keeps a cancelled date with Cancelled in front, free time and no alarm", () => {
        fetchFeed().then((ics) => {
            const cancelled = entry(ics, "cancelledDate");
            expect(cancelled, "cancelled entry").to.not.be.null;
            expect(cancelled).to.include(`SUMMARY:Cancelled: ${POSITION_NAME} (${teamName})`);
            expect(cancelled.some((line) => line.startsWith("STATUS:")), "no STATUS, so no app hides it").to.eq(false);
            expect(cancelled).to.include("TRANSP:TRANSPARENT");
            expect(cancelled).to.not.include("BEGIN:VALARM");
        });
    });

    it("starts at the volunteers' time, and a moved event moves the same entry", () => {
        let before = "";
        fetchFeed().then((ics) => {
            before = entry(ics, "accepted").find((line) => line.startsWith("DTSTART"));
        });
        cy.then(() =>
            admin("POST", `/api/events/${assignments.acceptedEvent}`, {
                Start: `${isoDate(6)} 11:00:00`,
                End: `${isoDate(6)} 12:00:00`,
            }),
        );
        fetchFeed().then((ics) => {
            const moved = entry(ics, "accepted");
            expect(moved, "same UID after the move").to.not.be.null;
            const after = moved.find((line) => line.startsWith("DTSTART"));
            expect(after).to.not.eq(before);
            const start = new Date(after.replace(/^DTSTART:(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z$/, "$1-$2-$3T$4:$5:$6Z"));
            const end = new Date(
                moved
                    .find((line) => line.startsWith("DTEND"))
                    .replace(/^DTEND:(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z$/, "$1-$2-$3T$4:$5:$6Z"),
            );
            expect(end - start, "30 minutes before the event, until it ends").to.eq(90 * 60 * 1000);
        });
    });

    it("adds no alarm while reminders are off", () => {
        cy.setSystemConfig("iVolunteerReminderLeadHours", "0");
        fetchFeed().then((ics) => {
            expect(entry(ics, "accepted")).to.not.be.null;
            expect(ics).to.not.include("BEGIN:VALARM");
        });
        cy.setSystemConfig("iVolunteerReminderLeadHours", "48");
    });

    it("drops serving dates, and the choice, while volunteering is off in the portal", () => {
        cy.setSystemConfig("bPortalShowVolunteer", "0");
        fetchFeed().should("not.include", "volunteer-assignment-");
        cy.signInAsMember(MEMBER.personId);
        cy.request(SUBSCRIPTION_URL).its("body.serving").should("be.null");
        withCsrfToken((token) =>
            putSubscription({ calendars: [`calendar:${PUBLIC_CALENDAR_ID}`], serving: true }, token, 400),
        );
        cy.setSystemConfig("bPortalShowVolunteer", "1");
        fetchFeed().should("include", "volunteer-assignment-");
    });

    it("keeps serving while member sign-in is off", () => {
        cy.setSystemConfig("bMemberSignIn", "0");
        fetchFeed().then((ics) => {
            expect(ics).to.include("BEGIN:VCALENDAR");
            expect(entry(ics, "accepted"), "the feed still carries serving dates").to.not.be.null;
        });
        cy.restoreSystemConfig("bMemberSignIn", saved.bMemberSignIn);
    });

    it("stops answering for a member whose sign-in is disabled or who is marked inactive", () => {
        admin("POST", `/admin/api/person/${MEMBER.personId}/sign-in/disable`, { reason: "#14880 spec" });
        fetchFeed(404);
        admin("POST", `/admin/api/person/${MEMBER.personId}/sign-in/enable`);
        fetchFeed(200);

        admin("POST", `/api/person/${MEMBER.personId}/activate/false`);
        fetchFeed(404);
        admin("POST", `/api/person/${MEMBER.personId}/activate/true`);
        fetchFeed(200);
    });

    it("drops a member's dates when they are taken off the ministry", () => {
        admin("DELETE", `${MINISTRIES_URL}/${ministryId}/volunteers/${MEMBER.personId}`);
        fetchFeed().then((ics) => {
            expect(entry(ics, "accepted"), "accepted date cancelled with the removal").to.be.null;
            expect(entry(ics, "pending"), "pending date cancelled with the removal").to.be.null;
        });
    });
});
