const fixture = "cypress/support/demo-important-date-fixtures.js";

// Stage the receipt from an import that could resolve every owner except this one.
export const leaveDemoDatePending = (sampleKey) =>
    cy.dbQuery("SELECT cfg_value FROM config_cfg WHERE cfg_name = ?", ["sDemoImportantDatesState"], { fixture })
        .then(({ rows, error }) => {
            expect(error).to.eq(null);
            const processed = JSON.parse(rows[0].cfg_value);
            expect(processed).to.include(sampleKey);

            return cy.dbQuery(
                "UPDATE config_cfg SET cfg_value = ? WHERE cfg_name = ?",
                [JSON.stringify(processed.filter((key) => key !== sampleKey)), "sDemoImportantDatesState"],
                { fixture },
            );
        })
        .then(({ error }) => expect(error).to.eq(null));
