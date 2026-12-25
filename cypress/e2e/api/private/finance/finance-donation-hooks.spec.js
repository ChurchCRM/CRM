/// <reference types="cypress" />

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
