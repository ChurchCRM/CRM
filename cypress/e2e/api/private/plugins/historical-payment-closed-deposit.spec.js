/// <reference types="cypress" />

describe("An imported payment can be recorded in a closed deposit; an office payment cannot", () => {
    const ID = "historical-payment-writer";
    const PLUGIN_URL = `/plugins/api/plugins/${ID}`;
    const DATE = "2024-05-05";
    const familyId = 9;
    let depositId;
    const groupKeys = [];

    const setClosed = (depositClosed) =>
        cy.request("POST", `/api/deposits/${depositId}`, {
            depositType: "Bank",
            depositComment: "Historical import deposit",
            depositDate: DATE,
            depositClosed,
        });

    const depositPayments = () =>
        cy.request(`/api/deposits/${depositId}/payments`).its("body");

    before(() => {
        cy.setupAdminApiSession();
        cy.request({ method: "DELETE", url: PLUGIN_URL, failOnStatusCode: false });
        cy.task("pluginFixtures:write", { id: ID, version: "1.0.0", source: ID }).then(([entry]) => {
            cy.request("POST", "/plugins/api/registry/refresh");
            cy.request("POST", "/plugins/api/plugins/install", { downloadUrl: entry.downloadUrl });
        });
        cy.request("POST", `${PLUGIN_URL}/enable`);
        cy.request("POST", "/api/deposits", { depositType: "Bank", depositComment: "Historical import deposit", depositDate: DATE })
            .its("body.Id")
            .then((id) => {
                depositId = id;
                setClosed(true);
            });
    });

    beforeEach(() => cy.setupAdminApiSession());

    after(() => {
        const pluginStatus = {};
        cy.setupAdminApiSession();
        cy.request({ method: "DELETE", url: PLUGIN_URL, failOnStatusCode: false }).then(({ status }) => {
            pluginStatus.uninstall = status;
        });
        cy.request({ url: PLUGIN_URL, failOnStatusCode: false }).then(({ status }) => {
            pluginStatus.lookup = status;
        });
        cy.task("pluginFixtures:clear");
        cy.request("POST", "/plugins/api/registry/refresh");
        cy.reopenDeposit(depositId, [200, 404, 409]);
        for (const key of groupKeys) {
            cy.request("DELETE", `/api/payments/${encodeURIComponent(key)}`);
        }
        cy.request("DELETE", `/api/deposits/${depositId}`);
        cy.wrap(pluginStatus).should("deep.equal", { uninstall: 200, lookup: 404 });
    });

    it("refuses the office payment and records the historical one", () => {
        cy.request({
            method: "POST",
            url: "/api/payments/pledges",
            body: {
                type: "Payment",
                iMethod: "CASH",
                FamilyID: familyId,
                Date: DATE,
                DepositID: depositId,
                FundSplit: JSON.stringify([{ FundID: "1", Amount: 25, NonDeductible: 0, Comment: "Office gift" }]),
            },
            failOnStatusCode: false,
        }).then(({ status, body }) => {
            expect(status).to.be.within(400, 499);
            expect(JSON.stringify(body)).to.contain("Cannot add a payment to a closed deposit");
        });
        depositPayments().should("be.empty");

        cy.request({
            method: "POST",
            url: `/plugins/${ID}/payments`,
            body: { familyId, date: DATE, amount: 25, comment: "Imported gift", depositId },
            failOnStatusCode: false,
        }).then(({ status, body }) => {
            expect(status, JSON.stringify(body)).to.eq(200);
            groupKeys.push(body.groupKey);
        });
        depositPayments().should("have.length", 1).its("0.sumAmount").then(Number).should("eq", 25);
    });
});
