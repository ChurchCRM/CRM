/// <reference types="cypress" />

describe("Treasurer closes a deposit: a plugin's deposit.closed action runs once", () => {
    const ID = "deposit-hook-recorder";
    const PLUGIN_URL = `/plugins/api/plugins/${ID}`;
    const DATE = "2025-10-26";
    const createdDeposits = [];

    const createDeposit = (comment) =>
        cy
            .request("POST", "/api/deposits", { depositType: "Bank", depositComment: comment, depositDate: DATE })
            .its("body.Id")
            .then((id) => {
                createdDeposits.push(id);
                return id;
            });

    const save = (id, depositClosed, overrides = {}) =>
        cy.request("POST", `/api/deposits/${id}`, {
            depositType: "Bank",
            depositComment: "Sunday offering",
            depositDate: DATE,
            depositClosed,
            ...overrides,
        });

    const callsFor = (id) =>
        cy.request(`/plugins/${ID}/calls`).then((response) => response.body.filter((call) => call.id === id));

    before(() => {
        cy.setupAdminApiSession();
        cy.request({ method: "DELETE", url: PLUGIN_URL, failOnStatusCode: false });
        cy.task("pluginFixtures:write", { id: ID, version: "1.0.0", source: ID }).then(([entry]) => {
            cy.request("POST", "/plugins/api/registry/refresh");
            cy.request("POST", "/plugins/api/plugins/install", { downloadUrl: entry.downloadUrl });
        });
        cy.request("POST", `${PLUGIN_URL}/enable`);
    });

    beforeEach(() => {
        cy.setupAdminApiSession();
    });

    after(() => {
        cy.setupAdminApiSession();
        createdDeposits.forEach((id) => {
            cy.reopenDeposit(id, [200, 409]);
            cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, 200);
        });
        cy.request({ method: "DELETE", url: PLUGIN_URL, failOnStatusCode: false });
        cy.task("pluginFixtures:clear");
        cy.request("POST", "/plugins/api/registry/refresh");
    });

    it("closing a deposit in the editor runs the action once with the saved deposit", () => {
        createDeposit("Editor close").then((id) => {
            callsFor(id).should("have.length", 0);

            cy.intercept("POST", `**/api/deposits/${id}`).as("saveDeposit");
            cy.visit(`/finance/deposit/${id}`);
            cy.get("#Closed").check();
            cy.get("#saveDeposit").click();
            cy.wait("@saveDeposit").its("response.statusCode").should("eq", 200);

            callsFor(id).should("deep.equal", [{ id, closed: true, saved: true }]);
        });
    });

    it("saving a closed deposit again or reopening it does not run the action; closing it again does", () => {
        createDeposit("API close").then((id) => {
            save(id, false);
            callsFor(id).should("have.length", 0);

            save(id, true);
            callsFor(id).should("have.length", 1);

            save(id, true, { depositComment: "Counted twice" });
            cy.reopenDeposit(id);
            callsFor(id).should("have.length", 1);

            save(id, true);
            callsFor(id).should("have.length", 2);
        });
    });

    it("a close that fails to save does not run the action", () => {
        createDeposit("Failed close").then((id) => {
            cy.request({
                method: "POST",
                url: `/api/deposits/${id}`,
                body: { depositType: "Bank", depositComment: "Bad date", depositDate: "not-a-date", depositClosed: true },
                failOnStatusCode: false,
            })
                .its("status")
                .should("be.gte", 400);

            cy.request(`/api/deposits/${id}`).its("body.Closed").should("be.oneOf", [false, 0, "0"]);
            callsFor(id).should("have.length", 0);
        });
    });
});
