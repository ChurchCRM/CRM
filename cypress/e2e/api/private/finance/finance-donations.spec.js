/// <reference types="cypress" />

// finance-donation-funds.spec.js
{
/**
 * API tests for DonationFund READ-ONLY endpoints
 *
 * Write operations (POST / PUT / DELETE) have moved to the admin-only
 * /finance/api/funds endpoint (see finance-funds.spec.js).
 *
 * Covers:
 *   GET    /api/donation-funds
 *   GET    /api/donation-funds/{id}
 */
describe("API Private Donation Funds (read-only)", () => {
    beforeEach(() => {
        cy.setupAdminApiSession();
    });

    describe("GET /api/donation-funds - List funds", () => {
        it("Returns 200 with funds array", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/donation-funds",
                null,
                200,
            ).then((response) => {
                expect(response.body).to.have.property("funds");
                expect(response.body.funds).to.be.an("array");
            });
        });

        it("Respects activeOnly filter", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/donation-funds?activeOnly=true",
                null,
                200,
            ).then((response) => {
                expect(response.body.funds).to.be.an("array");
                response.body.funds.forEach((f) => {
                    expect(f.active).to.equal(true);
                });
            });
        });
    });

    describe("GET /api/donation-funds/{id}", () => {
        it("Returns 404 for non-existent fund", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/donation-funds/999999",
                null,
                404,
            );
        });

        it("Returns 200 with fund object for seeded fund", () => {
            // Use fund id=1 which always exists in the test seed data
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/donation-funds/1",
                null,
                200,
            ).then((response) => {
                expect(response.body).to.have.property("fund");
                expect(response.body.fund.id).to.equal(1);
                expect(response.body.fund).to.have.property("name");
                expect(response.body.fund).to.have.property("active");
            });
        });
    });

    describe("Access control", () => {
        it("Returns 401 when no API key is provided", () => {
            cy.clearCookies();
            cy.request({
                method: "GET",
                url: "/api/donation-funds",
                failOnStatusCode: false,
                headers: { "content-type": "application/json" },
            }).then((response) => {
                expect(response.status).to.equal(401);
            });
        });
    });
});
}

