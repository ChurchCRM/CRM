/// <reference types="cypress" />

describe("Event check-in attendance demographics (#5619)", () => {
    const runId = Date.now();
    const familyName = `DemogFam${runId}`;
    const groupName = `DemogGrp${runId}`;
    const eventTitle = `DemogEvt${runId}`;

    let familyId = null;
    let groupId = null;
    let eventId = null;
    const memberIds = {};

    const api = (method, url, body, status = 200) =>
        cy.makePrivateAdminAPICall(method, url, body, status);

    after(() => {
        cy.setupAdminSession();
        if (eventId) {
            api("DELETE", `/api/events/${eventId}`, null, [200, 404]);
        }
        if (groupId) {
            api("DELETE", `/api/groups/${groupId}`, null, [200, 404]);
        }
        if (familyId) {
            cy.cleanupFamilies([familyId]);
        }
    });

    it("counts checked-in attendees across the five demographic buckets and updates live", () => {
        cy.adminRequestLogin();

        // Create a mixed family: Man, Woman, Boy, Girl, Unassigned
        cy.visit("/people/family/new");
        cy.get("#FamilyName").type(familyName);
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
            cy.get(`#LastName${row}`).type(familyName);
            cy.get(`#Gender${row}`).select(gender);
            cy.get(`#Role${row}`).select(role);
        });
        cy.get('button[name="FamilySubmit"]').click();
        cy.location("pathname").should("match", /\/people\/family\/\d+$/);
        cy.location("pathname").then((pathname) => {
            familyId = Number(pathname.split("/").pop());
        });

        cy.then(() => {
            api("GET", `/api/persons/search/${familyName}`).then(({ body }) => {
                for (const p of body) {
                    const first = p.text.split(" ")[0];
                    memberIds[first] = Number(p.objid);
                }
                expect(Object.keys(memberIds)).to.have.length(5);
            });
        });

        cy.then(() => {
            api("POST", "/api/groups/", { groupName, description: "" }).then(({ body }) => {
                groupId = Number(body.Id);
                Object.values(memberIds).forEach((pid) => {
                    api("POST", `/api/groups/${groupId}/addperson/${pid}`, {});
                });
                api("POST", "/api/events", {
                    Type: 1,
                    Title: eventTitle,
                    Desc: "",
                    Text: "",
                    Start: "2091-07-01 09:00:00",
                    End: "2091-07-01 10:00:00",
                    LinkedGroupId: groupId,
                    PinnedCalendars: [],
                }).then((ev) => {
                    eventId = Number(ev.body.eventId);
                });
            });
        });

        // Waiting members are not counted
        cy.then(() => {
            cy.visit(`/event/checkin/${eventId}`);
            cy.get('#rosterDemographics [data-demographic="men"]').should("contain.text", "Men: 0");
            cy.get('#rosterDemographics [data-demographic="women"]').should("contain.text", "Women: 0");
            cy.get('#rosterDemographics [data-demographic="boys"]').should("contain.text", "Boys: 0");
            cy.get('#rosterDemographics [data-demographic="girls"]').should("contain.text", "Girls: 0");
            cy.get('#rosterDemographics [data-demographic="unassigned"]').should("contain.text", "Unassigned: 0");
        });

        // Check in all 5 via API and verify roster payload + UI
        cy.then(() => {
            Object.values(memberIds).forEach((pid) => {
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
            cy.get('#rosterDemographics [data-demographic="men"]').should("contain.text", "Men: 1");
            cy.get('#rosterDemographics [data-demographic="women"]').should("contain.text", "Women: 1");
            cy.get('#rosterDemographics [data-demographic="boys"]').should("contain.text", "Boys: 1");
            cy.get('#rosterDemographics [data-demographic="girls"]').should("contain.text", "Girls: 1");
            cy.get('#rosterDemographics [data-demographic="unassigned"]').should("contain.text", "Unassigned: 1");
        });

        // Check out one member (Boy) and verify bucket decrements
        cy.then(() => {
            api("POST", `/api/events/${eventId}/checkout`, { personId: memberIds.Boy });
            cy.visit(`/event/checkin/${eventId}`);
            cy.get('#rosterDemographics [data-demographic="boys"]').should("contain.text", "Boys: 0");
            cy.get('#rosterDemographics [data-demographic="men"]').should("contain.text", "Men: 1");
        });
    });
});
