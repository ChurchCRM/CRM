const fixture = { fixture: "cypress/support/expense-fixtures.js" };

function expenseQuery(sql, params) {
    return cy.dbQuery(sql, params, fixture).then(({ error, rows }) => {
        expect(error, "expense fixture query").to.be.null;
        return rows;
    });
}

export function clearTestExpenses(reference, categoryName = null) {
    return expenseQuery(
        "DELETE audit FROM finance_audit_faud audit JOIN expense_exp expense ON audit.faud_EntityId = CAST(expense.exp_ID AS CHAR) WHERE audit.faud_EntityType = 'expense' AND expense.exp_Reference = ?",
        [reference],
    )
        .then(() => expenseQuery("DELETE FROM expense_exp WHERE exp_Reference = ?", [reference]))
        .then(() => categoryName === null ? null : expenseQuery("DELETE FROM expense_category_ecat WHERE ecat_Name = ?", [categoryName]));
}

export function assignExpenseHistoryActor(expenseId, personId) {
    return expenseQuery(
        "UPDATE finance_audit_faud SET faud_ActorPerId = ? WHERE faud_EntityType = 'expense' AND faud_EntityId = ? AND faud_Action = 'expense.create'",
        [personId, String(expenseId)],
    ).its("affectedRows").should("eq", 1);
}