// finance-donation-hooks.spec.js
{
describe("Treasurer records and edits gifts: donation hooks run once, after the save commits", () => {
    const ID = "donation-hook-recorder";
    const PLUGIN_URL = `/plugins/api/plugins/${ID}`;
    const DATE = "2025-10-25";
    const createdKeys = [];
    let fyId;

    const split = (...funds) => JSON.stringify(funds.map((fund) => ({ NonDeductible: 0, Comment: "", ...fund })));
    const gift = (type, fundSplit) => ({ type, iMethod: "CASH", FamilyID: 1, Date: DATE, FYID: fyId, schedule: "Once", FundSplit: fundSplit });
    const record = (body) =>
        cy.request("POST", "/api/payments/pledges", body).then(({ body: created }) => {
            createdKeys.push(created.groupKey);
            return created;
        });
    const edit = (key, body, failOnStatusCode = true) =>
        cy.request({ method: "PUT", url: `/api/payments/${encodeURIComponent(key)}`, body, failOnStatusCode });
    const calls = () => cy.request(`/plugins/${ID}/calls`).its("body");
    const callsFor = (key) => calls().then((all) => all.filter((call) => call.groupKey === key));
    const savedFunds = (key) => cy.request(`/api/payments/pledges/${encodeURIComponent(key)}`).its("body.funds");

    before(() => {
        cy.setupAdminApiSession();
        cy.request({ method: "DELETE", url: PLUGIN_URL, failOnStatusCode: false });
        cy.task("pluginFixtures:write", { id: ID, version: "1.0.0", source: ID }).then(([entry]) => {
            cy.request("POST", "/plugins/api/registry/refresh");
            cy.request("POST", "/plugins/api/plugins/install", { downloadUrl: entry.downloadUrl });
        });
        cy.request("POST", `${PLUGIN_URL}/enable`);
        cy.request(`/api/fiscalyear?date=${DATE}`).then(({ body }) => {
            fyId = body.fyId;
        });
    });

    beforeEach(() => {
        cy.setupAdminApiSession();
    });

    after(() => {
        cy.setupAdminApiSession();
        createdKeys.forEach((key) => cy.request({ method: "DELETE", url: `/api/payments/${encodeURIComponent(key)}`, failOnStatusCode: false }));
        cy.request({ method: "DELETE", url: PLUGIN_URL, failOnStatusCode: false });
        cy.task("pluginFixtures:clear");
        cy.request("POST", "/plugins/api/registry/refresh");
    });

    it("a two-fund payment runs donation.received once per row and gift.recorded once, each after the commit", () => {
        record(gift("Payment", split({ FundID: 1, Amount: 40 }, { FundID: 2, Amount: 15 }))).then(({ groupKey, payment }) => {
            const rows = payment.funds.map((fund) => ({ id: fund.Id, groupKey, fundId: fund.FundID, amount: Number(fund.Amount) }));
            const committed = ({ groupKey: rowGroup, fundId, amount }) => ({ groupKey: rowGroup, fundId, amount });

            callsFor(groupKey).should("deep.equal", [
                ...rows.map((row) => ({ hook: "donation.received", groupKey, id: row.id, inTransaction: false, committed: committed(row) })),
                { hook: "gift.recorded", groupKey, ids: rows.map((row) => row.id), inTransaction: false, committed: rows.map(committed) },
            ]);
        });
    });

    it("a two-fund pledge runs donation.received once per row and no gift.recorded", () => {
        record(gift("Pledge", split({ FundID: 1, Amount: 120 }, { FundID: 2, Amount: 60 }))).then(({ groupKey, payment }) => {
            callsFor(groupKey).then((recorded) => {
                expect(recorded.map((call) => call.hook)).to.deep.equal(["donation.received", "donation.received"]);
                expect(recorded.map((call) => call.id)).to.deep.equal(payment.funds.map((fund) => fund.Id));
                recorded.forEach((call) => {
                    expect(call.inTransaction).to.equal(false);
                    expect(call.committed).to.not.equal(null);
                });
            });
        });
    });

    it("an edit that adds a fund runs donation.received once, for the new row, after the commit", () => {
        record(gift("Payment", split({ FundID: 1, Amount: 25 }))).then(({ groupKey, payment }) => {
            const kept = payment.funds[0].Id;
            callsFor(groupKey).should("have.length", 2);

            edit(groupKey, gift("Payment", split({ Id: kept, FundID: 1, Amount: 30 }, { Id: 0, FundID: 2, Amount: 12 }))).then(({ body }) => {
                const added = body.payment.funds.find((fund) => fund.Id !== kept);
                callsFor(groupKey).then((recorded) => {
                    expect(recorded.slice(2)).to.deep.equal([
                        { hook: "donation.received", groupKey, id: added.Id, inTransaction: false, committed: { groupKey, fundId: 2, amount: 12 } },
                    ]);
                });
            });
        });
    });

    it("an edit that fails after adding a row saves nothing and runs no hook", () => {
        record(gift("Payment", split({ FundID: 1, Amount: 50 }))).then(({ groupKey, payment }) => {
            const kept = payment.funds[0].Id;
            callsFor(groupKey).should("have.length", 2);

            // The second allocation names a row of a different fund, so the edit fails after inserting the first.
            edit(groupKey, gift("Payment", split({ Id: 0, FundID: 2, Amount: 20 }, { Id: kept, FundID: 3, Amount: 50 })), false)
                .its("status")
                .should("eq", 400);

            savedFunds(groupKey).then((funds) => {
                expect(funds.map((fund) => [fund.id, fund.fundId, fund.amount])).to.deep.equal([[kept, 1, 50]]);
            });
            callsFor(groupKey).should("have.length", 2);
        });
    });

    it("a payment whose second row fails to save runs no hook", () => {
        calls().then((before) => {
            cy.request({
                method: "POST",
                url: "/api/payments/pledges",
                // Longer than the plg_comment TEXT column, so only the second row's insert fails.
                body: gift("Payment", split({ FundID: 1, Amount: 25 }, { FundID: 2, Amount: 10, Comment: "x".repeat(70000) })),
                failOnStatusCode: false,
            })
                .its("status")
                .should("eq", 500);

            calls().should("have.length", before.length);
        });
    });
});
}

