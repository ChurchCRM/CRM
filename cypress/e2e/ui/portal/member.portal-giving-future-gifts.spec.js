/// <reference types="cypress" />

import { churchToday } from "../../../support/statement-period";

// In the Campbell family (1) Alice (901) is head of household and Darren (4) is another relative.
// Neither has a seeded gift this year. On December 31 "tomorrow" is already next year.
describe("Member Portal year picker and gifts dated after today", () => {
    const stamp = Date.now();
    const fund = { name: `Future Gift Spec ${stamp}` };
    const createdKeys = [];
    const saved = {};
    let today;
    let tomorrow;
    let year;

    const recordPayment = (giver, amount, date) =>
        cy
            .makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                {
                    type: "Payment",
                    iMethod: "CASH",
                    Date: date,
                    FundSplit: JSON.stringify([{ FundID: String(fund.id), Amount: amount, NonDeductible: 0, Comment: "" }]),
                    ...giver,
                },
                200,
            )
            .then(({ body }) => createdKeys.push(body.groupKey));
    const thisYearOption = () => cy.get(`#history-year option[value="${year}"]`);
    const visitThisYear = (personId) => {
        cy.clearCookies();
        cy.signInAsMember(personId);
        cy.visit(`/portal/giving?year=${year}`);
    };

    before(() => {
        ["bPortalShowGiving", "sGivingStatementMode"].forEach((name) =>
            cy.getSystemConfig(name).then((value) => {
                saved[name] = value;
            }),
        );
        cy.getSystemConfig("sTimeZone").then((timeZone) => {
            today = churchToday(timeZone);
            year = today.slice(0, 4);
            const next = new Date(`${today}T12:00:00Z`);
            next.setUTCDate(next.getUTCDate() + 1);
            tomorrow = next.toISOString().slice(0, 10);
        });
        cy.makePrivateAdminAPICall("POST", "/finance/api/funds", { name: fund.name }, 201).then(({ body }) => {
            fund.id = body.fund.id;
            recordPayment({ FamilyID: 1 }, 43, tomorrow);
            recordPayment({ PersonID: 4 }, 19, tomorrow);
        });
    });

    after(() => {
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
        cy.then(() => cy.makePrivateAdminAPICall("DELETE", `/finance/api/funds/${fund.id}`, null, [200, 404]));
        Object.entries(saved).forEach(([name, value]) => cy.restoreSystemConfig(name, value));
    });

    ["0", "1"].forEach((showGiving) => {
        it(`marks this year as without contributions for a household with only a later gift, Show giving ${showGiving === "1" ? "on" : "off"}`, () => {
            cy.setSystemConfig("bPortalShowGiving", showGiving);
            cy.setSystemConfig("sGivingStatementMode", "household");
            visitThisYear(901);
            thisYearOption().should("contain.text", "No contributions");
            if (showGiving === "1") {
                cy.get('[data-cy="no-gifts"]').should("be.visible");
            }
        });
    });

    it("marks this year as without contributions for a member whose own credited gift is later", () => {
        cy.setSystemConfig("bPortalShowGiving", "1");
        cy.setSystemConfig("sGivingStatementMode", "individual");
        visitThisYear(4);
        thisYearOption().should("contain.text", "No contributions");
        cy.get('[data-cy="no-gifts"]').should("be.visible");
    });

    it("counts gifts dated today", () => {
        recordPayment({ PersonID: 4 }, 17, today);
        cy.setSystemConfig("sGivingStatementMode", "individual");
        ["0", "1"].forEach((showGiving) => {
            cy.setSystemConfig("bPortalShowGiving", showGiving);
            visitThisYear(901);
            thisYearOption().should("not.contain.text", "No contributions");
        });
        visitThisYear(4);
        thisYearOption().should("not.contain.text", "No contributions");
        cy.get('[data-cy="giving-history"]').should("contain", "17.00").and("not.contain", "19.00");
    });
});
