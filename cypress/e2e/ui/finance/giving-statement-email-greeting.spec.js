/// <reference types="cypress" />

// Seed family 7 (Stewart) has one member, Alvin Stewart; family 20 (Black) has four.
describe("Giving statement email greeting", () => {
    const year = 1993;
    const groupKeys = [];
    const mailpit = (path) => cy.request(`${Cypress.mailpitUrl()}/api/v1/${path}`);

    const newStatementText = (knownIds, attemptsLeft = 20) =>
        mailpit("messages?limit=200").then(({ body }) => {
            const message = body.messages.find((entry) => !knownIds.includes(entry.ID) && entry.Subject.includes("Giving Statement"));
            if (!message) {
                expect(attemptsLeft, "new giving statement email").to.be.greaterThan(0);
                cy.wait(500);
                return newStatementText(knownIds, attemptsLeft - 1);
            }
            return mailpit(`message/${message.ID}`).its("body.Text");
        });

    const emailStatement = (familyId) =>
        mailpit("messages?limit=200").then(({ body }) => {
            const knownIds = body.messages.map((message) => message.ID);
            cy.visit(`/people/family/${familyId}`);
            cy.get('form[action$="/giving-statements/email"]')
                .filter(`:has(input[name="year"][value="${year}"])`)
                .find('input[name="csrf_token"]')
                .invoke("val")
                .then((token) => {
                    cy.request({
                        method: "POST",
                        url: "/finance/reports/giving-statements/email",
                        form: true,
                        body: { familyId, year, csrf_token: token },
                        followRedirect: false,
                    }).its("headers.location").should("include", `TaxEmailSent=${year}`);
                });
            return newStatementText(knownIds);
        });

    before(() => {
        [7, 20].forEach((familyId) => {
            cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                type: "Payment", iMethod: "CASH", Date: `${year}-03-01`, FamilyID: String(familyId), FYID: 28,
                FundSplit: JSON.stringify([{ FundID: "1", Amount: 20, NonDeductible: 0, Comment: "" }]),
            }, 200).then(({ body }) => groupKeys.push(body.groupKey));
        });
    });

    after(() => {
        cy.then(() => groupKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404])));
    });

    beforeEach(() => cy.setupAdminSession());

    it("greets a one-person household by name and a larger household as a family", () => {
        emailStatement(7).should("match", /^Dear Alvin Stewart,\r?\n/).and("not.include", "Family,");
        emailStatement(20).should("match", /^Dear Black Family,\r?\n/);
    });
});
