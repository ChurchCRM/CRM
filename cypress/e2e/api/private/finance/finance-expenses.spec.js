import { assignExpenseHistoryActor, clearTestExpenses } from "../../../../support/expense-fixtures";
import { absoluteUrl } from "../../../../support/urls";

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

describe("Finance expense requests API", () => {
    const FINANCE_PERSON = 904;
    const selfApproval = "bExpenseAllowSelfApproval";
    const marker = `Expense request API ${Date.now()}`;
    const payTo = `Mail to the Example family ${Date.now()}`;
    const requesterIds = [];
    let allowSelf;

    const request = (personId, extra = {}) =>
        cy.makePrivateFinanceOnlyAPICall("POST", base, {
            personId, date: "2026-06-18", amount: "41.17", categoryId: 1, fundId: 1, description: marker, payTo, ...extra,
        }, 201).its("body");
    const act = ({ id, version }, action, extra = {}, status = 200) =>
        cy.makePrivateFinanceOnlyAPICall("POST", `${base}/${id}/actions`, { action, version, ...extra }, status).its("body");
    const read = (id) => cy.makePrivateFinanceOnlyAPICall("GET", `${base}/${id}`, null, 200).its("body");
    const createRequester = () =>
        cy.makePrivateAdminAPICall("POST", "/api/persons", { person: { firstName: `Requester${Date.now()}`, lastName: "Example" } }, 201)
            .then(({ body }) => {
                requesterIds.push(body.person.id);
                return cy.wrap(body.person.id);
            });

    before(() => cy.getSystemConfig(selfApproval).then((value) => { allowSelf = value; }));

    after(() => {
        cy.restoreSystemConfig(selfApproval, allowSelf);
        clearTestExpenses(marker);
        cy.then(() => cy.cleanupPeople(requesterIds));
    });

    it("needs a person and what the request was for", () => {
        cy.makePrivateFinanceOnlyAPICall("POST", base, { personId: "", date: "2026-06-18", amount: "5", categoryId: 1 }, 400)
            .its("body.errors").should("have.all.keys", "personId", "description");
        cy.makePrivateFinanceOnlyAPICall("POST", base, { personId: 16777215, date: "2026-06-18", amount: "5", categoryId: 1, description: marker }, 400)
            .its("body.errors").should("have.all.keys", "personId");
    });

    it("approves, pays, undoes and corrects a request, with a reason and history at each step", () => {
        createRequester().then((personId) => request(personId)).then((created) => {
            expect(created).to.include({ status: "finance_review", version: 1, payTo, paidDate: null, method: null });
            act(created, "pay", { payment: { date: "2026-06-20", method: "CHECK" } }, 409);
            act(created, "guess", {}, 400);
            act(created, "return", {}, 400).its("errors").should("have.all.keys", "reason");
            act(created, "decline", {}, 400).its("errors").should("have.all.keys", "reason");

            const url = `${base}/${created.id}`;
            cy.makePrivateFinanceOnlyAPICall("PUT", url, { version: 1, categoryId: 2, fundId: 2, amount: "999.00" }, 200)
                .its("body").should("include", { status: "finance_review", version: 2, categoryId: 2, fundId: 2, amount: "41.17", payTo });
            act({ id: created.id, version: 1 }, "approve", { fundId: 1 }, 409)
                .its("message").should("eq", "This expense changed. Reload it and try again.");
            act({ id: created.id, version: 2 }, "return", { reason: "The receipt shows another amount" })
                .should("include", { status: "returned", version: 3 });
            cy.makePrivateFinanceOnlyAPICall("PUT", url, {
                version: 3, date: "2026-06-18", amount: "14.17", categoryId: 2, fundId: 2, description: marker, payTo,
            }, 200).its("body").should("include", { status: "finance_review", version: 4, amount: "14.17", personId: created.personId });
            act({ id: created.id, version: 4 }, "approve", { fundId: 1 })
                .should("include", { status: "approved", version: 5, fundId: 1 });
            act({ id: created.id, version: 5 }, "approve", { fundId: 1 }, 409);
            cy.makePrivateFinanceOnlyAPICall("PUT", url, { version: 5, amount: "1.00", categoryId: 2, fundId: 2 }, 409);
            act({ id: created.id, version: 5 }, "pay", {}, 400).its("errors").should("have.all.keys", "date", "method");

            const payment = { date: "2026-06-20", method: "CHECK", reference: "204" };
            act({ id: created.id, version: 5 }, "pay", { payment })
                .should("include", { status: "paid", version: 6, paidDate: "2026-06-20", method: "CHECK", reference: "204" });
            act({ id: created.id, version: 6 }, "unpay", {}, 400).its("errors").should("have.all.keys", "reason");
            act({ id: created.id, version: 6 }, "unpay", { reason: "Wrong check number" })
                .should("include", { status: "approved", version: 7, paidDate: null, method: null, reference: null });

            read(created.id).its("history").then((history) => {
                expect(history.map(({ action }) => action)).to.deep.equal([
                    "expense.submit", "expense.update", "expense.return", "expense.submit", "expense.approve", "expense.pay", "expense.unpay",
                ]);
                expect(history[2].after.reason).to.equal("The receipt shows another amount");
                expect(history[6].before.reference).to.equal("204");
                expect(JSON.stringify(history)).not.to.include(payTo);
            });
        });
    });

    it("changes a request's receipts only while it is sent back", () => {
        createRequester().then((personId) => request(personId)).then((created) => {
            const url = `${base}/${created.id}`;
            const file = [["store receipt.pdf", pdf]];
            upload("finance.only.api.key", created.id, file, 409).its("body.message").should("include", "Waiting for Finance");
            act(created, "return", { reason: "Please add the receipt" });
            upload("finance.only.api.key", created.id, file, 201).then(({ body }) => {
                const receiptUrl = `${url}/receipts/${body.receipts[0].id}`;
                cy.makePrivateFinanceOnlyAPICall("PUT", url, {
                    version: 2, date: "2026-06-18", amount: "41.17", categoryId: 1, fundId: 1, description: marker, payTo,
                }, 200);
                cy.makePrivateFinanceOnlyAPICall("DELETE", receiptUrl, null, 409);
                act({ id: created.id, version: 3 }, "approve");
                cy.makePrivateFinanceOnlyAPICall("DELETE", receiptUrl, null, 409);
                upload("finance.only.api.key", created.id, file, 409);
                act({ id: created.id, version: 4 }, "pay", { payment: { date: "2026-06-20", method: "CASH" } });
                upload("finance.only.api.key", created.id, file, 409);
                read(created.id).its("receipts").should("have.length", 1);
            });
        });
    });

    it("records one payment when two arrive at once", () => {
        cy.rememberTestEnv(["finance.only.api.key"]);
        createRequester().then((personId) => request(personId)).then((created) => act(created, "approve")).then((approved) => {
            cy.then(() => Promise.all(["301", "302"].map((reference) =>
                fetch(absoluteUrl(`${base}/${approved.id}/actions`), {
                    method: "POST",
                    credentials: "omit",
                    headers: { "x-api-key": Cypress.testEnv("finance.only.api.key"), "content-type": "application/json" },
                    body: JSON.stringify({ action: "pay", version: approved.version, payment: { date: "2026-06-20", method: "CHECK", reference } }),
                }).then((response) => response.status),
            ))).then((statuses) => expect(statuses.sort()).to.deep.equal([200, 409]));
            read(approved.id).its("history").then((history) => {
                expect(history.filter(({ action }) => action === "expense.pay")).to.have.length(1);
            });
        });
    });

    it("lets nobody decide their own request until the setting allows it, and says so in the history", () => {
        cy.setSystemConfig(selfApproval, "0");
        request(FINANCE_PERSON).then((created) => {
            act(created, "approve", {}, 409).its("message").should("contain", "your own request");
            act(created, "return", { reason: "Mine" }, 409);
            act(created, "decline", { reason: "Mine" }, 409);
            cy.setSystemConfig(selfApproval, "1");
            act(created, "approve").should("include", { status: "approved" });
            read(created.id).its("history").then((history) => {
                expect(history.at(-1).after.selfApproved).to.equal(true);
            });
        });
    });

    it("counts the requests to review and to pay in the Finance menu badge", () => {
        const waiting = () => cy.makePrivateFinanceOnlyAPICall("GET", "/api/header/badges", null, 200).its("body.expensesWaiting");
        cy.makePrivateNoFinanceAPICall("GET", "/api/header/badges", null, 200).its("body").should("have.property", "expensesWaiting", null);
        createRequester().then((personId) => waiting().then((before) => {
            request(personId).then((created) => {
                waiting().should("eq", before + 1);
                act(created, "approve").then((approved) => {
                    waiting().should("eq", before + 1);
                    act(approved, "pay", { payment: { date: "2026-06-20", method: "CASH" } });
                    waiting().should("eq", before);
                });
            });
        }));
    });

    it("keeps a requester whose request Finance entered, even after it is canceled", () => {
        createRequester().then((personId) => {
            request(personId).then((created) => act(created, "cancel", { reason: "Entered for the wrong person" }));
            cy.makePrivateAdminAPICall("DELETE", `/api/person/${personId}`, null, 403)
                .its("body.message").should("include", "financial history");
        });
    });

    it("moves a merged duplicate's requests to the kept person", () => {
        createRequester().then((winnerId) => createRequester().then((duplicateId) => {
            request(duplicateId).then((created) => {
                cy.makePrivateAdminAPICall("GET", `/admin/api/person-merge/preview?winner=${winnerId}&duplicate=${duplicateId}`, null, 200).then(({ body: plan }) => {
                    expect(plan.moves).to.deep.include({ label: "Expense requests", count: 1 });
                    cy.makePrivateAdminAPICall("POST", "/admin/api/person-merge", { winnerId, duplicateId, picks: {}, planHash: plan.planHash }, 200);
                });
                read(created.id).its("personId").should("eq", winnerId);
            });
            cy.makePrivateAdminAPICall("DELETE", `/api/person/${winnerId}`, null, 403);
        }));
    });
});
