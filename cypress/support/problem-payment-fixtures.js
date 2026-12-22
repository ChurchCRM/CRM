// A payment flagged as a problem (plg_Problem). Older tools and migrations set the flag; no route
// or screen in ChurchCRM writes it. The payment is deleted with its group key.

const FILE = "cypress/support/problem-payment-fixtures.js";

/** Flags every row of the payment with this group key as a problem. */
export const flagAsProblem = (groupKey) =>
    cy.dbQuery("UPDATE pledge_plg SET plg_Problem = 1 WHERE plg_GroupKey = ? AND plg_PledgeOrPayment = 'Payment'", [groupKey], { fixture: FILE }).then((result) => {
        expect(result.error, "flag the payment").to.be.null;
        expect(result.rows.affectedRows, `rows of payment ${groupKey}`).to.be.greaterThan(0);
    });
