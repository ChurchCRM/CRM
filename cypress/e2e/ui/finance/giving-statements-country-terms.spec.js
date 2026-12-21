/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";

// Giving statement terms follow the church country on Church Info, not the UI language (#13312):
// US: fixed IRS wording, not editable. Canada: fixed CRA wording, not editable.
// Any other country: a default wording the church can customize in Statement Settings.
const download = "/finance/reports/giving-statements/download";
const day = (date) => `${download}?DateStart=${date}&DateEnd=${date}&family=1&datetype=Payment`;
const settings = "/finance/statements/settings";

const IRS = "No goods or services were provided in exchange for these contributions, other than intangible religious benefits.";
const CRA = "This is not an official receipt for income tax purposes.";
const OTHER_DEFAULT = "Thank you for your generous gifts. This statement lists the gifts recorded for the period shown.";

describe("Giving statement terms by country", () => {
    const groupKeys = [];
    const date = "1995-03-08";

    const setConfig = (key, value) => cy.makePrivateAdminAPICall("POST", `/admin/api/system/config/${key}`, { value }, 200);

    before(() => {
        cy.setupAdminSession();
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment", iMethod: "CASH", Date: date, FamilyID: "1", FYID: 29,
            FundSplit: JSON.stringify([{ FundID: "1", Amount: 75, NonDeductible: 0, Comment: "" }]),
        }, 200).then(({ body: created }) => groupKeys.push(created.groupKey));
    });

    after(() => {
        cy.setupAdminSession();
        groupKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404]));
        setConfig("sChurchCountry", "United States");
        setConfig("sGivingStatementTerms", "");
    });

    beforeEach(() => cy.setupAdminSession());

    const statementText = () => {
        cy.freshAdminFormLogin({ enabled: true });
        return cy.request({ url: day(date), encoding: "binary" }).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.headers["content-type"]).to.include("application/pdf");
            return pdfText(response.body).then((lines) => lines.join(" ").replace(/\s+/g, " "));
        });
    };

    it("a US church prints the fixed IRS wording, which cannot be edited", () => {
        setConfig("sChurchCountry", "United States");
        statementText().then((text) => {
            expect(text).to.include("75.00");
            expect(text).to.include(IRS);
            expect(text).to.include("Tax-deductible amount");
            expect(text).to.not.include(CRA);
            expect(text).to.not.include(OTHER_DEFAULT);
        });
        cy.visit(settings);
        cy.get("#statement-terms-fixed").should("be.visible").and("contain.text", "fixed IRS terms");
        cy.get("#statement-terms-fixed-text").should("be.disabled").and("have.value", IRS);
        cy.get("[name='sGivingStatementTerms']").should("not.exist");
        cy.makePrivateAdminAPICall("POST", "/finance/api/config/sGivingStatementTerms", { value: "Changed" }, 400);
    });

    it("a Canadian church prints the fixed Canada terms, which cannot be edited", () => {
        setConfig("sChurchCountry", "Canada");
        statementText().then((text) => {
            expect(text).to.include("75.00");
            expect(text).to.include(CRA);
            expect(text).to.not.include(IRS);
            expect(text).to.not.include("Tax-deductible amount");
        });
        cy.visit(settings);
        cy.get("#statement-terms-fixed").should("be.visible").and("contain.text", "fixed Canada Revenue Agency terms");
        cy.get("#statement-terms-fixed-text").should("be.disabled").and("include.value", CRA);
        cy.get("[name='sGivingStatementTerms']").should("not.exist");
        cy.makePrivateAdminAPICall("POST", "/finance/api/config/sGivingStatementTerms", { value: "Changed" }, 400);
    });

    it("a church in another country prints the default wording, and its edited wording", () => {
        setConfig("sChurchCountry", "Germany");
        setConfig("sGivingStatementTerms", "");
        statementText().then((text) => {
            expect(text).to.include("75.00");
            expect(text).to.include(OTHER_DEFAULT);
            expect(text).to.not.include(IRS);
            expect(text).to.not.include("Tax-deductible amount");
        });
        cy.visit(settings);
        cy.get("#statement-terms-fixed").should("not.exist");
        cy.intercept("POST", "**/finance/api/config/sGivingStatementTerms").as("saveTerms");
        const custom = "Spendenbescheinigung: wir bestätigen den Erhalt Ihrer Zuwendungen.";
        cy.get("#statementWording [name='sGivingStatementTerms']")
            .should("be.visible")
            .and("not.be.disabled")
            .clear()
            .type(custom)
            .blur();
        cy.wait("@saveTerms").its("response.statusCode").should("eq", 200);
        statementText().then((text) => {
            expect(text).to.include(custom);
            expect(text).to.not.include(OTHER_DEFAULT);
            expect(text).to.not.include(IRS);
        });
    });
});
