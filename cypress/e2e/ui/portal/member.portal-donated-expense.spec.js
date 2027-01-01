/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";
import { clearTestExpenses, personIdByEmail } from "../../../support/expense-fixtures";

// A member who keeps an expense as their donation sees it on My Giving and on the giving
// statement, after the totals, and no gift total moves (docs/design/expense-management.md §8).
const year = 2005;
const gift = "130.00";

before(() => cy.useChurchTimeZone());
after(() => cy.useHostTimeZone());

describe("Member sees a donated expense on My Giving and the giving statement", () => {
    const run = `${Date.now()}`.slice(-6);
    const familyName = `PortalDonated${run}`;
    const email = `portal.donated.${run}@example.com`;
    const marker = `Donated expense ${run}`;
    let familyId;
    let depositId;
    let groupKey;
    let savedShowGiving;

    const statementText = (url) => cy.request({ url, encoding: "binary" }).then((response) => pdfText(response.body)).then((lines) => lines.join(" "));

    before(() => {
        cy.getSystemConfig("bPortalShowGiving").then((value) => {
            savedShowGiving = value;
        });
        cy.setSystemConfig("bPortalShowGiving", "1");
        cy.makePrivateAdminAPICall("POST", "/api/families", {
            family: { name: familyName, address1: "14 Sample Lane", city: "Sample City", state: "MI", zip: "48000", country: "US" },
            members: [{ firstName: "Portal", lastName: familyName, roleId: 1, gender: 2, email }],
        }, 201).then(({ body }) => {
            familyId = body.family.id;
        });
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: familyName, depositDate: `${year}-04-14` }, 200).then(({ body }) => {
            depositId = body.Id;
        });
        cy.then(() =>
            cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                type: "Payment", iMethod: "CASH", FYID: 29, FamilyID: String(familyId), Date: `${year}-04-14`, DepositID: depositId,
                FundSplit: JSON.stringify([{ FundID: "1", Amount: 130, NonDeductible: 0, Comment: "" }]),
                amount: 130,
            }, 200).then(({ body }) => {
                groupKey = body.groupKey;
            }),
        );
    });

    after(() => {
        clearTestExpenses(marker);
        cy.then(() => groupKey && cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(groupKey)}`, null, [200, 404]));
        cy.then(() => depositId && cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, [200, 404]));
        cy.then(() => familyId && cy.cleanupFamilies([familyId]));
        cy.restoreSystemConfig("bPortalShowGiving", savedShowGiving);
    });

    it("lists it after the totals and leaves every gift total as it was", () => {
        cy.clearCookies();
        cy.visit("/portal/login");
        cy.signInAsMember(email);
        statementText(`/portal/giving/statement?year=${year}`).then((before) => {
            expect(before).not.to.include("Expenses you donated");

            personIdByEmail(email).then((personId) => {
                cy.makePrivateFinanceOnlyAPICall("POST", "/api/expenses", {
                    personId, date: `${year}-06-18`, amount: "33.21", categoryId: 1, description: marker, donate: "1",
                }, 201).then(({ body }) => {
                    expect(body.status).to.eq("finance_review");
                    cy.makePrivateFinanceOnlyAPICall("POST", `/api/expenses/${body.id}/actions`, { action: "approve", version: body.version, fundId: 1 }, 200)
                        .its("body.status").should("eq", "donated");
                    cy.makePrivateFinanceOnlyAPICall("GET", "/api/expenses?status=approved", null, 200).then((list) => {
                        expect(list.body.expenses.map((expense) => expense.id)).not.to.include(body.id);
                    });
                });
            });

            cy.clearCookies();
            cy.visit("/portal/login");
            cy.signInAsMember(email);
            cy.visit(`/portal/giving?year=${year}`);
            cy.get('[data-cy="donated-expenses"]').should("contain.text", "Expenses you donated").and("contain.text", marker);
            cy.get('[data-cy="fund-totals"] [data-field="total"]').should("contain.text", gift);

            statementText(`/portal/giving/statement?year=${year}`).then((after) => {
                expect(after).to.include("Expenses you donated").and.include(marker).and.include(gift);
                expect(after.indexOf("Expenses you donated")).to.be.greaterThan(after.indexOf("Total contributions"));
                const total = (text) => text.match(/Total contributions\s+(\S+)/)?.[1];
                expect(total(after)).to.eq(total(before));
            });
        });
    });
});
