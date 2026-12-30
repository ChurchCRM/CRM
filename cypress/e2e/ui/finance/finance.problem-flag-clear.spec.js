/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";
import { flagFundRow } from "../../../support/problem-payment-fixtures";

// Treasurer checks a split payment flagged as a problem on one fund row, then clears the flag so the
// payment goes back on the family's statement (#14800).
const statements = "/finance/reports/giving-statements";
const year = 2004;
const note = "Matched the check to the bank statement";

before(() => cy.useChurchTimeZone());
after(() => cy.useHostTimeZone());

describe("Treasurer clears a payment's problem flag", () => {
    const run = `${Date.now()}`.slice(-6);
    const familyName = `ProblemFlag${run}`;
    const checkNo = `44${run}`;
    let familyId;
    let depositId;
    let groupKey;

    const paymentPage = () => `/finance/payment/${encodeURIComponent(groupKey)}`;
    const payment = () => cy.request(`/api/payments/pledges/${encodeURIComponent(groupKey)}`).its("body");

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/families", {
            family: { name: familyName, address1: "14 Sample Lane", city: "Sample City", state: "MI", zip: "48000", country: "US" },
            members: [{ firstName: "Flag", lastName: familyName, roleId: 1, gender: 2, email: `flag.${run}@example.com` }],
        }, 201).then(({ body }) => {
            familyId = body.family.id;
        });
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: familyName, depositDate: `${year}-04-04` }, 200).then(({ body }) => {
            depositId = body.Id;
        });
        cy.then(() =>
            cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                type: "Payment", iMethod: "CHECK", iCheckNo: checkNo, FYID: 29, FamilyID: String(familyId), Date: `${year}-04-04`, DepositID: depositId,
                FundSplit: JSON.stringify([
                    { FundID: "1", Amount: 60, NonDeductible: 0, Comment: "" },
                    { FundID: "2", Amount: 40, NonDeductible: 0, Comment: "" },
                ]),
            }, 200).then(({ body }) => {
                groupKey = body.groupKey;
                flagFundRow(groupKey, 2);
            }),
        );
    });
    beforeEach(() => cy.setupAdminSession());
    after(() => {
        cy.then(() => depositId && cy.reopenDeposit(depositId, [200, 409]));
        cy.then(() => groupKey && cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(groupKey)}`, null, [200, 404]));
        cy.then(() => depositId && cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, [200, 404]));
        cy.then(() => familyId && cy.cleanupFamilies([familyId]));
    });

    it("sees the flag on the deposit, the payment and the editor, and an edit keeps it", () => {
        cy.visit(`/finance/deposit/${depositId}`);
        cy.contains("#paymentsTable tbody tr", familyName).find('[data-cy="payment-problem-badge"]').should("have.text", "Problem");

        cy.visit(paymentPage());
        cy.get("#paymentProblemAlert").should("contain", "Flagged as a problem.").and("contain", "left off every giving statement");
        cy.get("#clearProblemBtn").should("be.visible");

        cy.visit(`${paymentPage()}/edit`);
        cy.get("#paymentProblemAlert").should("contain", "Saving keeps the flag. Clear it on the payment page.");
        cy.get("#clearProblemBtn").should("not.exist");
        cy.intercept("PUT", "**/api/payments/*").as("savePayment");
        cy.get(".fund-comment").first().clear().type("Checked envelope");
        cy.get("#savePledgeBtn").click();
        cy.wait("@savePayment").its("response.statusCode").should("eq", 200);
        cy.location("pathname").should("include", "/finance/payment/").and("not.include", "/edit");
        cy.get("#paymentProblemAlert").should("be.visible");
        payment().then((body) => {
            expect(body.problem).to.equal(true);
            expect(body.funds.map((fund) => [fund.comment, fund.problem])).to.deep.equal([["Checked envelope", true], ["", true]]);
        });
    });

    it("clears the flag on the closed deposit with a note, and the payment goes back on the statement", () => {
        cy.makePrivateAdminAPICall("POST", `/api/deposits/${depositId}`, {
            depositType: "Bank", depositComment: familyName, depositDate: `${year}-04-04`, depositClosed: true,
        }, 200);
        cy.visit(`${statements}?preview=1&year=${year}&familyId=${familyId}`);
        cy.get('#paymentsToConfirm [data-confirm="problem"] [data-confirm-text]').should("contain", "1 payment").and("contain", "100.00");

        cy.visit(paymentPage());
        cy.intercept("POST", "**/problem/clear").as("clearFlag");
        cy.get("#clearProblemBtn").click();
        cy.get(".bootbox-prompt").should("be.visible").and("contain", "Clear the problem flag?").and("contain", "What did you check?");
        cy.get(".bootbox-prompt .bootbox-accept").should("have.text", "Clear flag").click();
        cy.get(".bootbox-prompt").should("be.visible");
        cy.get("@clearFlag.all").should("have.length", 0);
        cy.get(".bootbox-prompt .bootbox-input").type(note);
        cy.get(".bootbox-prompt .bootbox-accept").click();
        cy.wait("@clearFlag").its("response.statusCode").should("eq", 200);

        cy.waitForNotification("Problem flag cleared");
        cy.get("#paymentProblemAlert").should("not.exist");
        cy.contains("#pledge-history .list-group-item", "Problem flag cleared")
            .should("contain", "by Church Admin")
            .and("contain", "Flagged funds: ").and("contain", "New Building Fund")
            .and("contain", `What was checked: ${note}`);
        payment().its("problem").should("equal", false);

        cy.visit(`${statements}?preview=1&year=${year}&familyId=${familyId}`);
        cy.get("#previewStatements").should("have.text", "1");
        cy.get("#previewTotal").should("contain", "100.00");
        cy.get('#paymentsToConfirm [data-confirm="problem"]').should("not.exist");
        cy.request({ url: `${statements}/download?output=pdf&year=${year}&familyId=${familyId}`, encoding: "binary" })
            .then((response) => pdfText(response.body))
            .then((lines) => expect(lines.join(" ")).to.include(familyName).and.include("100.00").and.include(checkNo));

        cy.visit(`/finance/deposit/${depositId}`);
        cy.contains("#paymentsTable tbody tr", familyName).find('[data-cy="payment-problem-badge"]').should("not.exist");
    });
});
