/// <reference types="cypress" />

describe("Deleted deposits: payments removed with a deposit", () => {
    const date = "2024-07-08";

    const payment = (fyId, depositId, checkNo, funds) => ({
        type: "Payment",
        iMethod: "CHECK",
        iCheckNo: checkNo,
        FamilyID: 9,
        Date: date,
        FYID: fyId,
        schedule: "Once",
        DepositID: depositId,
        FundSplit: JSON.stringify(funds.map(([FundID, Amount]) => ({ FundID, Amount, NonDeductible: 0, Comment: "" }))),
    });

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then(({ body: { fyId } }) => {
            cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: "Deleted lookup", depositDate: date }, 200).then(
                ({ body: deposit }) => {
                    cy.wrap(deposit.Id).as("depositId");
                    cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", payment(fyId, deposit.Id, "4512", [["1", 30], ["2", 45.5]]), 200);
                    cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", payment(fyId, deposit.Id, "4513", [["2", 20]]), 200);
                    cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${deposit.Id}`, null, 200);
                },
            );
        });
    });

    it("shows who deleted the deposit, when, and each payment's fund amounts", function () {
        cy.setupFinanceOnlySession();
        cy.visit("/finance/deposit/search");
        cy.get("#deletedDepositsLink").click();
        cy.location("pathname").should("match", /\/finance\/deposit\/deleted$/);

        cy.get("#deleted-deposit-id").type(String(this.depositId));
        cy.get("form").contains("button", "Search").click();
        cy.location("search").should("include", `depositId=${this.depositId}`);

        cy.get(".deleted-deposit").should("have.length", 1);
        cy.get(`#deleted-deposit-${this.depositId}`).within(() => {
            cy.get(".card-header").should("contain", `#${this.depositId}`).and("contain", "Deleted").and("contain", " by ");
            cy.get(".card-header").should("contain", "95.50");
            cy.get("tbody tr").should("have.length", 2);
            cy.get("tbody").should("contain", "30.00").and("contain", "45.50").and("contain", "20.00").and("contain", "Check Payment #4512").and("contain", "Check Payment #4513");
        });
    });

    it("lists the deleted deposit without a filter and says so when a deposit number has none", function () {
        cy.setupFinanceOnlySession();
        cy.visit("/finance/deposit/deleted");
        cy.get(`#deleted-deposit-${this.depositId}`).should("exist");

        cy.visit("/finance/deposit/deleted?depositId=1");
        cy.get(".deleted-deposit").should("not.exist");
        cy.get("#deleted-deposits-empty").should("be.visible");
    });

    it("sends a user without Finance to access denied", () => {
        cy.setupNoFinanceSession();
        cy.request({ url: "/finance/deposit/deleted", followRedirect: false, failOnStatusCode: false }).then((response) => {
            expect(response.status).to.eq(302);
            expect(response.headers.location).to.include("system/access-denied?role=Finance");
        });
    });
});
