/// <reference types="cypress" />

/**
 * API tests for Fundraiser CRUD endpoints
 *
 * Covers:
 *   GET    /api/fundraisers
 *   POST   /api/fundraisers
 *   GET    /api/fundraisers/{id}
 *   PUT    /api/fundraisers/{id}
 *   DELETE /api/fundraisers/{id}
 */
describe("API Private Fundraisers", () => {
    beforeEach(() => {
        cy.setupAdminApiSession();
    });

    describe("GET /api/fundraisers - List fundraisers", () => {
        it("Returns 200 with fundraisers array", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/fundraisers",
                null,
                200,
            ).then((response) => {
                expect(response.body).to.have.property("fundraisers");
                expect(response.body.fundraisers).to.be.an("array");
                const titles = response.body.fundraisers.map((fundraiser) => fundraiser.title);
                expect(titles).to.include.members([
                    "2016 Car Wash",
                    "Spring Silent Auction",
                    "Summer Harvest Raffle",
                    "Fall Festival Gala",
                    "Christmas Bazaar",
                ]);
            });
        });
    });

    describe("POST /api/fundraisers - Create fundraiser", () => {
        it("Creates a fundraiser and returns 201 with fundraiser object", () => {
            const title = `Cypress Test Fundraiser ${Date.now()}`;
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                {
                    title,
                    description: "Created by Cypress",
                    date: "2026-06-15",
                },
                201,
            ).then((response) => {
                expect(response.body).to.have.property("fundraiser");
                const fr = response.body.fundraiser;
                expect(fr.id).to.be.a("number");
                expect(fr.title).to.equal(title);
                expect(fr.description).to.equal("Created by Cypress");
                expect(fr.date).to.equal("2026-06-15");
                expect(fr.enteredBy).to.be.a("number");

                // Clean up
                cy.makePrivateAdminAPICall(
                    "DELETE",
                    `/api/fundraisers/${fr.id}`,
                    null,
                    200,
                );
            });
        });

        it("Defaults date to today when omitted", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: `Cypress FR no-date ${Date.now()}` },
                201,
            ).then((response) => {
                const fr = response.body.fundraiser;
                expect(fr.date).to.match(/^\d{4}-\d{2}-\d{2}$/);
                cy.makePrivateAdminAPICall(
                    "DELETE",
                    `/api/fundraisers/${fr.id}`,
                    null,
                    200,
                );
            });
        });

        it("Returns 400 when title is empty", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: "", description: "x" },
                400,
            );
        });

        it("Returns 400 for invalid date", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: "Bad date", date: "2026-13-40" },
                400,
            );
        });
    });

    describe("GET /api/fundraisers/{id} - Get fundraiser", () => {
        it("Returns 404 for non-existent fundraiser", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/fundraisers/999999",
                null,
                404,
            );
        });

        it("Round-trips a created fundraiser via GET", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: `Cypress FR GET ${Date.now()}` },
                201,
            ).then((createResp) => {
                const id = createResp.body.fundraiser.id;
                cy.makePrivateAdminAPICall(
                    "GET",
                    `/api/fundraisers/${id}`,
                    null,
                    200,
                ).then((getResp) => {
                    expect(getResp.body.fundraiser.id).to.equal(id);
                });
                cy.makePrivateAdminAPICall(
                    "DELETE",
                    `/api/fundraisers/${id}`,
                    null,
                    200,
                );
            });
        });
    });

    describe("PUT /api/fundraisers/{id} - Update fundraiser", () => {
        it("Returns 404 when updating a non-existent fundraiser", () => {
            cy.makePrivateAdminAPICall(
                "PUT",
                "/api/fundraisers/999999",
                { title: "nope" },
                404,
            );
        });

        it("Updates title, description, and date", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: `Cypress FR PUT ${Date.now()}` },
                201,
            ).then((createResp) => {
                const id = createResp.body.fundraiser.id;
                cy.makePrivateAdminAPICall(
                    "PUT",
                    `/api/fundraisers/${id}`,
                    {
                        title: "Updated Title",
                        description: "Updated Description",
                        date: "2026-12-31",
                    },
                    200,
                ).then((updateResp) => {
                    expect(updateResp.body.fundraiser.title).to.equal(
                        "Updated Title",
                    );
                    expect(updateResp.body.fundraiser.description).to.equal(
                        "Updated Description",
                    );
                    expect(updateResp.body.fundraiser.date).to.equal(
                        "2026-12-31",
                    );
                    cy.makePrivateAdminAPICall(
                        "PUT",
                        `/api/fundraisers/${id}`,
                        { date: updateResp.body.fundraiser.date },
                        200,
                    );
                });
                cy.makePrivateAdminAPICall(
                    "DELETE",
                    `/api/fundraisers/${id}`,
                    null,
                    200,
                );
            });
        });

        it("Returns 400 when clearing title", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: `Cypress FR empty-title ${Date.now()}` },
                201,
            ).then((createResp) => {
                const id = createResp.body.fundraiser.id;
                cy.makePrivateAdminAPICall(
                    "PUT",
                    `/api/fundraisers/${id}`,
                    { title: "" },
                    400,
                );
                cy.makePrivateAdminAPICall(
                    "DELETE",
                    `/api/fundraisers/${id}`,
                    null,
                    200,
                );
            });
        });
    });

    describe("DELETE /api/fundraisers/{id} - Delete fundraiser", () => {
        it("refuses to delete the seeded silent auction while its donated items remain", () => {
            cy.makePrivateAdminAPICall("DELETE", "/api/fundraisers/3", null, 409).then((response) => {
                expect(response.body.message).to.include("4 donated items");
            });
            cy.makePrivateAdminAPICall("GET", "/api/fundraisers/3", null, 200).then((response) => {
                expect(response.body.fundraiser.title).to.eq("Spring Silent Auction");
            });
        });

        it("refuses to delete a fundraiser that has buyer numbers and no donated items", () => {
            cy.setupAdminApiSession();
            cy.makePrivateAdminAPICall("POST", "/api/fundraisers", { title: `Cypress FR BUYERS ${Date.now()}` }, 201).then(
                (createResp) => {
                    const id = createResp.body.fundraiser.id;
                    const editor = `/fundraiser/${id}/paddle-numbers/editor`;
                    cy.request(editor).then((page) => {
                        const token = page.body.match(/name="csrf_token"\s+value="([a-f0-9]+)"/i)[1];
                        cy.request({
                            method: "POST",
                            url: editor,
                            form: true,
                            followRedirect: false,
                            body: { csrf_token: token, Num: "1", PerID: "2", PaddleNumSubmit: "Save" },
                        }).then((post) => {
                            const paddleId = post.headers.location.match(/\/editor\/(\d+)$/)[1];
                            cy.makePrivateAdminAPICall("DELETE", `/api/fundraisers/${id}`, null, 409).then((resp) => {
                                expect(resp.body.message).to.include("1 buyer numbers");
                            });
                            cy.makePrivateAdminAPICall("GET", `/api/fundraisers/${id}`, null, 200);
                            cy.request({
                                method: "POST",
                                url: `/fundraiser/${id}/paddle-numbers/${paddleId}/delete`,
                                form: true,
                                body: { csrf_token: token },
                            });
                            cy.makePrivateAdminAPICall("DELETE", `/api/fundraisers/${id}`, null, 200);
                        });
                    });
                },
            );
        });

        it("Returns 404 for non-existent fundraiser", () => {
            cy.makePrivateAdminAPICall(
                "DELETE",
                "/api/fundraisers/999999",
                null,
                404,
            );
        });

        it("Deletes an existing fundraiser", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: `Cypress FR DELETE ${Date.now()}` },
                201,
            ).then((createResp) => {
                const id = createResp.body.fundraiser.id;
                cy.makePrivateAdminAPICall(
                    "DELETE",
                    `/api/fundraisers/${id}`,
                    null,
                    200,
                ).then((delResp) => {
                    expect(delResp.body).to.have.property("success", true);
                });
                cy.makePrivateAdminAPICall(
                    "GET",
                    `/api/fundraisers/${id}`,
                    null,
                    404,
                );
            });
        });
    });

    describe("Tier-1 fields (endDate/status/goalAmount/type/fundId)", () => {
        it("Creates a fundraiser with all Tier-1 fields and round-trips them", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                {
                    title: `Cypress FR fields ${Date.now()}`,
                    date: "2026-06-01",
                    endDate: "2026-06-03",
                    status: "Planning",
                    type: "Gala",
                    goalAmount: 1500,
                    fundId: 2,
                },
                201,
            ).then((response) => {
                const fr = response.body.fundraiser;
                expect(fr.endDate).to.equal("2026-06-03");
                expect(fr.status).to.equal("Planning");
                expect(fr.type).to.equal("Gala");
                expect(fr.goalAmount).to.equal(1500);
                expect(fr.fundId).to.equal(2);
                cy.makePrivateAdminAPICall("DELETE", `/api/fundraisers/${fr.id}`, null, 200);
            });
        });

        it("Returns 400 for an invalid status value", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: `Cypress FR bad-status ${Date.now()}`, status: "Cancelled" },
                400,
            );
        });

        it("Returns 400 for an invalid type value", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: `Cypress FR bad-type ${Date.now()}`, type: "Bake Sale" },
                400,
            );
        });

        it("Returns 400 for a negative goalAmount", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: `Cypress FR neg-goal ${Date.now()}`, goalAmount: -50 },
                400,
            );
        });

        it("Returns 400 for a non-numeric goalAmount", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: `Cypress FR nan-goal ${Date.now()}`, goalAmount: "abc" },
                400,
            );
        });

        it("Returns 400 for an invalid endDate format", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: `Cypress FR bad-enddate ${Date.now()}`, date: "2026-06-01", endDate: "not-a-date" },
                400,
            );
        });

        it("Returns 400 when endDate precedes the start date", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: `Cypress FR enddate-before-start ${Date.now()}`, date: "2026-06-10", endDate: "2026-06-01" },
                400,
            );
        });

        it("Coerces a non-positive fundId to null instead of storing it", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: `Cypress FR bad-fund ${Date.now()}`, fundId: -1 },
                201,
            ).then((response) => {
                const fr = response.body.fundraiser;
                expect(fr.fundId).to.be.null;
                cy.makePrivateAdminAPICall("DELETE", `/api/fundraisers/${fr.id}`, null, 200);
            });
        });

        it("rejects a missing donation fund on create and update", () => {
            cy.makePrivateAdminAPICall("POST", "/api/fundraisers", { title: "Missing fund", fundId: 999999 }, 400);
            cy.makePrivateAdminAPICall("POST", "/api/fundraisers", { title: `Cypress fund reference ${Date.now()}`, fundId: 1 }, 201).then((response) => {
                const id = response.body.fundraiser.id;
                cy.makePrivateAdminAPICall("PUT", `/api/fundraisers/${id}`, { fundId: 999999 }, 400);
                cy.makePrivateAdminAPICall("GET", `/api/fundraisers/${id}`, null, 200)
                    .its("body.fundraiser.fundId").should("eq", 1);
                cy.makePrivateAdminAPICall("DELETE", `/api/fundraisers/${id}`, null, 200);
            });
        });

        it("Updates Tier-1 fields via PUT", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: `Cypress FR PUT-fields ${Date.now()}`, date: "2026-05-01" },
                201,
            ).then((createResp) => {
                const id = createResp.body.fundraiser.id;
                cy.makePrivateAdminAPICall(
                    "PUT",
                    `/api/fundraisers/${id}`,
                    { status: "Closed", type: "Raffle", goalAmount: 250, fundId: 3 },
                    200,
                ).then((updateResp) => {
                    const fr = updateResp.body.fundraiser;
                    expect(fr.status).to.equal("Closed");
                    expect(fr.type).to.equal("Raffle");
                    expect(fr.goalAmount).to.equal(250);
                    expect(fr.fundId).to.equal(3);
                });
                cy.makePrivateAdminAPICall("DELETE", `/api/fundraisers/${id}`, null, 200);
            });
        });
    });

    describe("Fundraisers system calendar", () => {
        it("Appears in the system calendar list", () => {
            cy.makePrivateAdminAPICall("GET", "/api/systemcalendars", null, 200).then((response) => {
                const calendar = response.body.Calendars.find((c) => c.Name === "Fundraisers");
                expect(calendar).to.exist;
                expect(calendar).to.have.property("Id");
            });
        });

        it("Is hidden from a user who may not manage fundraisers", () => {
            cy.makePrivateNoManageFundraisersAPICall("GET", "/api/systemcalendars", null, 200).then((response) => {
                expect(response.body.Calendars.map((c) => c.Name)).to.not.include("Fundraisers");
            });
            cy.makePrivateAdminAPICall("GET", "/api/systemcalendars", null, 200).then((response) => {
                const calendar = response.body.Calendars.find((c) => c.Name === "Fundraisers");
                ["events", "events/1", "fullcalendar"].forEach((path) => {
                    cy.makePrivateNoManageFundraisersAPICall("GET", `/api/systemcalendars/${calendar.Id}/${path}`, null, 404);
                });
            });
        });

        it("Returns a fundraiser as a calendar event within its date range", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: `Cypress FR Calendar ${Date.now()}`, date: "2026-09-15" },
                201,
            ).then((createResp) => {
                const fr = createResp.body.fundraiser;
                cy.makePrivateAdminAPICall("GET", "/api/systemcalendars", null, 200).then((listResp) => {
                    const calendar = listResp.body.Calendars.find((c) => c.Name === "Fundraisers");
                    cy.makePrivateAdminAPICall(
                        "GET",
                        `/api/systemcalendars/${calendar.Id}/fullcalendar?start=2026-09-01&end=2026-09-30`,
                        null,
                        200,
                    ).then((eventsResp) => {
                        const match = eventsResp.body.find((e) => e.id === String(fr.id));
                        expect(match).to.exist;
                        expect(match.title).to.include(fr.title);
                        expect(match.url).to.include(`/fundraiser/view/${fr.id}`);
                        expect(match.allDay).to.be.true;
                    });
                });
                cy.makePrivateAdminAPICall("DELETE", `/api/fundraisers/${fr.id}`, null, 200);
            });
        });

        it("Excludes a fundraiser outside the requested date range", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/fundraisers",
                { title: `Cypress FR OutOfRange ${Date.now()}`, date: "2026-01-05" },
                201,
            ).then((createResp) => {
                const fr = createResp.body.fundraiser;
                cy.makePrivateAdminAPICall("GET", "/api/systemcalendars", null, 200).then((listResp) => {
                    const calendar = listResp.body.Calendars.find((c) => c.Name === "Fundraisers");
                    cy.makePrivateAdminAPICall(
                        "GET",
                        `/api/systemcalendars/${calendar.Id}/fullcalendar?start=2026-09-01&end=2026-09-30`,
                        null,
                        200,
                    ).then((eventsResp) => {
                        const match = eventsResp.body.find((e) => e.id === String(fr.id));
                        expect(match).to.be.undefined;
                    });
                });
                cy.makePrivateAdminAPICall("DELETE", `/api/fundraisers/${fr.id}`, null, 200);
            });
        });
    });

    describe("Access control", () => {
        it("Returns 401 when no API key is provided", () => {
            // cy.clearCookies() removes the session cookie from Cypress's cookie jar
            // so the request is truly unauthenticated (no API key, no session cookie).
            // Note: withCredentials:false is NOT effective for cy.request() — it uses a
            // Node-side HTTP client that ignores that XHR option.
            cy.clearCookies();
            cy.request({
                method: "GET",
                url: "/api/fundraisers",
                failOnStatusCode: false,
                headers: { "content-type": "application/json" },
            }).then((response) => {
                expect(response.status).to.equal(401);
            });
        });
    });
});
