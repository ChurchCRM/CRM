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
                .find((child) => child.uri.endsWith(`/finance/payment/${encodeURIComponent(groupKey)}`));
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

describe("API Search - payment on a deposit", () => {
    const checkNo = "918274";
    const amount = 91236;
    let groupKey;
    let depositId;

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: "Search labels", depositDate: "2025-10-25" }, 200)
            .then(({ body: deposit }) => {
                depositId = deposit.Id;
                return cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                    type: "Payment",
                    iMethod: "CHECK",
                    iCheckNo: checkNo,
                    DepositID: depositId,
                    Date: "2025-10-25",
                    FamilyID: "1",
                    FYID: 29,
                    FundSplit: JSON.stringify([{ FundID: "1", Amount: amount, NonDeductible: 0, Comment: "" }]),
                }, 200);
            })
            .then(({ body }) => {
                groupKey = body.groupKey;
            });
    });

    after(() => {
        cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(groupKey)}`, null, 200);
        cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, 200);
    });

    const resultText = (query) =>
        cy.makePrivateAdminAPICall("GET", `/api/search/${query}`, null, 200).then((resp) => {
            const result = resp.body.flatMap((group) => group.children).find((child) => child.uri.endsWith(`/finance/deposit/${depositId}`));
            expect(result, "payment result").to.exist;
            return result.text;
        });

    it("names the deposit after the check number", () => {
        resultText(checkNo).should("equal", `Check ${checkNo} on Deposit ${depositId}`);
    });

    it("names the deposit after the amount", () => {
        resultText(`${amount - 1}-${amount + 1}`).should("match", new RegExp(`^\\S.* Payment on Deposit ${depositId}$`));
    });

    it("shows the same label on the full results page", () => {
        cy.setupAdminApiSession();
        cy.visit(`/v2/search?q=${checkNo}`);
        cy.contains("a", `Check ${checkNo} on Deposit ${depositId}`).should("have.attr", "href").and("match", new RegExp(`/finance/deposit/${depositId}$`));
    });
});
