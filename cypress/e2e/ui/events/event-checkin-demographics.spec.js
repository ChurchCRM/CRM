/// <reference types="cypress" />

describe("Event check-in attendance demographics (#5619)", () => {
    const runId = Date.now();

    const eventIds = [];
    const groupIds = [];
    const familyIds = [];
    const memberIds = {};
    const allMemberIds = [];

    const api = (method, url, body, status = 200) =>
        cy.makePrivateAdminAPICall(method, url, body, status);

    after(() => {
        cy.setupAdminSession();
        eventIds.forEach((eid) => {
            allMemberIds.forEach((pid) => {
                api("POST", `/api/events/${eid}/checkout`, { personId: pid }, [200, 400, 404]);
            });
            api("DELETE", `/api/events/${eid}`, null, [200, 404]);
        });
        groupIds.forEach((gid) => {
            api("DELETE", `/api/groups/${gid}`, null, [200, 404]);
        });
        if (familyIds.length > 0) {
            cy.cleanupFamilies(familyIds);
        }
    });

    it("counts checked-in attendees across the five demographic buckets and updates live", () => {
        const suffix = `${runId}-${Cypress.currentRetry || 0}`;
        const curFamilyName = `DemogFam${suffix}`;
        const curGroupName = `DemogGrp${suffix}`;
        const curEventTitle = `DemogEvt${suffix}`;
        let groupId = null;
        let eventId = null;
        cy.adminRequestLogin();
        cy.intercept("GET", "**/api/events/*/roster").as("roster");

        // Create a mixed family: Man, Woman, Boy, Girl, Unassigned
        cy.visit("/people/family/new");
        cy.get("#FamilyName").type(curFamilyName);
        const seed = [
            ["Man", "1", "Head of Household"],
            ["Woman", "2", "Spouse"],
            ["Boy", "1", "Child"],
            ["Girl", "2", "Child"],
            ["Unknown", "0", "Head of Household"],
        ];
        seed.forEach(([firstName, gender, role], idx) => {
            const row = idx + 1;
            if (row > 4) {
                cy.get("#addFamilyMemberRow").click();
            }
            cy.get(`#FirstName${row}`).type(firstName);
            cy.get(`#LastName${row}`).type(curFamilyName);
            cy.get(`#Gender${row}`).select(gender);
            cy.get(`#Role${row}`).select(role);
        });
        cy.get('button[name="FamilySubmit"]').click();
        cy.location("pathname").should("match", /\/people\/family\/\d+$/);
        cy.location("pathname").then((pathname) => {
            familyIds.push(Number(pathname.split("/").pop()));
        });

        cy.then(() => {
            api("GET", `/api/persons/search/${curFamilyName}`).then(({ body }) => {
                for (const p of body) {
                    const first = p.text.split(" ")[0];
                    const pid = Number(p.objid);
                    memberIds[first] = pid;
                    allMemberIds.push(pid);
                }
                expect(Object.keys(memberIds)).to.have.length(5);
            });
        });

        cy.then(() => {
            api("POST", "/api/groups/", { groupName: curGroupName, description: "" }).then(({ body }) => {
                groupId = Number(body.Id);
                groupIds.push(groupId);
                Object.values(memberIds).forEach((pid) => {
                    api("POST", `/api/groups/${groupId}/addperson/${pid}`, {});
                });
                api("POST", "/api/events", {
                    Type: 1,
                    Title: curEventTitle,
                    Desc: "",
                    Text: "",
                    Start: "2091-07-01 09:00:00",
                    End: "2091-07-01 10:00:00",
                    LinkedGroupId: groupId,
                    PinnedCalendars: [],
                }).then((ev) => {
                    eventId = Number(ev.body.eventId);
                    eventIds.push(eventId);
                });
            });
        });

        // Waiting members are not counted
        cy.then(() => {
            cy.visit(`/event/checkin/${eventId}`);
            cy.wait("@roster");
            cy.get('#rosterDemographics [data-demographic="men"]').should("contain.text", "Men: 0");
            cy.get('#rosterDemographics [data-demographic="women"]').should("contain.text", "Women: 0");
            cy.get('#rosterDemographics [data-demographic="boys"]').should("contain.text", "Boys: 0");
            cy.get('#rosterDemographics [data-demographic="girls"]').should("contain.text", "Girls: 0");
            cy.get('#rosterDemographics [data-demographic="unassigned"]').should("contain.text", "Unassigned: 0");
        });

        // Check in Boy via the roster UI and verify live badge update before reload
        cy.then(() => {
            cy.intercept("POST", `**/api/events/${eventId}/checkin`).as("checkin");
            cy.intercept("POST", `**/api/events/${eventId}/checkout`).as("checkout");
            cy.get(`.roster-action-btn[data-action="checkin"][data-person-id="${memberIds.Boy}"]`).click();
            cy.wait("@checkin");
            cy.get('#rosterDemographics [data-demographic="boys"]').should("contain.text", "Boys: 1");
            cy.get('#rosterDemographics [data-demographic="men"]').should("contain.text", "Men: 0");
        });

        // Check in the remaining 4 via API and verify roster payload + persisted UI
        cy.then(() => {
            Object.entries(memberIds)
                .filter(([first]) => first !== "Boy")
                .forEach(([, pid]) => {
                    api("POST", `/api/events/${eventId}/checkin`, { personId: pid });
                });
            api("GET", `/api/events/${eventId}/roster`).then(({ body }) => {
                expect(body.stats.demographics).to.deep.eq({
                    men: 1,
                    women: 1,
                    boys: 1,
                    girls: 1,
                    unassigned: 1,
                });
            });
            cy.visit(`/event/checkin/${eventId}`);
            cy.wait("@roster");
            cy.get('#rosterDemographics [data-demographic="men"]').should("contain.text", "Men: 1");
            cy.get('#rosterDemographics [data-demographic="women"]').should("contain.text", "Women: 1");
            cy.get('#rosterDemographics [data-demographic="boys"]').should("contain.text", "Boys: 1");
            cy.get('#rosterDemographics [data-demographic="girls"]').should("contain.text", "Girls: 1");
            cy.get('#rosterDemographics [data-demographic="unassigned"]').should("contain.text", "Unassigned: 1");
        });

        // Check out Boy via the roster UI, verify live badge decrement before reload, then verify persistence
        cy.then(() => {
            cy.get(`#checkedInList .roster-action-btn[data-action="checkout"][data-person-id="${memberIds.Boy}"]`).click();
            cy.wait("@checkout");
            cy.get('#rosterDemographics [data-demographic="boys"]').should("contain.text", "Boys: 0");
            cy.get('#rosterDemographics [data-demographic="men"]').should("contain.text", "Men: 1");
            cy.visit(`/event/checkin/${eventId}`);
            cy.wait("@roster");
            cy.get('#rosterDemographics [data-demographic="boys"]').should("contain.text", "Boys: 0");
            cy.get('#rosterDemographics [data-demographic="men"]').should("contain.text", "Men: 1");
        });
    });
});
