/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";

// The Method column on a giving statement reads like the portal's giving history,
// not like the stored codes (#13447).
const statement = "/finance/reports/giving-statements/download?DateStart=1993-04-11&DateEnd=1993-04-11&family=1&datetype=Payment";

describe("Giving statements: payment method labels", () => {
    const groupKeys = [];
    beforeEach(() => cy.setupAdminSession());
    after(() => groupKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404])));

    const addPayment = (method, amount) => cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
        type: "Payment", iMethod: method, Date: "1993-04-11", FamilyID: "1", FYID: 29,
        FundSplit: JSON.stringify([{ FundID: "1", Amount: amount, NonDeductible: 0, Comment: "" }]),
    }, 200).then(({ body: created }) => groupKeys.push(created.groupKey));

    it("prints Credit Card and Bank Draft instead of the stored codes", () => {
        addPayment("CREDITCARD", 35);
        addPayment("BANKDRAFT", 45);
        cy.freshAdminFormLogin({ enabled: true });
        cy.request({ url: statement, encoding: "binary" }).then((response) => {
            expect(response.headers["content-type"]).to.include("application/pdf");
            return pdfText(response.body).then((lines) => {
                const text = lines.join(" ").replace(/\s+/g, " ");
                expect(text).to.include("Credit Card");
                expect(text).to.include("Bank Draft");
                expect(text).to.not.include("CREDITCARD");
                expect(text).to.not.include("BANKDRAFT");
            });
        });
    });
});
