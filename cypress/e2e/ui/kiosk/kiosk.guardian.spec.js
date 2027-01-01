/// <reference types="cypress" />

import { inOwnCookieJar } from "../../../support/cookie-jar";

describe("Kiosk guardian pickup flag (#8850)", () => {
    const runId = Date.now();
    const eventDate = new Date(Date.UTC(2091, 0, 1 + (Math.floor(runId / 1000) % 2500))).toISOString().slice(0, 10);

    const createdFamilyNames = [];
    const createdFamilies = [];
    const createdGroups = [];
    const createdEvents = [];
    const createdKiosks = [];
    let originalVisibility;

    const api = (method, url, body, status = 200) =>
        cy.makePrivateAdminAPICall(method, url, body, status);

    after(() => {
        cy.setupAdminSession();
        if (originalVisibility !== undefined) {
            inOwnCookieJar(() => cy.restoreSystemConfig("sKioskVisibilityTimestamp", originalVisibility));
        }
        createdKiosks.forEach((id) => api("DELETE", `/kiosk/api/devices/${id}`, null, [200, 404]));
        createdEvents.forEach((id) => api("DELETE", `/api/events/${id}`, null, [200, 404]));
        createdGroups.forEach((id) => api("DELETE", `/api/groups/${id}`, null, [200, 404]));
        createdFamilyNames.forEach((name) => {
            api("GET", `/api/persons/search/${name}`, null, 200).then(({ body }) => {
                cy.cleanupImportedPeople(body.map(({ objid }) => objid));
            });
        });
        cy.cleanupFamilies(createdFamilies);
    });

    it("saves guardian flags from family and person editors and sorts guardians first in kiosk picker", () => {
        const suffix = Cypress.currentRetry ? `r${Cypress.currentRetry}` : "";
        const familyName = `GuardianFam${runId}${suffix}`;
        const otherFamilyName = `GuardianOther${runId}${suffix}`;
        const groupName = `GuardianClass${runId}${suffix}`;
        createdFamilyNames.push(familyName);

        let averyId = null;
        let childId = null;
        let groupId = null;
        let eventId = null;
        let otherFamilyId = null;
        let kioskCookie = null;
        let kioskCookiePath = null;

        cy.getSystemConfig("sKioskVisibilityTimestamp").then((v) => {
            originalVisibility = v;
        });

        cy.adminRequestLogin();
        cy.visit("/people/family/new");
        cy.get("#FamilyName").type(familyName);

        // Member 1: Avery (Head, not marked guardian)
        cy.get("#FirstName1").type("Avery");
        cy.get("#LastName1").type(familyName);
        cy.get("#Role1").select("Head of Household");
        cy.get("#IsGuardian1").should("not.be.checked");

        // Member 2: Zara (Spouse, marked guardian)
        cy.get("#FirstName2").type("Zara");
        cy.get("#LastName2").type(familyName);
        cy.get("#Role2").select("Spouse");
        cy.get("#IsGuardian2").check().should("be.checked");

        // Member 3: Leo (Child)
        cy.get("#FirstName3").type("Leo");
        cy.get("#LastName3").type(familyName);
        cy.get("#Role3").select("Child");
        cy.get("#BirthMonth3").select("05");
        cy.get("#BirthDay3").select("10");
        cy.get("#BirthYear3").type("2020");

        cy.get('button[name="FamilySubmit"]').click();
        cy.location("pathname").should("match", /\/people\/family\/\d+$/);
        cy.location("pathname").then((pathname) => {
            createdFamilies.push(Number(pathname.split("/").pop()));
        });

        cy.then(() => {
            api("GET", `/api/persons/search/${familyName}`).then(({ body }) => {
                const avery = body.find(({ text }) => text.includes("Avery"));
                const leo = body.find(({ text }) => text.includes("Leo"));
                expect(avery, "Avery created").to.not.be.undefined;
                expect(leo, "Leo created").to.not.be.undefined;
                averyId = Number(avery.objid);
                childId = Number(leo.objid);
            });
        });

        cy.then(() => {
            api("POST", "/api/groups/", { groupName, description: "" }).then(({ body }) => {
                groupId = Number(body.Id);
                createdGroups.push(groupId);
                api("POST", `/api/groups/${groupId}/addperson/${childId}`, {});
                api("POST", "/api/events/quick-create", { groupId, date: eventDate }).then((ev) => {
                    eventId = Number(ev.body.eventId);
                    createdEvents.push(eventId);
                });
            });
        });

        cy.then(() => {
            api("GET", "/kiosk/api/devices").then((before) => {
                const existingIds = new Set((before.body.KioskDevices || []).map((k) => k.Id));
                api("POST", "/kiosk/api/allowRegistration");
                cy.clearCookies();
                cy.request({ url: "/kiosk/", failOnStatusCode: false });
                cy.getCookie("kioskCookie").then((cookie) => {
                    expect(cookie).to.not.be.null;
                    kioskCookie = cookie.value;
                    kioskCookiePath = cookie.path;
                });
                cy.setupAdminSession({ forceLogin: true });
                api("GET", "/kiosk/api/devices").then((after) => {
                    const device = (after.body.KioskDevices || []).find((k) => !existingIds.has(k.Id));
                    expect(device).to.not.be.undefined;
                    const kioskId = Number(device.Id);
                    createdKiosks.push(kioskId);
                    api("POST", `/kiosk/api/devices/${kioskId}/accept`);
                    api("POST", `/kiosk/api/devices/${kioskId}/assignment`, {
                        assignmentType: 1,
                        eventId,
                    });
                });
            });
        });

        // Verify Zara (guardian) sorts before Avery (non-guardian).
        cy.then(() => {
            cy.setCookie("kioskCookie", kioskCookie, { path: kioskCookiePath });
            cy.request(`/kiosk/device/activeClassMember/${childId}/family`).then(({ body }) => {
                expect(body.members.map(({ FirstName, isGuardian }) => [FirstName, isGuardian])).to.deep.eq([
                    ["Zara", true],
                    ["Avery", false],
                ]);
            });
        });

        // Toggle Avery as guardian via the person editor and confirm persistence.
        cy.then(() => {
            cy.adminRequestLogin();
            cy.visit(`/people/person/${averyId}/edit`);
            cy.get("#IsGuardian").should("not.be.checked").check();
            cy.get('button[name="PersonSubmit"]').click();
            cy.location("pathname").should("satisfy", (path) => path.endsWith(`/people/view/${averyId}`));
        });

        cy.then(() => {
            cy.setCookie("kioskCookie", kioskCookie, { path: kioskCookiePath });
            cy.request(`/kiosk/device/activeClassMember/${childId}/family`).then(({ body }) => {
                expect(body.members.map(({ FirstName, isGuardian }) => [FirstName, isGuardian])).to.deep.eq([
                    ["Avery", true],
                    ["Zara", true],
                ]);
            });
        });

        // General Groups API must not disclose the guardian flag.
        cy.then(() => {
            cy.setupAdminSession({ forceLogin: true });
            api("POST", `/api/groups/${groupId}/addperson/${averyId}`, {});
            api("GET", `/api/groups/${groupId}/members`).then(({ body }) => {
                const averyRow = (body.Person2group2roleP2g2rs || body).find(
                    (row) => Number(row.PersonId ?? row.Person?.Id) === averyId
                );
                expect(averyRow, "Avery in group roster").to.not.be.undefined;
                expect(averyRow.Person).to.not.have.property("IsGuardian");
            });
        });

        // Moving a flagged adult to another family clears guardian approval.
        cy.then(() => {
            cy.adminRequestLogin();
            cy.visit("/people/family/new");
            cy.get("#FamilyName").type(otherFamilyName);
            cy.get('button[name="FamilySubmit"]').click();
            cy.location("pathname").should("match", /\/people\/family\/\d+$/);
            cy.location("pathname").then((pathname) => {
                otherFamilyId = Number(pathname.split("/").pop());
                createdFamilies.push(otherFamilyId);
            });
        });

        cy.then(() => {
            cy.adminRequestLogin();
            cy.visit(`/people/person/${averyId}/edit`);
            cy.get("#familyId").siblings(".ts-wrapper").find(".ts-control").click();
            cy.get("#familyId-ts-control").clear().type(otherFamilyName);
            cy.get("#familyId-ts-dropdown .option").contains(otherFamilyName).click();
            cy.get('button[name="PersonSubmit"]').click();
            cy.location("pathname").should("satisfy", (path) => path.endsWith(`/people/view/${averyId}`));

            cy.visit(`/people/person/${averyId}/edit`);
            cy.get("#IsGuardian").should("not.be.checked");
        });
    });
});
