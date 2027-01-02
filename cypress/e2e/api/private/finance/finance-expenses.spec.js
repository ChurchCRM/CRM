import { assignExpenseHistoryActor, clearTestExpenses } from "../../../../support/expense-fixtures";

const base = "/api/expenses";
const funds = "/finance/api/funds";
const reference = `Expense API ${Date.now()}`;
const fields = {
    payee: "=Example Utility",
    date: "2026-06-15",
    amount: "28.05",
    categoryId: 3,
    fundId: 1,
    description: "Utilities for June",
    method: "TRANSFER",
    reference,
};

// Text-only files, so the multipart body survives as a string.
const pdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n";

const upload = (keyName, id, files, expectedStatus) =>
    cy.readEnv(keyName).then((key) => {
        const boundary = "----ExpenseReceipt";
        const body = files.map(([name, contents]) =>
            `--${boundary}\r\nContent-Disposition: form-data; name="receipts[]"; filename="${name}"\r\nContent-Type: application/pdf\r\n\r\n${contents}\r\n`).join("");
        return cy.request({
            method: "POST",
            url: `${base}/${id}/receipts`,
            headers: { "x-api-key": key, "content-type": `multipart/form-data; boundary=${boundary}` },
            body: `${body}--${boundary}--\r\n`,
            failOnStatusCode: false,
            withCredentials: false,
        }).then((response) => {
            expect(response.status).to.equal(expectedStatus);
            return response;
        });
    });