// finance-committed-save-response.spec.js
{
describe("Treasurer saves a gift and the database drops after the commit: the save still reports success", () => {
    const ID = "saved-gift-read-failure";
    const PLUGIN_URL = `/plugins/api/plugins/${ID}`;
    const DATE = "2025-10-25";
    const createdKeys = [];
    let fyId;

    const split = (...funds) => JSON.stringify(funds.map((fund) => ({ NonDeductible: 0, Comment: "", ...fund })));
    const gift = (fundSplit) => ({ type: "Payment", iMethod: "CASH", FamilyID: 1, Date: DATE, FYID: fyId, FundSplit: fundSplit });
    const armReadFailure = (logFails = false) => cy.request("POST", `/plugins/${ID}/arm`, { logFails });
    const savedFunds = (key) =>
        cy.request(`/api/payments/pledges/${encodeURIComponent(key)}`).its("body.funds").then((funds) => funds.map((fund) => [fund.fundId, fund.amount]));

    before(() => {
        cy.setupAdminApiSession();
        cy.request({ method: "DELETE", url: PLUGIN_URL, failOnStatusCode: false });
        cy.task("pluginFixtures:write", { id: ID, version: "1.0.0", source: ID }).then(([entry]) => {
            cy.request("POST", "/plugins/api/registry/refresh");
            cy.request("POST", "/plugins/api/plugins/install", { downloadUrl: entry.downloadUrl });
        });
        cy.request("POST", `${PLUGIN_URL}/enable`);
        cy.request(`/api/fiscalyear?date=${DATE}`).then(({ body }) => {
            fyId = body.fyId;
        });
    });

    beforeEach(() => {
        cy.setupAdminApiSession();
    });

    after(() => {
        cy.setupAdminApiSession();
        createdKeys.forEach((key) => cy.request({ method: "DELETE", url: `/api/payments/${encodeURIComponent(key)}`, failOnStatusCode: false }));
        cy.request({ method: "DELETE", url: PLUGIN_URL, failOnStatusCode: false });
        cy.task("pluginFixtures:clear");
        cy.request("POST", "/plugins/api/registry/refresh");
    });

    it("a new payment answers 200 with its group key, and the payment is recorded once", () => {
        armReadFailure();
        cy.request("POST", "/api/payments/pledges", gift(split({ FundID: 1, Amount: 40 }, { FundID: 2, Amount: 15 }))).then(({ status, body }) => {
            expect(status).to.equal(200);
            expect(body.groupKey).to.be.a("string").and.not.equal("");
            expect(body.payment).to.deep.equal({ GroupKey: body.groupKey });
            createdKeys.push(body.groupKey);

            savedFunds(body.groupKey).should("deep.equal", [
                [1, 40],
                [2, 15],
            ]);
        });
    });

    it("a new payment still answers 200 with its group key when the error log cannot be written either", () => {
        armReadFailure(true);
        cy.request("POST", "/api/payments/pledges", gift(split({ FundID: 1, Amount: 33 }))).then(({ status, body }) => {
            expect(status).to.equal(200);
            expect(body.payment).to.deep.equal({ GroupKey: body.groupKey });
            createdKeys.push(body.groupKey);

            savedFunds(body.groupKey).should("deep.equal", [[1, 33]]);
        });
    });

    it("the legacy create endpoint answers 200 with the group key", () => {
        armReadFailure();
        cy.request("POST", "/api/payments/", gift(split({ FundID: 1, Amount: 22 }))).then(({ status, body }) => {
            expect(status).to.equal(200);
            const payment = JSON.parse(body.payment);
            expect(Object.keys(payment)).to.deep.equal(["GroupKey"]);
            createdKeys.push(payment.GroupKey);

            savedFunds(payment.GroupKey).should("deep.equal", [[1, 22]]);
        });
    });

    it("an edit that adds a fund answers 200 with its group key, and the edit is saved", () => {
        cy.request("POST", "/api/payments/pledges", gift(split({ FundID: 1, Amount: 25 }))).then(({ body: created }) => {
            createdKeys.push(created.groupKey);
            expect(created.payment.funds).to.have.length(1);
            const kept = created.payment.funds[0].Id;

            armReadFailure();
            cy.request("PUT", `/api/payments/${encodeURIComponent(created.groupKey)}`, gift(split({ Id: kept, FundID: 1, Amount: 30 }, { Id: 0, FundID: 2, Amount: 12 }))).then(
                ({ status, body }) => {
                    expect(status).to.equal(200);
                    expect(body).to.deep.equal({ groupKey: created.groupKey, payment: { GroupKey: created.groupKey } });
                },
            );

            savedFunds(created.groupKey).should("deep.equal", [
                [1, 30],
                [2, 12],
            ]);
        });
    });
});
}
