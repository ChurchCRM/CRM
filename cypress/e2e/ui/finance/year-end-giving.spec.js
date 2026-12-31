/// <reference types="cypress" />

/**
 * Year-end giving is the finance team's starting point: pick a year, review what is ready,
 * then download the statements.
 */
const yearEndPath = "/finance/reports/year-end";

describe("Year-End Giving", () => {
    beforeEach(() => cy.setupAdminSession());

    it("a year with payments offers PDF, CSV and a filtered review for that year", () => {
        cy.visit(`${yearEndPath}?year=2018`);
        cy.get("#yearGifts")
            .invoke("text")
            .then((text) => expect(Number(text)).to.be.greaterThan(0));
        cy.get("#yearPdf").should("have.attr", "href").and("include", "DateStart=2018-01-01");
        cy.get("#customStatements").click();
        cy.get("#previewStatements")
            .invoke("text")
            .then((text) => expect(Number(text)).to.be.greaterThan(0));
    });

});

// Seed payments from June 2017 and March 2018 fall in 2017/18; the April 2021 gifts, which have no giver, in 2021/22.
// Statements follow the fiscal year only when the church chooses fiscal-year statements (#13184).
describe("Year-End Giving with an April fiscal year and fiscal-year statements", () => {
    let originalMonth;
    let originalPeriod;

    before(() => {
        cy.setupAdminSession();
        cy.getSystemConfig("iFYMonth").then((value) => {
            originalMonth = value;
        });
        cy.getSystemConfig("sGivingStatementPeriod").then((value) => {
            originalPeriod = value;
        });
        cy.makePrivateAdminAPICall("POST", "admin/api/system/config/iFYMonth", { value: "4" }, 200);
        cy.makePrivateAdminAPICall("POST", "admin/api/system/config/sGivingStatementPeriod", { value: "fiscal" }, 200);
    });

    after(() => {
        cy.setupAdminSession();
        cy.restoreSystemConfig("iFYMonth", originalMonth);
        cy.restoreSystemConfig("sGivingStatementPeriod", originalPeriod);
    });

    beforeEach(() => cy.setupAdminSession());

    it("offers the current fiscal year and each fiscal year with payments, by its label", () => {
        const today = new Date();
        const currentEndYear = today.getMonth() + 1 >= 4 ? today.getFullYear() + 1 : today.getFullYear();

        cy.visit(yearEndPath);
        cy.get(`#year option[value='${currentEndYear}']`).should("exist");
        cy.get("#year option").then((options) => {
            const values = [...options].map((option) => option.value);
            expect(values).to.include.members(["2022", "2018"]);
            expect(values).not.to.include("2021");
            expect(values).not.to.include("2017");
        });
        cy.get("#year option[value='2022']").should("have.text", "2021/22");
    });

    it("a fiscal year that ends in the next calendar year covers its own dates", () => {
        cy.visit(`${yearEndPath}?year=2022`);
        cy.get("#year option:selected").should("have.value", "2022");
        cy.get("#yearChecklist").should("contain", "gifts have no giver");
        cy.get("#customStatements")
            .should("have.attr", "href")
            .and("include", "DateStart=2021-04-01")
            .and("include", "DateEnd=2022-03-31");
    });
});

describe("Year-End Giving keeps one year and saves the wording as it changes", () => {
    beforeEach(() => cy.setupAdminSession());

    it("the year picked on the dashboard is the year on Year-End Giving and Giving Statements", () => {
        // Fiscal year id 22 ends in 2018.
        cy.visit("/finance/?fyid=22");
        cy.visit(yearEndPath);
        cy.get("#year option:selected").should("have.value", "2018");
        cy.visit("/finance/reports/giving-statements");
        cy.get("#DateStart").should("have.value", "2018-01-01");
        cy.get("#DateEnd").should("have.value", "2018-12-31");
    });

    it("the year picked on Year-End Giving is the year the dashboard card reports", () => {
        cy.visit(`${yearEndPath}?year=2018`);
        cy.visit("/finance/");
        cy.get("#year-end-entry a.btn-primary").should("have.attr", "href").and("include", "/finance/reports/year-end?year=2018");
    });

    it("keeps statement setup on Statement Settings, not inline", () => {
        cy.visit(yearEndPath);
        cy.get("#statementWording").should("not.exist");
        cy.get("#statementSettingsLink").should("have.attr", "href").and("include", "/finance/statements/settings");
        cy.get("#sampleLetter").should("have.attr", "href").and("include", "/giving-statements/sample");
    });

    it("Review and Filter opens the filters with the totals and Back returns here", () => {
        cy.visit(`${yearEndPath}?year=2018`);
        cy.get("#customStatements").click();
        cy.get("#previewStatements").invoke("text").then((text) => expect(Number(text)).to.be.greaterThan(0));
        cy.contains("a.btn", "Back").click();
        cy.location("pathname").should("include", yearEndPath);
    });
});

describe("Year-End Giving counts payments saved with no deposit", () => {
    let groupKey;

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment", iMethod: "CASH", Date: "1994-06-05", FamilyID: "1", FYID: 29,
            FundSplit: JSON.stringify([{ FundID: "1", Amount: 40, NonDeductible: 0, Comment: "" }]),
        }, 200).then(({ body }) => {
            groupKey = body.groupKey;
        });
    });
    after(() => {
        cy.then(() => groupKey && cy.makePrivateAdminAPICall("DELETE", `/api/payments/${groupKey}`, null, [200, 404]));
    });
    beforeEach(() => cy.setupAdminSession());

    it("a payment saved without a deposit turns the Payments to Confirm step to a warning", () => {
        cy.visit(`${yearEndPath}?year=1994`);
        cy.get("#year option:selected").should("have.value", "1994");
        cy.get("#yearConfirm").should("contain", "On statements, to confirm: 1").find(".avatar").should("have.class", "bg-warning");
    });
});

describe("Year-End Giving links to the open deposits it counts", () => {
    let depositId;
    let groupKey;

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: "Year-end open deposit", depositDate: "1993-03-07" }, 200).then(({ body }) => {
            depositId = body.Id;
            cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                type: "Payment", iMethod: "CASH", Date: "1993-03-07", FamilyID: "1", FYID: 29, DepositID: depositId,
                FundSplit: JSON.stringify([{ FundID: "1", Amount: 25, NonDeductible: 0, Comment: "" }]),
            }, 200).then(({ body: payment }) => {
                groupKey = payment.groupKey;
            });
        });
    });
    after(() => {
        cy.then(() => groupKey && cy.makePrivateAdminAPICall("DELETE", `/api/payments/${groupKey}`, null, [200, 404]));
        cy.then(() => depositId && cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, [200, 404]));
    });
    beforeEach(() => cy.setupAdminSession());

    it("the Close All Deposits View link opens Deposit Search on just those deposits", () => {
        cy.visit(`${yearEndPath}?year=1993`);
        cy.get("#year option:selected").should("have.value", "1993");
        cy.get("#yearDeposits").should("contain", "open deposits").contains("a.btn", "View").click();
        cy.location("pathname").should("include", "/finance/deposit/search");
        cy.get(`tr[data-deposit-id="${depositId}"]`).should("exist");
        cy.get("tr[data-deposit-id]").should("have.length", 1);
    });
});
