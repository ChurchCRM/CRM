/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";

// IRS Publication 1771 / IRC 6115: a gift with goods or services in return (its
// non-deductible amount) gets the quid pro quo disclosure, naming the goods or
// services, their good-faith value and the deductible portion; gifts with none
// keep the "no goods or services" affirmation (#13185).
const download = "/finance/reports/giving-statements/download";
const day = (date) => `${download}?DateStart=${date}&DateEnd=${date}&family=1&datetype=Payment`;

describe("Giving statements: quid pro quo disclosure", () => {
    const groupKeys = [];
    beforeEach(() => cy.setupAdminSession());
    after(() => groupKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404])));

    const addPayment = (date, split) => cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
        type: "Payment", iMethod: "CASH", Date: date, FamilyID: "1", FYID: 29,
        FundSplit: JSON.stringify(split),
    }, 200).then(({ body: created }) => groupKeys.push(created.groupKey));

    const statementText = (date) => {
        cy.freshAdminFormLogin({ enabled: true });
        return cy.request({ url: day(date), encoding: "binary" }).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.headers["content-type"]).to.include("application/pdf");
            return pdfText(response.body).then((lines) => lines.join(" ").replace(/\s+/g, " "));
        });
    };

    it("a pure gift keeps the affirmation and a dinner-ticket gift gets the quid pro quo disclosure", () => {
        addPayment("1996-05-12", [{ FundID: "1", Amount: 100, NonDeductible: 0, Comment: "" }]);
        addPayment("1996-05-12", [{ FundID: "1", Amount: 150, NonDeductible: 40, Comment: "Spring gala dinner ticket" }]);
        statementText("1996-05-12").then((text) => {
            expect(text).to.include("Total contributions");
            expect(text).to.include("250.00");
            // Tax-deductible amount on the totals: 250 - 40.
            expect(text).to.include("210.00");
            // The pure gift keeps the affirmation, worded for the other gifts.
            expect(text).to.include("No goods or services were provided in exchange for your other contributions on this statement");
            expect(text).to.not.include("in exchange for these contributions");
            // The dinner gift: disclosure, description, good-faith estimate and deductible portion.
            expect(text).to.include("Goods or services provided in exchange for gifts");
            expect(text).to.include("deductible for federal income tax purposes is limited to the excess");
            expect(text).to.include("good-faith estimate");
            expect(text).to.include("Spring gala dinner ticket");
            expect(text).to.include("40.00");
            expect(text).to.include("110.00");
        });
    });

    it("a statement where every gift had goods or services drops the affirmation", () => {
        addPayment("1996-06-09", [{ FundID: "1", Amount: 80, NonDeductible: 80, Comment: "Concert ticket" }]);
        statementText("1996-06-09").then((text) => {
            expect(text).to.include("Goods or services provided in exchange for gifts");
            expect(text).to.include("Concert ticket");
            expect(text).to.not.include("No goods or services were provided");
        });
    });

    it("a statement with no non-deductible amounts is unchanged", () => {
        addPayment("1996-07-14", [{ FundID: "1", Amount: 60, NonDeductible: 0, Comment: "Weekly offering" }]);
        statementText("1996-07-14").then((text) => {
            expect(text).to.include("60.00");
            expect(text).to.include("No goods or services were provided in exchange for these contributions, other than intangible religious benefits.");
            expect(text).to.not.include("Goods or services provided in exchange for gifts");
            expect(text).to.not.include("good-faith estimate");
            expect(text).to.not.include("other contributions on this statement");
            expect(text).to.not.include("Weekly offering");
        });
    });
});
