/// <reference types="cypress" />

// Event type 3 "Other" has no seed events in July 2001.
const EVENT_TYPE = 3;
const DAY = "2001-07-01";
const HOUSEHOLDS = 200;

describe("Staff follow up with a large congregation from the attendance report", () => {
    const lastName = `FollowUp${Date.now()}`;
    let batchId;
    let eventId;
    let attendeeId;
    let familyId;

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
        const csv = ["FirstName,LastName,FamilyID,Address1,City,State,Zip", ...rows].join("\n");
        cy.get("#csv-import-form").invoke("data", "csrf").then((csrf) => {
            cy.window().then(async (win) => {
                const form = new win.FormData();
                form.append("csvFile", new win.Blob([csv], { type: "text/csv" }), "households.csv");
                const root = win.CRM?.root || "";
                const uploadRes = await win.fetch(`${root}/admin/api/import/csv/upload`, {
                    method: "POST",
                    headers: { "X-CSRF-Token": csrf },
                    body: form,
                    credentials: "same-origin",
                });
                expect(uploadRes.status).to.eq(200);
                const upload = await uploadRes.json();
                const mapping = Object.fromEntries((upload.headers || []).map((h) => [h, h]));
                return { token: upload.token, mapping };
            }).then(({ token, mapping }) => {
                return api("POST", "/admin/api/import/csv/execute", { token, mapping }).then(({ body }) => {
                    batchId = body.batchId;
                    expect(batchId).to.be.a("number").and.to.be.greaterThan(0);
                    expect(body.familiesCreated ?? body.families).to.eq(HOUSEHOLDS);
                });
            });
        });
    };

    // Recover by the run-specific surname if the import committed but its response was lost.
    const removeHouseholdsByName = () =>
        api("GET", `/api/persons/search/${lastName}`).then(({ body }) => {
            if (body.length === 0) {
                return;
            }

            const familyIds = [];
            body.forEach(({ objid }) => {
                api("GET", `/api/person/${objid}`).then(({ body: person }) => familyIds.push(person.FamId));
            });
            cy.then(() => cy.wrap(null)).then(() => cy.cleanupFamilies(familyIds));
            cy.then(removeHouseholdsByName);
        });

    const removeHouseholds = () => {
        if (!batchId) {
            return removeHouseholdsByName();
        }

        const batchUrl = `/admin/import/batches/${batchId}`;
        return cy.request(batchUrl).then(({ body }) => {
            return cy.window().then((win) => {
                const document = new win.DOMParser().parseFromString(body, "text/html");
                const csrf = document.querySelector('input[name="csrf_token"]')?.value;
                const confirmation = document.querySelector('input[name="confirmation"]')?.value;
                expect(csrf, "batch removal CSRF token").to.be.a("string").and.not.be.empty;
                expect(confirmation, "batch removal confirmation").to.be.a("string").and.not.be.empty;

                return cy.request({
                    method: "POST",
                    url: batchUrl,
                    form: true,
                    followRedirect: false,
                    body: { csrf_token: csrf, confirmation },
                }).then((response) => {
                    expect(response.status).to.eq(303);
                    expect(response.headers.location).to.include("/admin/import/batches");
                    return cy.visit("/admin/import/batches").then(() => {
                        cy.contains('[role="alert"]', "Import batch removed.").should("be.visible");
                        cy.get(`#importBatches tbody tr[data-batch-id="${batchId}"]`).should("not.exist");
                        return cy.makePrivateAdminAPICall("GET", `/api/person/${attendeeId}`, null, 404)
                            .then(() => cy.makePrivateAdminAPICall("GET", `/api/family/${familyId}`, null, 404));
                    });
                });
            });
        });
    };

    before(() => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
        cy.visit("/admin/import/people");
        importHouseholds();
        api("GET", `/api/persons/search/${lastName}`).then(({ body }) => {
            attendeeId = Number(body[0].objid);
            api("GET", `/api/person/${attendeeId}`).then(({ body: person }) => {
                familyId = Number(person.FamId);
            });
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
        if (eventId === undefined || attendeeId === undefined) {
            return removeHouseholds();
        }
        return api("DELETE", `/api/events/${eventId}/attendance/${attendeeId}`)
            .then(() => cy.cleanupEvents([eventId]))
            .then(() => removeHouseholds());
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
