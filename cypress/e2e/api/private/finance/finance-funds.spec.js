/// <reference types="cypress" />

/**
 * API tests for the Finance-role Donation Funds CRUD + reorder endpoints.
 *
 * All write operations require Finance role (or Admin):
 *   POST   /finance/api/funds          → Create fund
 *   PUT    /finance/api/funds/{id}     → Update fund
 *   DELETE /finance/api/funds/{id}     → Delete fund (409 if pledges exist)
 *   PATCH  /finance/api/funds/{id}/order → Reorder up/down
 *
 * Read operations remain on /api/donation-funds (FinanceRole).
 */

const BASE = "/finance/api/funds";

describe("API Finance Funds - POST (create)", () => {
    beforeEach(() => {
        cy.setupAdminApiSession();
    });

    it("Creates a fund and returns 201", () => {
        const name = `Cypress Fund ${Date.now()}`;
        cy.makePrivateAdminAPICall("POST", BASE, { name, description: "Test desc", active: true }, 201).then(
            (response) => {
                const fund = response.body.fund;
                expect(fund.id).to.be.a("number");
                expect(fund.name).to.equal(name);
                expect(fund.description).to.equal("Test desc");
                expect(fund.active).to.equal(true);
                expect(fund.order).to.be.a("number");

                // Cleanup
                cy.makePrivateAdminAPICall("DELETE", `${BASE}/${fund.id}`, null, 200);
            },
        );
    });

    it("Returns 400 when name is empty", () => {
        cy.makePrivateAdminAPICall("POST", BASE, { name: "", description: "x" }, 400);
    });

    it("Returns 400 when name is a duplicate", () => {
        const name = `Cypress Dup ${Date.now()}`;
        cy.makePrivateAdminAPICall("POST", BASE, { name }, 201).then((resp) => {
            const id = resp.body.fund.id;
            cy.makePrivateAdminAPICall("POST", BASE, { name }, 400);
            cy.makePrivateAdminAPICall("DELETE", `${BASE}/${id}`, null, 200);
        });
    });
});

describe("API Finance Funds - PUT (update)", () => {
    beforeEach(() => {
        cy.setupAdminApiSession();
    });

    it("Returns 404 for non-existent fund", () => {
        cy.makePrivateAdminAPICall("PUT", `${BASE}/999999`, { name: "nope" }, 404);
    });

    it("Updates name, description, and active", () => {
        const orig = `Cypress Orig ${Date.now()}`;
        const updated = `Cypress Upd ${Date.now()}`;
        cy.makePrivateAdminAPICall("POST", BASE, { name: orig, active: true }, 201).then((createResp) => {
            const id = createResp.body.fund.id;
            cy.makePrivateAdminAPICall(
                "PUT",
                `${BASE}/${id}`,
                { name: updated, description: "desc2", active: false },
                200,
            ).then((updateResp) => {
                expect(updateResp.body.fund.name).to.equal(updated);
                expect(updateResp.body.fund.description).to.equal("desc2");
                expect(updateResp.body.fund.active).to.equal(false);
            });
            cy.makePrivateAdminAPICall("DELETE", `${BASE}/${id}`, null, 200);
        });
    });

    it("Returns 400 when renaming to a name used by another fund", () => {
        const nameA = `CyRenameA ${Date.now()}`;
        const nameB = `CyRenameB ${Date.now()}`;
        cy.makePrivateAdminAPICall("POST", BASE, { name: nameA }, 201).then((rA) => {
            const idA = rA.body.fund.id;
            cy.makePrivateAdminAPICall("POST", BASE, { name: nameB }, 201).then((rB) => {
                const idB = rB.body.fund.id;
                // Attempt to rename B to A's name — should fail with 400
                cy.makePrivateAdminAPICall("PUT", `${BASE}/${idB}`, { name: nameA }, 400);
                // Cleanup
                cy.makePrivateAdminAPICall("DELETE", `${BASE}/${idA}`, null, 200);
                cy.makePrivateAdminAPICall("DELETE", `${BASE}/${idB}`, null, 200);
            });
        });
    });

    it("Allows keeping the same name without triggering duplicate check", () => {
        const name = `Cypress SameName ${Date.now()}`;
        cy.makePrivateAdminAPICall("POST", BASE, { name }, 201).then((createResp) => {
            const id = createResp.body.fund.id;
            cy.makePrivateAdminAPICall("PUT", `${BASE}/${id}`, { name, description: "updated" }, 200);
            cy.makePrivateAdminAPICall("DELETE", `${BASE}/${id}`, null, 200);
        });
    });

    it("Returns 400 when name is blank", () => {
        cy.makePrivateAdminAPICall("POST", BASE, { name: `Cypress PutEmpty ${Date.now()}` }, 201).then(
            (createResp) => {
                const id = createResp.body.fund.id;
                cy.makePrivateAdminAPICall("PUT", `${BASE}/${id}`, { name: "" }, 400);
                cy.makePrivateAdminAPICall("DELETE", `${BASE}/${id}`, null, 200);
            },
        );
    });
});

