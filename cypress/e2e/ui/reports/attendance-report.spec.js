/// <reference types="cypress" />

import { deactivateFamilyOnly, reactivateFamilyOnly } from "../../../support/people-status-fixtures";
import { inOwnCookieJar } from "../../../support/cookie-jar";

// Event type 3 "Other" has no seed events in 2001, so every count below is exact.
const EVENT_TYPE = 3;
const CHURCH_SERVICE_TYPE = 1;
const FROM = "2001-03-01";
const TO = "2001-03-31";
const MAY_FROM = "2001-05-01";
const MAY_TO = "2001-05-31";

const ALWAYS = 2;
const HALF = 3;
const ONCE = 4;
const NEVER = 5;
const MEMBERS = [ALWAYS, HALF, ONCE, NEVER];
const VISITOR = 6;

const SUNDAYS = [
    { date: "2001-03-04", attendees: [ALWAYS, HALF, ONCE, VISITOR] },
    { date: "2001-03-11", attendees: [ALWAYS, HALF] },
    { date: "2001-03-18", attendees: [ALWAYS] },
    { date: "2001-03-25", attendees: [ALWAYS] },
];

const MAY_SUNDAYS = [
    { date: "2001-05-06", attendees: [ALWAYS, HALF, ONCE] },
    { date: "2001-05-13", attendees: [ALWAYS, HALF] },
    { date: "2001-05-20", attendees: [ALWAYS] },
];

const EXPECTED = {
    [ALWAYS]: ["4", "4", "100%"],
    [HALF]: ["2", "4", "50%"],
    [ONCE]: ["1", "4", "25%"],
    [NEVER]: ["0", "4", "0%"],
};

const groupIds = [];
const events = [];

const api = (method, url, body) => cy.makePrivateAdminAPICall(method, url, body, 200);

function createGroup(name) {
    return api("POST", "/api/groups/", { groupName: `${name} ${Date.now()}` }).then(({ body }) => {
        groupIds.push(body.Id);
        return cy.wrap(body.Id);
    });
}

function createEvent(date, attendees, { type = EVENT_TYPE, groupId } = {}) {
    api("POST", "/api/events", {
        Title: `Attendance report ${date}`,
        Type: type,
        PinnedCalendars: [],
        Start: `${date}T10:00:00`,
        End: `${date}T11:00:00`,
        ...(groupId ? { LinkedGroupId: groupId } : {}),
    }).then(({ body }) => {
        events.push({ id: body.eventId, attendees });
        attendees.forEach((personId) => {
            api("POST", `/api/events/${body.eventId}/checkin`, { personId });
        });
    });
}

function runReport({ groupId, eventType = String(EVENT_TYPE), threshold = "50", from = FROM, to = TO }) {
    cy.visit("/people/reports/attendance");
    cy.get("#eventType").select(eventType);
    cy.get("#from").clear().type(from);
    cy.get("#to").clear().type(to);
    cy.get("#group").select(String(groupId));
    cy.get("#threshold").clear().type(threshold);
    cy.get("#runReport").click();
    cy.location("search").should("include", `from=${from}`);
}

const row = (personId) => cy.get(`#reportResults tr[data-person-id="${personId}"]`);

const cells = ($row) => [...$row.find("td")].slice(0, 4).map((td) => td.textContent.trim());

const belowThreshold = () =>
    cy
        .get("#reportResults tr[data-below-threshold]")
        .then(($rows) => [...$rows].map((tr) => Number(tr.dataset.personId)).sort());

