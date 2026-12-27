/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";
import { flagAsProblem, flagFundRow } from "../../../support/problem-payment-fixtures";

// A member downloads their statements from the Member Portal (#13437). A payment flagged as a
// problem is on no statement, so the portal's statements total what staff send, and the gift
// list names it and totals the same. One flagged fund row flags the whole split payment.
const year = 2005;
const kept = "130.00";
const withProblem = "170.00";

before(() => cy.useChurchTimeZone());
after(() => cy.useHostTimeZone());

describe("Member downloads statements that leave a flagged payment off", () => {
    const run = `${Date.now()}`.slice(-6);
    const familyName = `PortalProblem${run}`;
    const email = `portal.problem.${run}@example.com`;
    const keys = [];
    let familyId;
    let depositId;
    let savedShowGiving;

    const addPayment = (fields) =>
        cy
            .makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                type: "Payment", iMethod: "CASH", FYID: 29, FamilyID: String(familyId), Date: `${year}-04-14`, DepositID: depositId,
                FundSplit: JSON.stringify([{ FundID: "1", Amount: fields.amount, NonDeductible: 0, Comment: "" }]),
                ...fields,
            }, 200)
            .then(({ body }) => {
                keys.push(body.groupKey);
                return body.groupKey;
            });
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
        cy.then(() => {
            addPayment({ amount: 130 });
            addPayment({ amount: 40, iMethod: "CHECK", iCheckNo: "5050" }).then((key) => flagAsProblem(key));
            addPayment({
                amount: 40, iMethod: "CHECK", iCheckNo: "5060",
                FundSplit: JSON.stringify([{ FundID: "1", Amount: 25, NonDeductible: 0, Comment: "" }, { FundID: "2", Amount: 15, NonDeductible: 0, Comment: "" }]),
            }).then((key) => flagFundRow(key, 1));
        });
    });
    after(() => {
        cy.then(() => keys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404])));
        cy.then(() => depositId && cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, [200, 404]));
        cy.then(() => familyId && cy.cleanupFamilies([familyId]));
        cy.restoreSystemConfig("bPortalShowGiving", savedShowGiving);
    });

    it("totals the household statement and the member's own statement without the flagged payment", () => {
        cy.clearCookies();
        cy.visit("/portal/login");
        cy.signInAsMember(email);

        statementText(`/portal/giving/statement?year=${year}`).then((text) => {
            expect(text).to.include(familyName).and.include(kept).and.not.include(withProblem).and.not.include("5050").and.not.include("5060").and.not.include("145.00");
        });
        statementText(`/portal/giving/${year}/statement`).then((text) => {
            expect(text).to.include(kept).and.not.include(withProblem).and.not.include("5050").and.not.include("5060").and.not.include("145.00");
        });
    });

    it("lists the flagged payment as not on a giving statement and leaves it out of the total", () => {
        cy.clearCookies();
        cy.visit("/portal/login");
        cy.signInAsMember(email);
        cy.visit(`/portal/giving?year=${year}`);

        cy.get('[data-cy="giving-history"] tbody tr').should("have.length", 4);
        cy.get('[data-cy="not-on-statement-row"]').should("have.length", 3);
        cy.contains('[data-cy="not-on-statement-row"]', "15.00").should("exist");
        cy.contains('[data-cy="not-on-statement-row"]', "40.00").within(() => {
            cy.get('[data-cy="not-on-statement"]').should("be.visible").and("have.text", "Not on a giving statement");
            cy.get('[data-cy="statement-elsewhere"]').should("not.exist");
            cy.get(".visually-hidden").should("contain.text", "not counted in the total");
            cy.contains("40.00");
        });
        cy.get('[data-cy="fund-totals"] [data-field="total"]').should("contain.text", kept);
        cy.get('[data-cy="not-on-statement-note"]').should("be.visible");
    });
});