describe("API Finance Funds - DELETE", () => {
    beforeEach(() => {
        cy.setupAdminApiSession();
    });

    it("Returns 404 for non-existent fund", () => {
        cy.makePrivateAdminAPICall("DELETE", `${BASE}/999999`, null, 404);
    });

    it("Returns 409 when deleting a fund referenced by pledges", () => {
        // Fund id=1 ("General Fund") is referenced by rows in pledge_plg in seed data
        cy.makePrivateAdminAPICall("DELETE", `${BASE}/1`, null, 409).then((resp) => {
            expect(resp.body).to.have.property("success", false);
            expect(resp.body).to.have.property("message");
            expect(resp.body.message).to.match(/pledge/i);
        });
    });

    it("protects a fund linked to a fundraiser until the fundraiser is removed", () => {
        cy.makePrivateAdminAPICall("POST", BASE, { name: `Fundraiser fund ${Date.now()}` }, 201).then((created) => {
            const fundId = created.body.fund.id;
            cy.makePrivateAdminAPICall("POST", "/api/fundraisers", { title: "Linked fundraiser", fundId }, 201).then((response) => {
                const id = response.body.fundraiser.id;
                cy.makePrivateAdminAPICall("DELETE", `${BASE}/${fundId}`, null, 409)
                    .its("body.message").should("include", "Fundraisers");
                cy.makePrivateAdminAPICall("GET", `/api/fundraisers/${id}`, null, 200)
                    .its("body.fundraiser.fundId").should("eq", fundId);
                cy.makePrivateAdminAPICall("DELETE", `/api/fundraisers/${id}`, null, 200);
                cy.makePrivateAdminAPICall("DELETE", `${BASE}/${fundId}`, null, 200);
            });
        });
    });

    it("Deletes an existing fund and confirms 404 on re-fetch", () => {
        cy.makePrivateAdminAPICall("POST", BASE, { name: `Cypress Del ${Date.now()}` }, 201).then((createResp) => {
            const id = createResp.body.fund.id;
            cy.makePrivateAdminAPICall("DELETE", `${BASE}/${id}`, null, 200).then((delResp) => {
                expect(delResp.body).to.have.property("success", true);
            });
            cy.makePrivateAdminAPICall("GET", `/api/donation-funds/${id}`, null, 404);
        });
    });
});

describe("API Finance Funds - PATCH order (reorder)", () => {
    beforeEach(() => {
        cy.setupAdminApiSession();
    });

    it("Returns 400 for invalid direction", () => {
        cy.makePrivateAdminAPICall("POST", BASE, { name: `Cypress Reorder ${Date.now()}` }, 201).then((resp) => {
            const id = resp.body.fund.id;
            cy.makePrivateAdminAPICall("PATCH", `${BASE}/${id}/order`, { direction: "sideways" }, 400);
            cy.makePrivateAdminAPICall("DELETE", `${BASE}/${id}`, null, 200);
        });
    });

    it("Returns 404 for non-existent fund", () => {
        cy.makePrivateAdminAPICall("PATCH", `${BASE}/999999/order`, { direction: "up" }, 404);
    });

    it("Moves a fund down successfully", () => {
        // Create two funds so the first can move down
        const nameA = `Cypress OrderA ${Date.now()}`;
        const nameB = `Cypress OrderB ${Date.now()}`;
        cy.makePrivateAdminAPICall("POST", BASE, { name: nameA }, 201).then((rA) => {
            const idA = rA.body.fund.id;
            cy.makePrivateAdminAPICall("POST", BASE, { name: nameB }, 201).then((rB) => {
                const idB = rB.body.fund.id;
                // Move first fund down
                cy.makePrivateAdminAPICall("PATCH", `${BASE}/${idA}/order`, { direction: "down" }, 200).then(
                    (moveResp) => {
                        expect(moveResp.body).to.have.property("success", true);
                    },
                );
                // Cleanup
                cy.makePrivateAdminAPICall("DELETE", `${BASE}/${idA}`, null, 200);
                cy.makePrivateAdminAPICall("DELETE", `${BASE}/${idB}`, null, 200);
            });
        });
    });
});