describe("church leader reviews attendance over a date range (#8650)", () => {
    let groupId;

    before(() => {
        createGroup("Attendance Congregation").then((id) => {
            groupId = id;
            MEMBERS.forEach((personId) => {
                api("POST", `/api/groups/${id}/addperson/${personId}`, {});
            });
            SUNDAYS.forEach(({ date, attendees }) => createEvent(date, attendees));
            MAY_SUNDAYS.forEach(({ date, attendees }) => createEvent(date, attendees));
            createEvent("2001-03-07", [NEVER], { type: CHURCH_SERVICE_TYPE });
            createEvent("2001-04-01", [NEVER]);
        });
        createGroup("Attendance Other Class").then((otherGroupId) => {
            createEvent("2001-03-14", [NEVER], { groupId: otherGroupId });
        });
    });

    after(() => {
        events.forEach(({ id, attendees }) => {
            attendees.forEach((personId) => {
                api("DELETE", `/api/events/${id}/attendance/${personId}`);
            });
        });
        cy.cleanupEvents(events.map(({ id }) => id));
        groupIds.forEach((id) => {
            api("DELETE", `/api/groups/${id}`);
        });
    });

    beforeEach(() => cy.setupStandardSession());

    // The family the inactive-family test deactivates. Restored in afterEach so a
    // failed assertion cannot leave the seed household inactive for later specs.
    let inactiveFamilyId;

    afterEach(() => {
        if (inactiveFamilyId !== undefined) {
            reactivateFamilyOnly(inactiveFamilyId);
            inactiveFamilyId = undefined;
        }
    });

    it("shows each member's percentage, highlights those below the threshold and exports the same rows", () => {
        runReport({ groupId });

        cy.get("#reportResults tbody tr[data-person-id]").should("have.length", MEMBERS.length);
        MEMBERS.forEach((personId) => {
            row(personId).should(($row) => {
                expect(cells($row).slice(1)).to.deep.equal(EXPECTED[personId]);
            });
        });
        belowThreshold().should("deep.equal", [ONCE, NEVER]);
        cy.get("#attendanceEvents").should("have.text", "4");
        cy.get("#attendanceAttendedOnce").should("have.text", "3 / 4");
        cy.get("#attendanceAverage").should("have.text", "43%");
        cy.get("#attendanceBelow").should("have.text", "2");

        cy.get("#reportResults tbody tr[data-person-id]").then(($rows) => {
            const shown = [...$rows].map((tr) => cells(Cypress.$(tr)));
            cy.get("#downloadCsv")
                .invoke("prop", "href")
                .then((href) => cy.downloadExport(href))
                .then(({ headers, body }) => {
                    expect(headers["content-type"]).to.include("text/csv");
                    const lines = body
                        .replace(/^﻿/, "")
                        .trim()
                        .split(/\r?\n/)
                        .map((line) => line.split(",").map((value) => value.replace(/^"|"$/g, "")));
                    expect(lines).to.deep.equal([["Name", "Events Attended", "Total Events", "Attendance %"], ...shown]);
                });
        });
    });

    it("charts the weekly attendance of the filtered range", () => {
        runReport({ groupId });

        // Weeks start on Sunday: Feb 25 (holds March 1) through March 25.
        cy.get("#attendanceChart .apexcharts-bar-area").should(($bars) => {
            expect([...$bars].map((bar) => bar.getAttribute("val"))).to.deep.equal(["0", "3", "2", "1", "1"]);
        });
    });

    it("follows a change of event type and threshold", () => {
        runReport({ groupId, eventType: "", threshold: "25" });

        cy.get("#attendanceEvents").should("have.text", "5");
        row(NEVER).should(($row) => {
            expect(cells($row).slice(1)).to.deep.equal(["1", "5", "20%"]);
        });
        belowThreshold().should("deep.equal", [ONCE, NEVER]);
        cy.get("#attendanceChart .apexcharts-bar-area").should(($bars) => {
            expect([...$bars].map((bar) => bar.getAttribute("val"))).to.deep.equal(["0", "4", "2", "1", "1"]);
        });
    });

    it("shows only the rows below the threshold, keeping the totals and the exports in step", () => {
        runReport({ groupId });
        cy.get("#belowOnly").check();
        cy.get("#runReport").click();
        cy.location("search").should("include", "belowOnly=1");

        cy.get("#belowOnly").should("be.checked");
        cy.get("#reportResults tbody tr[data-person-id]").should("have.length", 2);
        belowThreshold().should("deep.equal", [ONCE, NEVER]);
        cy.get("#resultCount").should("have.text", "2");
        cy.get("#attendanceAttendedOnce").should("have.text", "3 / 4");
        cy.get("#attendanceAverage").should("have.text", "43%");
        cy.get('#labelsForm input[name="belowOnly"]').should("have.value", "1");
        cy.get("#downloadCsv")
            .invoke("prop", "href")
            .then((href) => cy.downloadExport(href))
            .then(({ body }) => {
                expect(body.trim().split(/\r?\n/)).to.have.length(3);
            });
    });

    it("marks the people whose family is inactive", () => {
        // The fixture read uses the admin API key, whose response carries a session
        // cookie of its own; run it in its own cookie jar so it cannot replace the
        // staff session setupStandardSession() put in the browser (cookie-jar.js).
        let familyId;
        inOwnCookieJar(() =>
            api("GET", `/api/person/${NEVER}`).then(({ body }) => {
                familyId = body.FamId;
            }),
        ).then(() => {
            inactiveFamilyId = familyId;
            deactivateFamilyOnly(familyId);
            runReport({ groupId });

            row(NEVER).find(".inactive-family").should("be.visible");
            cy.get("#inactiveFamilyNotice").should("be.visible");
            reactivateFamilyOnly(familyId);
            cy.reload();
            row(NEVER).find(".inactive-family").should("not.exist");
        });
    });

    it("rounds a percentage down so it agrees with the threshold badge", () => {
        runReport({ groupId, threshold: "67", from: MAY_FROM, to: MAY_TO });

        row(HALF).should(($row) => {
            expect(cells($row).slice(1)).to.deep.equal(["2", "3", "66%"]);
        });
        belowThreshold().should("deep.equal", [HALF, ONCE, NEVER]);
        cy.get("#downloadCsv")
            .invoke("prop", "href")
            .then((href) => cy.downloadExport(href))
            .its("body")
            .should("include", "66%")
            .and("not.include", "67%");
    });
});
