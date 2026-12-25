/// <reference types="cypress" />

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