describe("API Finance Funds - Access control", () => {
    it("Returns 401 when unauthenticated", () => {
        cy.clearCookies();
        cy.request({
            method: "GET",
            url: BASE,
            failOnStatusCode: false,
            headers: { "Content-Type": "application/json" },
        }).then((response) => {
            expect(response.status).to.equal(401);
        });
    });

    it("Finance-only user (non-admin) can create, update, reorder, and delete a fund", () => {
        // Verifies that Finance role alone is sufficient - Admin is not required.
        const name = `CyFinanceOnly ${Date.now()}`;
        cy.makePrivateFinanceOnlyAPICall("POST", BASE, { name, description: "Finance role test", active: true }, 201).then(
            (createResp) => {
                const id = createResp.body.fund.id;
                expect(id).to.be.a("number");

                cy.makePrivateFinanceOnlyAPICall("PUT", `${BASE}/${id}`, { name, description: "updated" }, 200).then(
                    (updateResp) => {
                        expect(updateResp.body.fund.description).to.equal("updated");
                    },
                );

                cy.makePrivateFinanceOnlyAPICall("PATCH", `${BASE}/${id}/order`, { direction: "down" }, 200);

                cy.makePrivateFinanceOnlyAPICall("DELETE", `${BASE}/${id}`, null, 200);
            },
        );
    });
});

describe("API Finance Funds - categories", () => {
    const stamp = Date.now();
    const created = [];

    beforeEach(() => {
        cy.setupAdminApiSession();
    });

    after(() => {
        cy.setupAdminApiSession();
        created.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `${BASE}/${id}`, null, [200, 404]));
    });

    function createFund(name, category) {
        return cy.makePrivateAdminAPICall("POST", BASE, { name, category }, 201).then((resp) => {
            created.push(resp.body.fund.id);
            return resp.body.fund;
        });
    }

    it("Creates a fund without a category (backward compatible) with category null", () => {
        createFund(`CyNoCat ${stamp}`).then((fund) => {
            expect(fund.category).to.equal(null);
        });
    });

    it("Creates a fund with a category and lists it", () => {
        const category = `CyCat ${stamp}`;
        createFund(`CyCatFund ${stamp}`, category).then((fund) => {
            expect(fund.category).to.equal(category);
            cy.makePrivateAdminAPICall("GET", `${BASE}/categories`, null, 200).then((resp) => {
                expect(resp.body.categories).to.include(category);
            });
        });
    });

    it("PUT sets, leaves unchanged when omitted, and clears with empty string", () => {
        const category = `CyPut ${stamp}`;
        createFund(`CyPutFund ${stamp}`).then((fund) => {
            cy.makePrivateAdminAPICall("PUT", `${BASE}/${fund.id}`, { category }, 200).then((resp) => {
                expect(resp.body.fund.category).to.equal(category);
            });
            cy.makePrivateAdminAPICall("PUT", `${BASE}/${fund.id}`, { description: "x" }, 200).then((resp) => {
                expect(resp.body.fund.category).to.equal(category);
            });
            cy.makePrivateAdminAPICall("PUT", `${BASE}/${fund.id}`, { category: "" }, 200).then((resp) => {
                expect(resp.body.fund.category).to.equal(null);
            });
        });
    });

    it("Rejects a category longer than 50 characters", () => {
        cy.makePrivateAdminAPICall("POST", BASE, { name: `CyLong ${stamp}`, category: "x".repeat(51) }, 400);
    });

    it("Renames a category across funds and deletes it", () => {
        const oldName = `CyOld ${stamp}`;
        const newName = `CyNew ${stamp}`;
        createFund(`CyRenA ${stamp}`, oldName).then((a) => {
            createFund(`CyRenB ${stamp}`, oldName).then((b) => {
                cy.makePrivateAdminAPICall("PUT", `${BASE}/categories`, { name: oldName, newName }, 200).then((resp) => {
                    expect(resp.body.updated).to.equal(2);
                });
                cy.makePrivateAdminAPICall("GET", `${BASE}/categories`, null, 200).then((resp) => {
                    expect(resp.body.categories).to.include(newName);
                    expect(resp.body.categories).to.not.include(oldName);
                });
                cy.makePrivateAdminAPICall("DELETE", `${BASE}/categories?name=${encodeURIComponent(newName)}`, null, 200).then(
                    (resp) => {
                        expect(resp.body.updated).to.equal(2);
                    },
                );
                cy.makePrivateAdminAPICall("PUT", `${BASE}/${a.id}`, { description: "still exists" }, 200).then((resp) => {
                    expect(resp.body.fund.category).to.equal(null);
                });
                cy.makePrivateAdminAPICall("PUT", `${BASE}/${b.id}`, { description: "still exists" }, 200);
            });
        });
    });

    it("Rejects empty rename and delete names", () => {
        cy.makePrivateAdminAPICall("PUT", `${BASE}/categories`, { name: "", newName: "x" }, 400);
        cy.makePrivateAdminAPICall("DELETE", `${BASE}/categories?name=`, null, 400);
    });
});
