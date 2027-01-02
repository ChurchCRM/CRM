const FIXTURE = "cypress/support/email-queue-fixtures.js";

export const expireEmailClaims = (batch, attempts) =>
    cy.dbQuery(
        "UPDATE email_log_eml SET eml_Status = 'sending', eml_Attempts = ?, eml_NextAttempt = '2000-01-01 00:00:00' WHERE eml_Batch = ? AND eml_Status = 'queued'",
        [attempts, batch],
        { fixture: FIXTURE },
    ).then((result) => {
        expect(result.error).to.equal(null);
    });
