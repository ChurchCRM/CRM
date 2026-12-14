/// <reference types="cypress" />

// "Apply Report Dates To: Deposit Date" only reaches payments on a deposit, so a payment
// recorded in the period but not yet deposited is left out. The preview must say so before
// generation, with the count, so its totals reconcile with the payments in the period (#13186).
const statementsPath = "/finance/reports/giving-statements";
const march = "DateStart=1997-03-01&DateEnd=1997-03-31";
const april = "DateStart=1997-04-01&DateEnd=1997-04-30";

describe("Giving statements: undeposited payments in a Deposit Date run", () => {
    const groupKeys = [];
    let depositId;

    const addPayment = (date, amount, extra = {}) =>
        cy
            .makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                type: "Payment", iMethod: "CASH", Date: date, FamilyID: "1", FYID: 29,
                FundSplit: JSON.stringify([{ FundID: "1", Amount: amount, NonDeductible: 0, Comment: "" }]),
                ...extra,
            }, 200)
            .then(({ body }) => groupKeys.push(body.groupKey));

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: "Undeposited warning", depositDate: "1997-03-10" }, 200).then(({ body: deposit }) => {
            depositId = deposit.Id;
            // March: one deposited payment ($70) and one recorded but undeposited ($30).
            addPayment("1997-03-03", 70, { DepositID: depositId });
            addPayment("1997-03-05", 30);
            // April: the only payment is undeposited.
            addPayment("1997-04-07", 45);
        });
    });
    after(() => {
        groupKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404]));
        cy.then(() => depositId && cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, [200, 404]));
    });
    beforeEach(() => cy.setupAdminSession());

    it("warns on the preview with the count and amount left out, and the totals reconcile", () => {
        cy.visit(`${statementsPath}?preview=1&${march}&datetype=Deposit`);
        cy.get("#undepositedWarning").should("be.visible").and("contain", "1 payment").and("contain", "30.00").and("contain", "not on any deposit");
        cy.get("#previewGifts").should("have.text", "1");
        cy.get("#previewTotal").should("contain", "70.00");

        // Payment Date keeps the undeposited payment, with no warning: 70 + 30.
        cy.visit(`${statementsPath}?preview=1&${march}&datetype=Payment`);
        cy.get("#undepositedWarning").should("not.exist");
        cy.get("#previewGifts").should("have.text", "2");
        cy.get("#previewTotal").should("contain", "100.00");
    });

    it("warns in the preview popup before download", () => {
        cy.visit(statementsPath);
        cy.get("#DateStart").invoke("val", "1997-03-01");
        cy.get("#DateEnd").invoke("val", "1997-03-31");
        cy.get("#datetypeDeposit").check();
        cy.get("#previewReport").click();

        cy.get("#givingPreviewModal").should("be.visible");
        cy.get("#modalUndeposited").should("be.visible").and("contain", "1 payment").and("contain", "30.00");
        cy.get("#modalGifts").should("have.text", "1");
        cy.get("#modalTotal").should("contain", "70.00");

        // The same period by Payment Date has nothing left out, so the popup carries no warning.
        cy.visit(statementsPath);
        cy.get("#DateStart").invoke("val", "1997-03-01");
        cy.get("#DateEnd").invoke("val", "1997-03-31");
        cy.get("#datetypePayment").check();
        cy.get("#previewReport").click();
        cy.get("#givingPreviewModal").should("be.visible");
        cy.get("#modalUndeposited").should("not.be.visible");
        cy.get("#modalGifts").should("have.text", "2");
    });

    it("still warns when every payment in the period is undeposited and nothing is found", () => {
        cy.visit(`${statementsPath}?preview=1&${april}&datetype=Deposit`);
        cy.contains("No Data Found");
        cy.get("#undepositedWarning").should("be.visible").and("contain", "1 payment").and("contain", "45.00");
    });

    it("does not warn when one deposit is chosen", () => {
        cy.request({
            method: "POST",
            url: `${statementsPath}/preview`,
            form: true,
            body: { DateStart: "1997-03-01", DateEnd: "1997-03-31", datetype: "Deposit", deposit: String(depositId) },
        }).then(({ body }) => {
            expect(body.undepositedWarning).to.eq("");
            expect(body.gifts).to.eq(1);
        });
        cy.request({
            method: "POST",
            url: `${statementsPath}/preview`,
            form: true,
            body: { DateStart: "1997-03-01", DateEnd: "1997-03-31", datetype: "Deposit" },
        }).its("body.undepositedWarning").should("contain", "1 payment");
    });
});
