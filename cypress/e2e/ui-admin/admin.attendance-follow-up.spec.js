/// <reference types="cypress" />

// Event type 3 "Other" has no seed events in July 2001.
const EVENT_TYPE = 3;
const DAY = "2001-07-01";
const HOUSEHOLDS = 200;

describe("Staff follow up with a large congregation from the attendance report", () => {
    const lastName = `FollowUp${Date.now()}`;
    let eventId;
    let attendeeId;

    const api = (method, url, body = null) => cy.makePrivateAdminAPICall(method, url, body, 200);

    const rowIds = () =>
        cy
            .get("#reportResults tbody tr[data-person-id]")
            .then(($rows) => [...$rows].map((tr) => Number(tr.dataset.personId)));

    const importHouseholds = () => {
        const rows = Array.from(
            { length: HOUSEHOLDS },
            (_, i) => `Person${i},${lastName},${i + 1},${i + 1} Main St,${lastName}ville,IL,62704`,
        );
        cy.visit("/admin/import/people");
        // A submit before the page binds its handler posts the form natively.
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });
        cy.get("#csvFile").selectFile(
            {
                contents: Cypress.Buffer.from(["FirstName,LastName,FamilyID,Address1,City,State,Zip", ...rows].join("\n")),
                fileName: "households.csv",
                mimeType: "text/csv",
            },
            { force: true },
        );
        cy.get("#csv-import-form").submit();
        cy.get("#mapping-card").should("be.visible");
        cy.get("#execute-import").click();
        cy.get("#summary-families", { timeout: 120000 }).should("have.text", String(HOUSEHOLDS));
    };

    // Person search answers 15 at a time, so delete until it finds nobody.
    const removeHouseholds = () =>
        api("GET", `/api/persons/search/${lastName}`).then(({ body }) => {
            if (body.length === 0) {
                return;
            }
            const familyIds = [];
            body.forEach(({ objid }) => {
                api("GET", `/api/person/${objid}`).then(({ body: person }) => familyIds.push(person.FamId));
            });
            cy.then(() => cy.cleanupFamilies(familyIds));
            cy.then(removeHouseholds);
        });

    before(() => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
        importHouseholds();
        api("GET", `/api/persons/search/${lastName}`).then(({ body }) => {
            attendeeId = Number(body[0].objid);
            api("POST", "/api/events", {
                Title: `Follow up ${lastName}`,
                Type: EVENT_TYPE,
                PinnedCalendars: [],
                Start: `${DAY}T10:00:00`,
                End: `${DAY}T11:00:00`,
            }).then(({ body: event }) => {
                eventId = event.eventId;
                api("POST", `/api/events/${eventId}/checkin`, { personId: attendeeId });
            });
        });
    });

    beforeEach(() => cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 }));

    after(() => {
        api("DELETE", `/api/events/${eventId}/attendance/${attendeeId}`);
        cy.cleanupEvents([eventId]);
        removeHouseholds();
    });

    it("filters to those below the threshold and sends only them to the cart and labels", () => {
        const report = `/people/reports/attendance?eventType=${EVENT_TYPE}&from=${DAY}&to=${DAY}`;
        cy.visit(report);
        rowIds().then((everyone) => {
            expect(everyone.length).to.be.at.least(HOUSEHOLDS);

            cy.get("#belowOnly").check();
            cy.get("#runReport").click();
            cy.location("search").should("include", "belowOnly=1");

            rowIds().then((shown) => {
                expect(shown).to.have.length(everyone.length - 1);
                expect(shown).not.to.include(attendeeId);

                cy.request("DELETE", "/api/cart/", {});
                cy.intercept("POST", "**/api/cart/").as("addToCart");
                cy.get("#addAllToCart").click();
                cy.wait("@addToCart");
                cy.request("/api/cart/").then(({ body }) => {
                    expect([...body.PeopleCart].sort()).to.deep.equal([...shown].sort());
                });
                cy.request("DELETE", "/api/cart/", {});
            });

            cy.get("#labelsForm").then(($form) => {
                const query = new URLSearchParams($form.serialize());
                query.set("filetype", "CSV");
                query.set("groupbymode", "indiv");
                cy.request(`${$form.prop("action")}?${query}`).then(({ body }) => {
                    const labelled = body.split(/\r?\n/).filter((line) => line.includes(`${lastName}ville`));
                    expect(labelled).to.have.length(HOUSEHOLDS - 1);
                });
            });
        });
    });
});
