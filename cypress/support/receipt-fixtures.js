// A gift with no fund: data from older releases that the receipt's fallback fund label is for,
// written directly because the payment routes require a fund. The gift is deleted with its group key.

const FILE = "cypress/support/receipt-fixtures.js";

/** Clears the fund of every row of the payment with this group key. */
export const clearPaymentFund = (groupKey) =>
    cy.dbQuery("UPDATE pledge_plg SET plg_fundID = NULL WHERE plg_GroupKey = ?", [groupKey], { fixture: FILE }).then((result) => {
        expect(result.error, "clear the payment's fund").to.be.null;
        expect(result.rows.affectedRows, `rows of payment ${groupKey}`).to.be.greaterThan(0);
    });
