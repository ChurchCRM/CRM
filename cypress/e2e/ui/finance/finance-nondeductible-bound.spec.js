/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";

describe("A payment's non-deductible amount stays inside the gift", () => {
    const date = "2019-03-14";
    const familyId = 2;
    const refusal = "The non-deductible amount must be between 0 and the fund amount.";
    const groupKeys = [];
    let fyId;
    let settingBefore;

    const payment = (nonDeductible) => ({
        type: "Payment",
        iMethod: "CASH",
        FamilyID: familyId,
        Date: date,
        FYID: fyId,
        FundSplit: JSON.stringify([{ FundID: "1", Amount: 100, NonDeductible: nonDeductible, Comment: "" }]),
    });

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then(({ body }) => {
            fyId = body.fyId;
        });
        cy.getSystemConfig("bEnableNonDeductible").then((value) => {
            settingBefore = value;
        });
    });

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        groupKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
        cy.restoreSystemConfig("bEnableNonDeductible", settingBefore);
    });

    ["0", "1"].forEach((enabled) => {
        it(`refuses an amount below 0 or above the gift, and states a valid one, with the setting ${enabled === "1" ? "on" : "off"}`, () => {
            cy.setSystemConfig("bEnableNonDeductible", enabled);
            [-5, 150].forEach((nonDeductible) => {
                cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", payment(nonDeductible), 400).then(({ body }) => {
                    expect(body.message).to.equal(refusal);
                });
            });
            cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", payment(20), 200).then(({ body }) => {
                groupKeys.push(body.groupKey);
                cy.request({
                    url: `/finance/reports/giving-statements/download?familyId=${familyId}&DateStart=${date}&DateEnd=${date}`,
                    encoding: "binary",
                })
                    .then((response) => pdfText(response.body))
                    .then((lines) => expect(lines.join(" ")).to.include("80.00"));
                cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(body.groupKey)}`, null, 200);
            });
        });
    });
});
