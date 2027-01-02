/// <reference types="cypress" />

import { budgetHistoryActions, clearTestBudget, clearTestExpenses } from "../../../support/expense-fixtures";
import { flagAsProblem } from "../../../support/problem-payment-fixtures";

// The finance chair asks what came in and what was spent, and on what. A month no other data uses
// keeps the category and grand totals exact.
const report = "/finance/reports/money-in-out";
const from = "2001-05-01";
const to = "2001-05-31";
const run = `${Date.now()}`.slice(-8);
const fundName = `-Money ${run}`;
const budgetYear = 5;
const reference = `Money report ${run}`;

describe("Money In and Out", () => {
    const keys = {};
    let fundId;

    const gift = (name, amount) =>
        cy
            .makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                type: "Payment", iMethod: "CASH", FYID: 5, FamilyID: null, Date: "2001-05-10",
                FundSplit: JSON.stringify([{ FundID: String(fundId), Amount: amount, NonDeductible: 0, Comment: "" }]),
            }, 200)
            .then(({ body }) => {
                keys[name] = body.groupKey;
            });
    const bill = (categoryId, amount) =>
        cy.makePrivateFinanceOnlyAPICall("POST", "/api/expenses", {
            payee: "Sample Supplier", date: "2001-05-15", amount, categoryId, fundId, reference,
        }, 201).its("body");

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/finance/api/funds", { name: fundName }, 201).then(({ body }) => {
            fundId = body.fund.id;
            gift("kept", 50);
            gift("flagged", 40);
            bill(1, "30.00");
            bill(1, "12.50");
            bill(2, "20.00");
            bill(2, "99.00").then(({ id }) =>
                cy.makePrivateFinanceOnlyAPICall("POST", `/api/expenses/${id}/actions`, { action: "cancel", version: 1, reason: "Entered twice" }, 200));
        });
        cy.then(() => flagAsProblem(keys.flagged));
    });

    after(() => {
        cy.then(() => Object.values(keys).forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404])));
        clearTestExpenses(reference);
        clearTestBudget(budgetYear);
        cy.then(() => fundId && cy.makePrivateAdminAPICall("DELETE", `/finance/api/funds/${fundId}`, null, 200));
    });

    it("refuses the page and the export without Finance", () => {
        cy.setupNoFinanceSession();
        for (const path of ["", "/export"]) {
            cy.visit(`${report}${path}`, { failOnStatusCode: false });
            cy.location("pathname").should("include", "/v2/access-denied");
        }
    });

    it("totals gifts and paid expenses by fund and category, and opens the expenses behind an amount", () => {
        cy.setupFinanceOnlySession();
        cy.visit("/finance/reports");
        cy.contains("#financeReports a", "Money In and Out").click();
        cy.contains("This is not a bank balance.").should("be.visible");
        cy.contains("flagged as a problem are not counted").should("be.visible");

        cy.get("#money-from").type(from);
        cy.get("#money-to").type(to);
        cy.contains("button", "Show Dates").click();
        cy.then(() => {
            cy.get(`#money-funds tr[data-fund="${fundId}"] [data-col="received"]`).should("contain.text", "50.00");
            cy.get(`#money-funds tr[data-fund="${fundId}"] [data-col="spent"]`).should("contain.text", "62.50");
            cy.get(`#money-funds tr[data-fund="${fundId}"] [data-col="difference"]`).should("contain.text", "-12.50");
        });
        cy.get('#money-categories tr[data-category="1"] [data-col="spent"]').should("contain.text", "42.50");
        cy.get('#money-categories tr[data-category="2"] [data-col="spent"]').should("contain.text", "20.00");
        cy.get('#money-categories tfoot [data-col="spent"]').should("contain.text", "62.50");

        cy.contains("a", "Export CSV").invoke("attr", "href").then((href) => {
            cy.request(new URL(href, Cypress.config("baseUrl")).href).then(({ headers, body }) => {
                expect(headers["content-type"]).to.include("text/csv");
                expect(headers["content-disposition"]).to.include(`money-in-out-${from}-${to}.csv`);
                const rows = body.trimEnd().split(/\r?\n/);
                expect(rows).to.include(`"\t${fundName}",50.00,62.50,-12.50`);
                expect(rows).to.include("Total,50.00,62.50,-12.50");
            });
        });

        cy.get('#money-categories tr[data-category="1"] a').click();
        cy.get("#expense-list tbody tr").should("have.length", 2);
        cy.get("#expense-total").should("contain.text", "42.50");

        cy.go("back");
        cy.get('#money-funds tfoot [data-col="spent"] a').click();
        cy.get("#expense-list tbody tr").should("have.length", 3);
        cy.get("#expense-total").should("contain.text", "62.50");
    });

    it("sets a yearly budget, shows what is left, and copies last year into empty categories only", () => {
        cy.setupFinanceOnlySession();
        cy.visit(`/finance/expenses/categories?fyid=${budgetYear}`);
        cy.get("#budget-1").clear().type("40");
        cy.get("#budget-2").clear().type("500");
        cy.get("#budget-save").click();
        cy.get("#expense-budget-notice").should("contain.text", "Budget saved.");
        cy.get("#budget-1").should("have.value", "40.00");

        cy.get("#budget-1").type("abc").clear().type("abc");
        cy.get("#budget-save").click();
        cy.get("#budget-1").should("have.class", "is-invalid");
        cy.get("#budget-error-1").should("be.visible");

        cy.visit(`${report}?fyid=${budgetYear}`);
        cy.get('#money-categories tr[data-category="1"] [data-col="budget"]').should("contain.text", "40.00");
        cy.get('#money-categories tr[data-category="1"] [data-col="left"]').should("contain.text", "Over budget");
        cy.get('#money-categories tr[data-category="2"] [data-col="left"]').should("contain.text", "480.00").and("not.contain.text", "Over budget");

        cy.contains("a", "Export CSV").invoke("attr", "href").then((href) => {
            cy.request(new URL(href, Cypress.config("baseUrl")).href).then(({ body }) => {
                const rows = body.trimEnd().split(/\r?\n/);
                expect(rows).to.include("Category,Budget,Spent,Left");
                expect(rows.some((row) => row.includes("500.00,20.00,480.00"))).to.equal(true);
            });
        });

        cy.visit(`${report}?from=${from}&to=${to}`);
        cy.get('#money-categories [data-col="budget"]').should("not.exist");

        cy.visit(`/finance/expenses/categories?fyid=${budgetYear + 1}`);
        cy.get("#budget-2").clear().type("75");
        cy.get("#budget-save").click();
        cy.visit(`/finance/expenses/categories?fyid=${budgetYear + 1}`);
        cy.get("#budget-copy").click();
        cy.get("#budget-2").should("have.value", "75.00");
        cy.get("#budget-1").should("have.value", "40.00");
        cy.then(() => budgetHistoryActions(budgetYear + 1)).should("include.members", ["budget.update", "budget.copy"]);
        cy.then(() => clearTestBudget(budgetYear + 1));
    });

    it("renders the CSV and the printout in the church locale, not the staff member's", () => {
        cy.getSystemConfig("sLanguage").then((saved) => {
            cy.setSystemConfig("sLanguage", "fr_FR");
            cy.makePrivateAdminAPICall("POST", "/api/user/904/setting/ui.locale", { value: "en_US" }, 200);
            cy.setupFinanceOnlySession();
            cy.request(`${report}/export?from=${from}&to=${to}`).its("body").should("include", "Dons reçus");
            cy.visit(`${report}?from=${from}&to=${to}`);
            cy.contains("#money-funds th", "Dons reçus").should("exist");
            cy.makePrivateAdminAPICall("POST", "/api/user/904/setting/ui.locale", { value: "" }, 200);
            cy.restoreSystemConfig("sLanguage", saved);
        });
    });
});