describe("Finance expenses API", () => {
    let fundId;
    let deletionPersonId;

    after(() => {
        clearTestExpenses(reference);
        cy.then(() => {
            if (fundId) cy.makePrivateAdminAPICall("DELETE", `${funds}/${fundId}`, null, 200);
            if (deletionPersonId) cy.makePrivateAdminAPICall("DELETE", `/api/person/${deletionPersonId}`, null, 200);
        });
    });

    it("requires the Finance role for every route and authentication for the list", () => {
        cy.request({ url: base, headers: { Accept: "application/json" }, failOnStatusCode: false })
            .its("status").should("eq", 401);
        for (const [method, url] of [
            ["GET", base], ["POST", base], ["GET", `${base}/1`],
            ["PUT", `${base}/1`], ["POST", `${base}/1/actions`],
            ["POST", `${base}/1/receipts`], ["GET", `${base}/1/receipts/1`], ["DELETE", `${base}/1/receipts/1`],
        ]) {
            cy.makePrivateNoPermAPICall(method, url, method === "GET" ? null : fields, 403);
        }
    });

    it("returns field errors and identifies an unknown expense", () => {
        cy.makePrivateFinanceOnlyAPICall("POST", base, { ...fields, amount: "0", fundId: null }, 400)
            .its("body.errors").should("have.all.keys", "amount", "fundId");
        cy.makePrivateFinanceOnlyAPICall("POST", base, { ...fields, amount: "-1" }, 400)
            .its("body.errors").should("have.property", "amount");
        cy.makePrivateFinanceOnlyAPICall("POST", base, { ...fields, categoryId: 4000000000, fundId: 127 }, 400)
            .its("body.errors").should("have.all.keys", "categoryId", "fundId");
        cy.makePrivateFinanceOnlyAPICall("GET", `${base}/4000000000`, null, 404);
        cy.makePrivateFinanceOnlyAPICall("GET", `${base}?q=${encodeURIComponent(reference)}`, null, 200)
            .its("body").should("include", { total: "0.00" }).its("expenses").should("be.empty");
    });

    it("records, corrects and cancels a bill with a versioned history and a protected fund", () => {
        cy.makePrivateAdminAPICall("POST", funds, { name: `Expenses ${Date.now()}` }, 201).then(({ body }) => {
            fundId = body.fund.id;
            const bill = { ...fields, fundId };
            cy.makePrivateFinanceOnlyAPICall("POST", base, bill, 201).then(({ body: created }) => {
                const url = `${base}/${created.id}`;
                const matching = `${base}?from=${fields.date}&to=${fields.date}&categoryId=3&fundId=${fundId}&q=${encodeURIComponent(reference)}`;
                expect(created).to.include({ ...bill, version: 1, status: "paid", paidDate: fields.date });
                cy.makePrivateAdminAPICall("GET", url, null, 200).its("body.history").then(([entry]) => {
                    expect(entry.action).to.equal("expense.create");
                    expect(entry.actor.id).to.be.greaterThan(0);
                    expect(entry.actor.name).to.be.a("string").and.not.be.empty;
                });
                cy.makePrivateFinanceOnlyAPICall("GET", `${matching}&status=paid`, null, 200).its("body").then((list) => {
                    expect(list.expenses.map(({ id }) => id)).to.deep.equal([created.id]);
                    expect(list.total).to.equal("28.05");
                });
                for (const query of ["from=2026-06-16", "to=2026-06-14", "categoryId=1", "fundId=1", "status=cancelled"]) {
                    cy.makePrivateFinanceOnlyAPICall("GET", `${base}?${query}&q=${encodeURIComponent(reference)}`, null, 200)
                        .its("body.expenses").should("be.empty");
                }
                cy.makePrivateFinanceOnlyAPICall("GET", `${base}?q=NeverMatchesThisExpense`, null, 200)
                    .its("body.expenses").should("be.empty");
                cy.makePrivateAdminAPICall("PUT", url, { ...bill, amount: "29.42", version: 1 }, 200)
                    .its("body").should("include", { version: 2, amount: "29.42" });
                cy.makePrivateFinanceOnlyAPICall("PUT", url, { ...bill, version: 1 }, 409)
                    .its("body.message").should("eq", "This expense changed. Reload it and try again.");
                cy.makePrivateFinanceOnlyAPICall("POST", `${url}/actions`, { action: "cancel", version: 2 }, 400)
                    .its("body.errors").should("have.property", "reason");
                cy.makePrivateFinanceOnlyAPICall("POST", `${url}/actions`, { action: "cancel", version: 2, reason: "Duplicate entry" }, 200)
                    .its("body").should("include", { status: "cancelled", version: 3 });
                cy.makePrivateFinanceOnlyAPICall("GET", `${matching}&status=cancelled`, null, 200).its("body").then((list) => {
                    expect(list.expenses.map(({ id }) => id)).to.deep.equal([created.id]);
                    expect(list.total).to.equal("0.00");
                });
                cy.makePrivateFinanceOnlyAPICall("GET", url, null, 200).its("body.history").then(([record, edit, cancel]) => {
                    expect(edit.actor.id).not.to.equal(record.actor.id);
                    expect(edit.before.amount).to.equal("28.05");
                    expect(edit.after.amount).to.equal("29.42");
                    expect(cancel.after.reason).to.equal("Duplicate entry");
                });
                cy.makePrivateAdminAPICall("DELETE", `${funds}/${fundId}`, null, 409)
                    .its("body.message").should("include", "Expenses");

                cy.makePrivateAdminAPICall("POST", "/api/persons", {
                    person: { firstName: `Expense${Date.now()}`, lastName: "History" },
                }, 201).then(({ body: person }) => {
                    deletionPersonId = person.person.id;
                    assignExpenseHistoryActor(created.id, deletionPersonId);
                    cy.makePrivateAdminAPICall("DELETE", `/api/person/${deletionPersonId}`, null, 403)
                        .its("body.message").should("include", "financial history");
                });
            });
        });
    });

    it("adds, serves and removes receipts, typed by their bytes and never cached", () => {
        cy.makePrivateFinanceOnlyAPICall("POST", base, fields, 201).then(({ body: created }) => {
            const url = `${base}/${created.id}`;
            const noReceipt = `${base}?noReceipt=1&status=paid&q=${encodeURIComponent(reference)}`;
            const listed = () => cy.makePrivateFinanceOnlyAPICall("GET", noReceipt, null, 200)
                .then(({ body }) => body.expenses.map(({ id }) => id));
            listed().should("include", created.id);

            upload("finance.only.api.key", created.id, [["notes.pdf", "just text"]], 400)
                .its("body.message").should("include", "not a JPEG, PNG, WebP or PDF");
            upload("finance.only.api.key", created.id, [["big.pdf", pdf + "0".repeat(6 * 1024 * 1024)]], 400)
                .its("body.message").should("include", "larger than the limit of");
            upload("finance.only.api.key", created.id, Array(6).fill(["a.pdf", pdf]), 400)
                .its("body.message").should("include", "up to 5");
            upload("noperm.api.key", created.id, [["a.pdf", pdf]], 403)
                .its("headers.cache-control").should("include", "no-store");
            cy.makePrivateFinanceOnlyAPICall("GET", url, null, 200).its("body.receipts").should("be.empty");

            upload("finance.only.api.key", created.id, [["store receipt.pdf", pdf]], 201).then(({ body }) => {
                const [receipt] = body.receipts;
                expect(receipt).to.include({ name: "store receipt.pdf", type: "application/pdf", size: pdf.length });
                const receiptUrl = `${url}/receipts/${receipt.id}`;
                listed().should("not.include", created.id);

                cy.makePrivateFinanceOnlyAPICall("GET", receiptUrl, null, 200).then(({ headers, body: bytes }) => {
                    expect(bytes).to.equal(pdf);
                    expect(headers["content-type"]).to.include("application/pdf");
                    expect(headers["cache-control"]).to.equal("private, no-store");
                    expect(headers["x-content-type-options"]).to.equal("nosniff");
                    expect(headers["content-security-policy"]).to.include("sandbox");
                });
                cy.makePrivateNoPermAPICall("GET", receiptUrl, null, 403)
                    .its("headers.cache-control").should("include", "no-store");
                // Another expense's receipt is not reachable through this one.
                cy.makePrivateFinanceOnlyAPICall("GET", `${base}/4000000000/receipts/${receipt.id}`, null, 404);

                cy.makePrivateFinanceOnlyAPICall("DELETE", receiptUrl, null, 200);
                cy.makePrivateFinanceOnlyAPICall("GET", receiptUrl, null, 404);
                cy.makePrivateFinanceOnlyAPICall("GET", url, null, 200).its("body.history").then((history) => {
                    expect(history.map(({ action }) => action))
                        .to.deep.equal(["expense.create", "expense.receipt.add", "expense.receipt.remove"]);
                    expect(history[2].before.receipt).to.equal("store receipt.pdf");
                });
            });
        });
    });
});
