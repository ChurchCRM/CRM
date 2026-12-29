/// <reference types="cypress" />

// "Apply Report Dates To: Deposit Date" only reaches payments through a deposit dated in
// the period, so two groups recorded in the period are left out: payments not yet deposited,
// and payments on a deposit dated outside the period. The preview must say so before
// generation, each group with its count, so its totals reconcile with the payments in the
// period (#13186).
const statementsPath = "/finance/reports/giving-statements";
const march = "DateStart=1997-03-01&DateEnd=1997-03-31";
const april = "DateStart=1997-04-01&DateEnd=1997-04-30";
const may = "DateStart=1997-05-01&DateEnd=1997-05-31";

describe("Giving statements: undeposited payments in a Deposit Date run", () => {
    const groupKeys = [];
    let depositId;
    let outsideDepositId;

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
            // April: the only payment recorded in April is undeposited.
            addPayment("1997-04-07", 45);
            // May: an undeposited payment and nothing else.
            addPayment("1997-05-06", 55);
        });
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: "Outside period", depositDate: "1997-04-02" }, 200).then(({ body: deposit }) => {
            outsideDepositId = deposit.Id;
            // Recorded in March but deposited on an April-dated deposit: a March
            // Deposit Date run leaves it out even though it is deposited.
            addPayment("1997-03-08", 25, { DepositID: outsideDepositId });
        });
    });
    after(() => {
        groupKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404]));
        cy.then(() => depositId && cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, [200, 404]));
        cy.then(() => outsideDepositId && cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${outsideDepositId}`, null, [200, 404]));
    });
    beforeEach(() => cy.setupAdminSession());

    it("warns on the preview with the count and amount left out, and the totals reconcile", () => {
        cy.visit(`${statementsPath}?preview=1&${march}&datetype=Deposit`);
        cy.get("#undepositedWarning").should("be.visible").and("contain", "1 payment").and("contain", "30.00").and("contain", "not on any deposit");
        cy.get("#previewGifts").should("have.text", "1");
        cy.get("#previewTotal").should("contain", "70.00");

        // Payment Date keeps the undeposited payment, with no warning: 70 + 30 + 25.
        cy.visit(`${statementsPath}?preview=1&${march}&datetype=Payment`);
        cy.get("#undepositedWarning").should("not.exist");
        cy.get("#previewGifts").should("have.text", "3");
        cy.get("#previewTotal").should("contain", "125.00");
    });

    it("warns separately about payments on a deposit dated outside the period, and the totals reconcile", () => {
        cy.visit(`${statementsPath}?preview=1&${march}&datetype=Deposit`);
        cy.get("#undepositedWarning").should("be.visible")
            .and("contain", "not on any deposit")
            .and("contain", "on a deposit dated outside this period")
            .and("contain", "25.00");
        cy.get("#previewGifts").should("have.text", "1");
        cy.get("#previewTotal").should("contain", "70.00");

        // The April run reaches the payment through its deposit, so April warns
        // only about its own undeposited payment.
        cy.visit(`${statementsPath}?preview=1&${april}&datetype=Deposit`);
        cy.get("#previewGifts").should("have.text", "1");
        cy.get("#previewTotal").should("contain", "25.00");
        cy.get("#undepositedWarning").should("be.visible").and("contain", "45.00").and("not.contain", "outside this period");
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
        cy.get("#modalGifts").should("have.text", "3");
    });

    it("still warns when every payment in the period is undeposited and nothing is found", () => {
        cy.visit(`${statementsPath}?preview=1&${may}&datetype=Deposit`);
        cy.contains("No Data Found");
        cy.get("#undepositedWarning").should("be.visible").and("contain", "1 payment").and("contain", "55.00");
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
