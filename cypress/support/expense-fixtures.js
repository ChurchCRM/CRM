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

export function clearTestBudget(fyid) {
    return expenseQuery("DELETE FROM expense_budget_ebud WHERE ebud_FYID = ?", [fyid]).then(() =>
        expenseQuery("DELETE FROM finance_audit_faud WHERE faud_EntityType = 'expense_budget' AND faud_EntityId = ?", [String(fyid)]),
    );
}

export function budgetHistoryActions(fyid) {
    return expenseQuery(
        "SELECT faud_Action AS action FROM finance_audit_faud WHERE faud_EntityType = 'expense_budget' AND faud_EntityId = ? ORDER BY faud_ID",
        [String(fyid)],
    ).then((rows) => rows.map((row) => row.action));
}
