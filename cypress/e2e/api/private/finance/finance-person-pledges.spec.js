/// <reference types="cypress" />

// Seed: Natalie (43) and Rhonda (44) Diaz are in family 9.
describe("GET /api/payments/person/{personId}/pledges", () => {
    const date = "2016-06-05";
    const createdKeys = [];
    let fyId;

    const record = (body) =>
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", body, 200).then(({ body: created }) => createdKeys.push(created.groupKey));
    const entry = (type, amount, credit) => ({
        type,
        iMethod: "CASH",
        Date: date,
        FYID: fyId,
        schedule: "Once",
        FundSplit: JSON.stringify([{ FundID: "2", Amount: amount, NonDeductible: 0, Comment: "" }]),
        ...credit,
    });

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then(({ body }) => {
            fyId = body.fyId;
            record(entry("Pledge", 120, { PersonID: 44 }));
            record(entry("Payment", 40, { PersonID: 44 }));
            record(entry("Payment", 25, { PersonID: 43 }));
            record(entry("Payment", 500, { FamilyID: 9 }));
        });
    });

    after(() => {
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
    });

    it("counts only the person's own gifts toward their pledge", () => {
        cy.makePrivateAdminAPICall("GET", `/api/payments/person/44/pledges?fyid=${fyId}`, null, 200).then(({ body }) => {
            expect(body.pledges).to.have.length(1);
            expect(body.pledges[0]).to.include({ fundId: 2, fund: "New Building Fund", pledged: 120, given: 40, remaining: 80 });
            expect(body.pledges[0].groupKey).to.be.oneOf(createdKeys);
        });
    });

    it("lists no pledge for a person who only gave", () => {
        cy.makePrivateAdminAPICall("GET", `/api/payments/person/43/pledges?fyid=${fyId}`, null, 200).its("body.pledges").should("deep.equal", []);
    });
});
