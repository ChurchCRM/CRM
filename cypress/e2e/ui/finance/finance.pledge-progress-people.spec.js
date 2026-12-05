/// <reference types="cypress" />

// Seed: Rhonda Diaz (44) is in the Diaz family (9).
describe("Treasurer follows who in a household pledged and gave", () => {
    const createdKeys = [];
    const memberLine = "Rhonda Diaz: $ 120.00 pledged, $ 40.00 given";
    let today;
    let fyId;
    let pledgeKey;

    const record = (body) =>
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", body, 200).then(({ body: created }) => {
            createdKeys.push(created.groupKey);
            return created.groupKey;
        });
    const split = (amount) => JSON.stringify([{ FundID: "2", Amount: amount, NonDeductible: 0, Comment: "" }]);
    const personLines = (row) =>
        cy
            .wrap(row)
            .find('[data-cy="person-lines"]')
            .invoke("text")
            .then((text) => text.replace(/\s+/g, " "));

    before(() => {
        cy.getSystemConfig("sTimeZone").then((timeZone) => {
            today = new Intl.DateTimeFormat("en-CA", { timeZone: timeZone || "America/Detroit" }).format(new Date());
            cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${today}`, null, 200).then(({ body }) => {
                fyId = body.fyId;
                record({ type: "Pledge", iMethod: "CASH", PersonID: 44, Date: today, FYID: fyId, schedule: "Once", FundSplit: split(120) }).then(
                    (key) => {
                        pledgeKey = key;
                    },
                );
                record({ type: "Payment", iMethod: "CASH", PersonID: 44, Date: today, FYID: fyId, FundSplit: split(40) });
                record({ type: "Payment", iMethod: "CASH", FamilyID: 9, Date: today, FYID: fyId, FundSplit: split(15) });
            });
        });
    });

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
    });

    it("shows the member's line under the family on the Pledge Dashboard, the family summary and the fund's contributors", () => {
        cy.visit(`/finance/pledge/dashboard?fyid=${fyId}`);
        cy.get("#familyPledges tbody tr")
            .filter(':contains("New Building Fund")')
            .filter(':contains("Diaz")')
            .then((row) => personLines(row).should("contain", memberLine));

        cy.visit(`/finance/pledge/family-summary?fyid=${fyId}`);
        cy.contains('[data-cy="person-lines"] li', "Rhonda Diaz")
            .closest("tr")
            .should("contain", "New Building Fund")
            .then((row) => personLines(row).should("contain", memberLine));

        cy.visit(`/finance/fund/2/contributors?fyid=${fyId}`);
        cy.get("#fundContributors tbody tr")
            .filter(':contains("Diaz")')
            .then((row) => {
                personLines(row).should("contain", memberLine);
                cy.wrap(row)
                    .invoke("text")
                    .should((text) => expect(text.replace(/\s+/g, " ")).to.contain("$ 120.00 $ 55.00"));
            });
    });

    it("shows the member's pledge and what they have given toward it in their Giving History tab", () => {
        cy.visit("/people/view/44");
        cy.get("#nav-item-giving").click();
        cy.get('[data-cy="person-pledge"]')
            .should("have.length", 1)
            .and("contain", "New Building Fund")
            .invoke("text")
            .should((text) => expect(text.replace(/\s+/g, " ")).to.contain("$ 40.00 of $ 120.00 given"));
        cy.get('[data-cy="person-pledge"] a').click();
        cy.location("pathname").should("eq", `/finance/pledge/${encodeURIComponent(pledgeKey)}`);
        cy.get("#pledge-given-by").should("contain", "Rhonda Diaz");
    });

    it("keeps the pledge's change history on its detail page", () => {
        cy.makePrivateAdminAPICall(
            "PUT",
            `/api/payments/${encodeURIComponent(pledgeKey)}`,
            { type: "Pledge", iMethod: "CASH", Date: today, FYID: fyId, schedule: "Once", FundSplit: split(150) },
            200,
        );
        cy.setupAdminSession();
        cy.visit(`/finance/pledge/${encodeURIComponent(pledgeKey)}`);
        cy.get("#pledge-history .list-group-item").should("have.length", 2);
        cy.get("#pledge-history .list-group-item").first().should("contain", "Recorded");
        cy.get("#pledge-history .list-group-item")
            .last()
            .should("contain", "Edited")
            .invoke("text")
            .should((text) => expect(text.replace(/\s+/g, " ")).to.contain("New Building Fund, Amount: $ 120.00 → $ 150.00"));
        cy.get("#pledge-given-by").should("contain", "Rhonda Diaz");
    });
});
