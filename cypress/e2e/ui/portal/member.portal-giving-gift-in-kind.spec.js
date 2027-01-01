/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";
import { absoluteUrl, stripBasePath } from "../../../support/urls";

// Darren Campbell (4) gave money and a gift of property. My Giving lists the property with
// what was given and no value, outside the total, as the statement does (#14138).
describe("Member sees a gift of property in My Giving", () => {
    const year = 1994;
    const fund = { name: `In Kind Portal ${Date.now()}` };
    const createdKeys = [];
    let savedShowGiving;

    const record = (method, amount, comment) =>
        cy
            .makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                type: "Payment", iMethod: method, Date: `${year}-06-12`, PersonID: 4, FYID: 29,
                FundSplit: JSON.stringify([{ FundID: String(fund.id), Amount: amount, NonDeductible: 0, Comment: comment }]),
            }, 200)
            .then(({ body }) => createdKeys.push(body.groupKey));
    const rows = () => cy.get('[data-cy="giving-history"] tbody tr').filter(`:contains("${fund.name}")`);

    before(() => {
        cy.getSystemConfig("bPortalShowGiving").then((value) => {
            savedShowGiving = value;
        });
        cy.setSystemConfig("bPortalShowGiving", "1");
        cy.makePrivateAdminAPICall("POST", "/finance/api/funds", { name: fund.name }, 201).then(({ body }) => {
            fund.id = body.fund.id;
            record("CASH", 15, "");
            record("NONCASH", 250, "Garden tools");
        });
    });

    after(() => {
        cy.setupAdminSession();
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
        cy.then(() => cy.makePrivateAdminAPICall("DELETE", `/finance/api/funds/${fund.id}`, null, [200, 404]));
        cy.restoreSystemConfig("bPortalShowGiving", savedShowGiving);
    });

    it("lists what was given with no value, outside the total and on the statement", () => {
        cy.clearCookies();
        cy.visit("/portal/login");
        cy.signInAsMember(4);
        cy.visit(`/portal/giving?year=${year}`);

        rows().should("have.length", 2);
        cy.get('[data-cy="gift-in-kind-row"]').should("have.length", 1).within(() => {
            cy.get('[data-cy="gift-in-kind-description"]').should("have.text", "Garden tools");
            cy.get('td[data-label="Method"]').should("contain", "Gift in kind");
            cy.get('td[data-label="Amount"]').should("not.contain", "250");
        });
        cy.get('[data-cy="fund-totals"]').contains("div", fund.name).should("contain", "15.00").and("not.contain", "265");
        cy.get('[data-cy="gift-in-kind-note"]').should("be.visible").and("contain", "The church provided no goods or services in return.");

        cy.get('[data-cy="history-statement"]')
            .should("have.attr", "href")
            .then((href) => cy.request({ url: absoluteUrl(stripBasePath(href)), encoding: "binary" }))
            .then((response) => pdfText(response.body))
            .then((lines) => {
                const text = lines.join(" ").replace(/\s+/g, " ");
                expect(text).to.include("Gifts of property").and.include("Garden tools").and.include("15.00");
                expect(text).to.not.include("250.00").and.not.include("265.00");
            });
    });
});
