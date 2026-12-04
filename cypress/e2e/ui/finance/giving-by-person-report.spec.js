/// <reference types="cypress" />

// Seed: Natalie (43) and Rhonda (44) Diaz are in family 9. Nothing else is recorded in 2016.
describe("Treasurer reviews giving by person for a fund", () => {
    const createdKeys = [];
    const date = "2016-06-05";
    let fyId;

    const record = (body) =>
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", body, 200).then(({ body: created }) => createdKeys.push(created.groupKey));
    const entry = (type, amount, credit, fund = "2") => ({
        type,
        iMethod: "CASH",
        Date: date,
        FYID: fyId,
        schedule: "Once",
        FundSplit: JSON.stringify([{ FundID: fund, Amount: amount, NonDeductible: 0, Comment: "" }]),
        ...credit,
    });
    const shown = () =>
        cy.get("#givingByPerson tbody tr").then((rows) =>
            [...rows].map((row) => ({
                person: Number(row.dataset.personId),
                fund: Number(row.dataset.fundId),
                given: Number(row.querySelector('[data-field="given"]').innerText.replace(/[^0-9.]/g, "")),
                remaining: row.querySelector('[data-field="remaining"]').innerText.replace(/\s+/g, " ").trim(),
            })),
        );

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then(({ body }) => {
            fyId = body.fyId;
            record(entry("Pledge", 120, { PersonID: 44 }));
            record(entry("Payment", 40, { PersonID: 44 }));
            record(entry("Payment", 75, { PersonID: 43 }));
            record(entry("Payment", 10, { PersonID: 43 }, "3"));
            record(entry("Payment", 500, { FamilyID: 9 }));
        });
    });

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
    });

    it("lists each person's pledged and given for a fund, top givers first, and leaves out gifts to the family", () => {
        cy.visit("/finance/reports");
        cy.get("#financeReports").contains("a", "Giving by Person").click();
        cy.location("pathname").should("eq", "/finance/reports/giving-by-person");

        cy.get("#fyid").select(String(fyId));
        cy.get("#fund").select("New Building Fund");
        cy.get("#showGivingByPerson").click();
        shown().then((rows) => {
            expect(rows.map(({ person, fund, given }) => ({ person, fund, given }))).to.deep.equal([
                { person: 43, fund: 2, given: 75 },
                { person: 44, fund: 2, given: 40 },
            ]);
            expect(rows[0].remaining).to.equal("No pledge");
            expect(rows[1].remaining).to.match(/80\.00 33%$/);
        });

        cy.get("#fund").select("All Funds");
        cy.get("#showGivingByPerson").click();
        shown().its("length").should("eq", 3);

        cy.request(`/finance/reports/giving-by-person/download?fyid=${fyId}`).then((response) => {
            expect(response.headers["content-type"]).to.include("text/csv");
            expect(response.body).to.contain("Rhonda Diaz").and.contain("Natalie Diaz").and.contain("120.00").and.not.contain("500");
        });
    });
});
