// A negative payment (a refund or adjustment). The portal and statements show them, but PledgeWriter
// refuses an amount below 0.01, so a row like this only exists when written outside it.

const FILE = "cypress/support/refund-fixtures.js";

/** Turns the payment rows of `groupKey` into a refund of `amount` (a positive number). */
export const storeRefund = (groupKey, amount) =>
    cy.dbQuery("UPDATE pledge_plg SET plg_amount = ? WHERE plg_GroupKey = ? AND plg_PledgeOrPayment = 'Payment'", [-Math.abs(amount), groupKey], { fixture: FILE }).then((result) => {
        expect(result.error).to.be.null;
        expect(result.rows.affectedRows).to.eq(1);
    });
