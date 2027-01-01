const fixture = { fixture: "cypress/support/expense-fixtures.js" };

function expenseQuery(sql, params) {
    return cy.dbQuery(sql, params, fixture).then(({ error, rows }) => {
        expect(error, "expense fixture query").to.be.null;
        return rows;
    });
}

/** Requests carry their marker in the description: they have no reference until they are paid. */
export function clearTestExpenses(reference, categoryName = null) {
    return expenseQuery(
        "DELETE audit FROM finance_audit_faud audit JOIN expense_exp expense ON audit.faud_EntityId = CAST(expense.exp_ID AS CHAR) WHERE audit.faud_EntityType = 'expense' AND ? IN (expense.exp_Reference, expense.exp_Description)",
        [reference],
    )
        .then(() => expenseQuery("DELETE FROM expense_exp WHERE ? IN (exp_Reference, exp_Description)", [reference]))
        .then(() => categoryName === null ? null : expenseQuery("DELETE FROM expense_category_ecat WHERE ecat_Name = ?", [categoryName]));
}

export function assignExpenseHistoryActor(expenseId, personId) {
    return expenseQuery(
        "UPDATE finance_audit_faud SET faud_ActorPerId = ? WHERE faud_EntityType = 'expense' AND faud_EntityId = ? AND faud_Action = 'expense.create'",
        [personId, String(expenseId)],
    ).its("affectedRows").should("eq", 1);
}

export function personIdByEmail(email) {
    return expenseQuery("SELECT per_ID FROM person_per WHERE per_Email = ?", [email]).then((rows) => Number(rows[0].per_ID));
}

/** Names the person responsible for a category, or nobody with null. */
export function setCategoryApprover(categoryId, personId) {
    return expenseQuery("UPDATE expense_category_ecat SET ecat_Approver_per_ID = ? WHERE ecat_ID = ?", [personId, categoryId]).its("affectedRows").should("be.at.least", 0);
}
