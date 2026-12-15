/// <reference types="cypress" />

describe("API Search - payment with no deposit", () => {
    const checkNo = "918273";
    const amount = 91234;
    let groupKey;

    before(() => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/payments/pledges",
            {
                type: "Payment",
                iMethod: "CHECK",
                iCheckNo: checkNo,
                DepositID: null,
                Date: "2025-10-25",
                FamilyID: "1",
                FYID: 29,
                FundSplit: JSON.stringify([
                    { FundID: "1", Amount: amount, NonDeductible: 0, Comment: "" },
                ]),
            },
            200,
        ).then((resp) => {
            groupKey = resp.body.groupKey;
        });
    });

    after(() => {
        cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(groupKey)}`, null, 200);
    });

    const expectPaymentLink = (query, textPattern) => {
        cy.makePrivateAdminAPICall("GET", `/api/search/${query}`, null, 200).then((resp) => {
            const result = resp.body
                .flatMap((group) => group.children)
                .find((child) => child.uri.endsWith(`/finance/pledge/${encodeURIComponent(groupKey)}`));
            expect(result, "payment result").to.exist;
            expect(result.text).to.match(textPattern);
            expect(result.text).to.not.include("on Deposit");
        });
    };

    it("lists the payment by check number", () => {
        expectPaymentLink(checkNo, new RegExp(`^Check ${checkNo}$`));
    });

    it("lists the payment by amount range", () => {
        expectPaymentLink(`${amount - 1}-${amount + 1}`, /Payment$/);
    });
});
