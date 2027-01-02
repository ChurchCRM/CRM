/// <reference types="cypress" />

import { clearTestExpenses, setCategoryApprover } from "../../../../support/expense-fixtures";

// Members sign in by emailed code. Lena Black (100) and Amanda Black (99) are the two adults
// of family 20; Alice (901) is in another family.
const MEMBER = 100;
const SPOUSE = 99;
const OTHER_FAMILY = 901;
const API = "/api/portal/expenses";
const FINANCE = "/api/expenses";
const SETTING = "bPortalShowExpenses";
const marker = `Portal expense API ${Date.now()}`;
const payTo = `Check to Taylor St ${Date.now()}`;
const pdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n";
const fields = { date: "2026-06-18", amount: "41.17", categoryId: "1", description: marker, payTo };
const files = [["store receipt.pdf", pdf]];

const csrf = () => cy.request("/portal/profile/edit").then(({ body }) => body.match(/name="csrf_token"\s+value="([^"]+)"/i)[1]);

// Text-only files, so the multipart body survives as a string.
const send = (who, url, values, uploads, status, headers = {}) => {
    cy.useMemberSession(who);
    return csrf().then((token) => {
        const boundary = "----PortalExpense";
        const part = (name, contents) => `--${boundary}\r\nContent-Disposition: form-data; name="${name}"${contents}\r\n`;
        const body = [
            ...Object.entries(values).flatMap(([name, value]) => [value].flat().map((item) => part(name, `\r\n\r\n${item}`))),
            ...uploads.map(([name, contents]) => part("receipts[]", `; filename="${name}"\r\nContent-Type: application/pdf\r\n\r\n${contents}`)),
            `--${boundary}--\r\n`,
        ].join("");
        return cy
            .request({
                method: "POST", url, body, failOnStatusCode: false, followRedirect: false,
                headers: { "content-type": `multipart/form-data; boundary=${boundary}`, "X-CSRF-Token": token, ...headers },
            })
            .then((response) => {
                expect(response.status, `POST ${url}`).to.eq(status);
                return response.body;
            });
    });
};
const cancel = (who, { id, version }, status) => {
    cy.useMemberSession(who);
    return csrf().then((token) =>
        cy.request({ method: "POST", url: `${API}/${id}/cancel`, body: { version }, headers: { "X-CSRF-Token": token }, failOnStatusCode: false })
            .then((response) => {
                expect(response.status, `cancel ${id}`).to.eq(status);
                return response.body;
            }),
    );
};
const read = (who, url, status = 200) => cy.makeMemberAPICall(who, "GET", url, null, status);
const act = ({ id, version }, action, extra = {}, status = 200) =>
    cy.makePrivateFinanceOnlyAPICall("POST", `${FINANCE}/${id}/actions`, { action, version, ...extra }, status).its("body");
const submit = (extra = {}) => send(MEMBER, API, { ...fields, ...extra }, files, 201);

describe("Member Portal expenses API", () => {
    let saved;
    let savedFinance;

    before(() => {
        cy.getSystemConfig(SETTING).then((value) => { saved = value; });
        cy.getSystemConfig("bEnabledFinance").then((value) => { savedFinance = value; });
        cy.setSystemConfig(SETTING, "1");
    });

    after(() => {
        cy.restoreSystemConfig("bEnabledFinance", savedFinance);
        cy.restoreSystemConfig(SETTING, saved);
        clearTestExpenses(marker);
    });

    it("answers 404 while My Expenses or Finance is off", () => {
        for (const name of [SETTING, "bEnabledFinance"]) {
            cy.setSystemConfig(name, "0");
            for (const url of [API, `${API}/1`, `${API}/1/receipts/1`, "/portal/expenses", "/portal/expenses/new"]) {
                read(MEMBER, url, 404);
            }
            send(MEMBER, API, fields, files, 404);
            cy.setSystemConfig(name, "1");
        }
    });

    it("refuses API keys, visitors and a write without the CSRF token", () => {
        cy.makePrivateAdminAPICall("GET", API, null, 403);
        cy.makePrivateAdminAPICall("POST", API, fields, 403);
        send(MEMBER, API, fields, files, 403, { "X-CSRF-Token": "wrong" });
        cy.clearCookies();
        cy.request({ url: API, headers: { Accept: "application/json" }, failOnStatusCode: false }).its("status").should("be.oneOf", [401, 403]);
    });

    it("requires a receipt and the facts, and stores nothing when one is refused", () => {
        send(MEMBER, API, fields, [], 400).its("errors").should("have.all.keys", "receipts");
        send(MEMBER, API, fields, [["receipt.pdf", "plain text"]], 400).its("errors").should("have.all.keys", "receipts");
        send(MEMBER, API, { payTo: "x".repeat(256) }, files, 400)
            .its("errors").should("have.all.keys", "date", "amount", "categoryId", "description", "payTo");
        read(MEMBER, API).its("body.expenses").then((list) => {
            expect(list.filter(({ description }) => description === marker)).to.have.length(0);
        });
    });

    it("sends the member's own request to Finance, whoever and whatever fund the body names", () => {
        submit({ personId: OTHER_FAMILY, fundId: "2", status: "approved" }).then((created) => {
            expect(created).to.include({ status: "finance_review", version: 1, amount: "41.17", payTo, canChange: false, canCancel: true });
            expect(created).to.not.have.any.keys("fundId", "fund", "reference", "personId");
            expect(created.receipts).to.have.length(1);
            cy.makePrivateFinanceOnlyAPICall("GET", `${FINANCE}?status=finance_review`, null, 200).its("body.expenses").then((waiting) => {
                const row = waiting.find(({ id }) => id === created.id);
                expect(row).to.include({ personId: MEMBER, payTo });
            });
            cy.makePrivateFinanceOnlyAPICall("GET", `${FINANCE}/${created.id}`, null, 200).its("body.fundId").should("not.eq", 2);
        });
    });

    it("hides a request and its receipt from everyone else, a spouse included", () => {
        submit().then((created) => {
            const url = `${API}/${created.id}`;
            const receipt = `${url}/receipts/${created.receipts[0].id}`;
            read(MEMBER, receipt).then(({ headers, body }) => {
                expect(body).to.eq(pdf);
                expect(headers["cache-control"]).to.eq("private, no-store");
                expect(headers["x-content-type-options"]).to.eq("nosniff");
                expect(headers["content-security-policy"]).to.include("sandbox");
                expect(headers["content-disposition"]).to.include("attachment");
            });
            act(created, "return", { reason: "Please check the amount" }).then((returned) => {
                for (const who of [SPOUSE, OTHER_FAMILY]) {
                    for (const hidden of [url, receipt, `/portal/expenses/${created.id}`, `/portal/expenses/${created.id}/edit`]) {
                        read(who, hidden, 404);
                    }
                    read(who, API).its("body.expenses").then((list) => expect(list.map(({ id }) => id)).to.not.include(created.id));
                    cy.request("/portal/expenses/new").its("body").should("not.contain", payTo);
                    // The current version, so ownership alone is what refuses them.
                    send(who, `${url}/resubmit`, { ...fields, version: returned.version }, files, 404);
                    cancel(who, returned, 404);
                }
            });
            read(MEMBER, url).its("body").should("include", { status: "returned", amount: "41.17" });

            // The member's own request does not open another request's receipt.
            submit().then((second) => {
                read(MEMBER, `${API}/${second.id}/receipts/${created.receipts[0].id}`, 404);
                act(second, "return", { reason: "Wrong receipt" }).then(({ version }) => {
                    send(MEMBER, `${API}/${second.id}/resubmit`, { ...fields, version, "removeReceipts[]": created.receipts[0].id }, files, 404);
                });
            });
            read(MEMBER, receipt);
        });
    });

    it("lets the member change only a request that was sent back, and keeps one receipt on it", () => {
        submit().then((created) => {
            const resubmit = `${API}/${created.id}/resubmit`;
            const [receipt] = created.receipts;
            send(MEMBER, resubmit, { ...fields, version: 1 }, [], 409);
            act(created, "return", { reason: "The receipt shows another amount" });
            read(MEMBER, `${API}/${created.id}`).its("body").should("include", {
                status: "returned", reason: "The receipt shows another amount", canChange: true,
            });
            send(MEMBER, resubmit, { ...fields, version: 1 }, [], 409);
            send(MEMBER, resubmit, { ...fields, version: 2, "removeReceipts[]": receipt.id }, [], 400).its("errors").should("have.all.keys", "receipts");
            read(MEMBER, `${API}/${created.id}`).its("body").then(({ version, receipts }) => {
                expect(version).to.eq(2);
                expect(receipts).to.have.length(1);
            });
            send(MEMBER, resubmit, { ...fields, version: 2, amount: "14.17", "removeReceipts[]": receipt.id }, [["right one.pdf", pdf]], 200).then((sent) => {
                expect(sent).to.include({ status: "finance_review", amount: "14.17", reason: null, canChange: false });
                expect(sent.receipts.map(({ name }) => name)).to.deep.eq(["right one.pdf"]);
                act(sent, "approve", { fundId: 1 });
                send(MEMBER, resubmit, { ...fields, version: sent.version + 1 }, files, 409);
            });
        });
    });

    it("shows the payment, and lets the member cancel until then", () => {
        submit().then((created) => {
            act(created, "approve", { fundId: 1 }).then((approved) => {
                read(MEMBER, `${API}/${created.id}`).its("body").should("include", { statusLabel: "Approved, payment on its way", canCancel: true });
                act(approved, "pay", { payment: { date: "2026-06-20", method: "CHECK", reference: "Check 204" } }).then((paid) => {
                    cancel(MEMBER, paid, 409);
                });
            });
            read(MEMBER, `${API}/${created.id}`).then(({ body }) => {
                expect(body).to.include({ status: "paid", paidDate: "2026-06-20", method: "Check", canCancel: false });
                expect(JSON.stringify(body)).to.not.include("Check 204");
            });
        });
        submit().then((created) => {
            cancel(MEMBER, { id: created.id, version: 99 }, 409);
            cancel(MEMBER, created, 200).should("include", { status: "cancelled", canChange: false, canCancel: false });
            cancel(MEMBER, { id: created.id, version: 2 }, 409);
            act({ id: created.id, version: 2 }, "approve", { fundId: 1 }, 409);
        });
    });
});

describe("Member Portal expenses: the person responsible for an area approves first", () => {
    const APPROVER = 3;
    const CATEGORY = 1;
    const marker = `Area approval API ${Date.now()}`;
    const payTo = `Pay ${Date.now()} by check`;
    const area = { ...fields, description: marker, payTo };
    let saved;
    let savedFinance;

    const asMember = (who, method, url, body, status) => {
        cy.useMemberSession(who);
        return csrf().then((token) =>
            cy.request({ method, url, body, failOnStatusCode: false, headers: { "X-CSRF-Token": token } }).then((response) => {
                expect(response.status, `${method} ${url}`).to.be.oneOf([status].flat());
                return response;
            }),
        );
    };
    const decide = (who, { id, version }, decision, status = 200, reason = "Because") =>
        asMember(who, "POST", `${API}/${id}/decision`, { decision, version, reason }, status);
    const sendArea = (who = MEMBER) => send(who, API, area, files, 201);

    before(() => {
        cy.getSystemConfig(SETTING).then((value) => { saved = value; });
        cy.getSystemConfig("bEnabledFinance").then((value) => { savedFinance = value; });
        cy.setSystemConfig(SETTING, "1");
        setCategoryApprover(CATEGORY, APPROVER);
    });

    after(() => {
        setCategoryApprover(CATEGORY, null);
        cy.restoreSystemConfig("bEnabledFinance", savedFinance);
        cy.restoreSystemConfig(SETTING, saved);
        clearTestExpenses(marker);
    });

    it("waits for the approver, who sees the facts and the receipt but never the payment details", () => {
        sendArea().then((created) => {
            expect(created).to.include({ status: "area_review", statusLabel: "Waiting for Ministry Supplies approval", canCancel: true });
            read(APPROVER, `${API}/approvals`).its("body.expenses").then((list) => {
                const row = list.find(({ id }) => id === created.id);
                expect(row).to.include({ requester: "Lena Black", amount: "41.17", date: "2026-06-18", category: "Ministry Supplies", description: marker });
                expect(row.receipts).to.have.length(1);
                expect(JSON.stringify(row)).to.not.include(payTo);
                expect(row).to.not.have.any.keys("payTo", "personId", "fundId");
                read(APPROVER, `${API}/${created.id}/receipts/${row.receipts[0].id}`).its("body").should("eq", pdf);
            });
            cy.makePrivateFinanceOnlyAPICall("GET", `${FINANCE}?status=finance_review`, null, 200).its("body.expenses")
                .then((waiting) => expect(waiting.map(({ id }) => id)).to.not.include(created.id));

            decide(APPROVER, created, "approve").its("body").should("include", { id: created.id });
            read(MEMBER, `${API}/${created.id}`).its("body").then((now) => {
                expect(now).to.include({ status: "finance_review", version: created.version + 1 });
                expect(now.history.map(({ label }) => label)).to.include("Request approved, now with Finance");
            });
            // It left the approver's view: the list, the decision and the receipt.
            read(APPROVER, `${API}/approvals`).its("body.expenses").then((list) => expect(list.map(({ id }) => id)).to.not.include(created.id));
            decide(APPROVER, { id: created.id, version: created.version + 1 }, "decline", 404);
            read(APPROVER, `${API}/${created.id}/receipts/${created.receipts[0].id}`, 404);
        });
    });

    it("needs a reason to send back or decline, and tells the requester", () => {
        sendArea().then((created) => {
            decide(APPROVER, created, "return", 400, "").its("body.errors").should("have.all.keys", "reason");
            decide(APPROVER, created, "bogus", 400);
            decide(APPROVER, { ...created, version: 99 }, "return", 409);
            decide(APPROVER, created, "return", 200, "Add the second page");
            read(MEMBER, `${API}/${created.id}`).its("body").should("include", { status: "returned", reason: "Add the second page" });
        });
        sendArea().then((created) => {
            decide(APPROVER, created, "decline", 200, "Not in the budget");
            read(MEMBER, `${API}/${created.id}`).its("body").should("include", { status: "declined", reason: "Not in the budget" });
        });
    });

    it("keeps everyone else out: members who approve nothing, the requester, and other approvers", () => {
        sendArea().then((created) => {
            for (const who of [SPOUSE, OTHER_FAMILY, MEMBER]) {
                read(who, `${API}/approvals`, 403);
                decide(who, created, "approve", 403);
            }
            read(SPOUSE, `${API}/${created.id}/receipts/${created.receipts[0].id}`, 404);
            read(APPROVER, `${API}/${created.id}`, 404);
            cy.makePrivateAdminAPICall("GET", `${API}/approvals`, null, 403);
            // Another category's approver does not see it.
            setCategoryApprover(2, SPOUSE);
            read(SPOUSE, `${API}/approvals`).its("body.expenses").then((list) => expect(list.map(({ id }) => id)).to.not.include(created.id));
            decide(SPOUSE, created, "approve", 404);
            setCategoryApprover(2, null);
            decide(APPROVER, created, "approve");
        });
    });

    it("sends an approver's own request, and one in a category without an approver, straight to Finance", () => {
        sendArea(APPROVER).its("status").should("eq", "finance_review");
        setCategoryApprover(CATEGORY, null);
        sendArea().its("status").should("eq", "finance_review");
        setCategoryApprover(CATEGORY, APPROVER);
    });

    it("moves waiting requests to a new approver, and the old one gets a 404", () => {
        sendArea().then((created) => {
            setCategoryApprover(CATEGORY, SPOUSE);
            read(SPOUSE, `${API}/approvals`).its("body.expenses").then((list) => expect(list.map(({ id }) => id)).to.include(created.id));
            read(APPROVER, `${API}/approvals`, [200, 403]).its("body").then((body) => {
                expect(JSON.stringify(body)).to.not.include(`"id":${created.id},`);
            });
            decide(APPROVER, created, "approve", [403, 404]);
            decide(SPOUSE, created, "approve");
            setCategoryApprover(CATEGORY, APPROVER);
        });
    });

    it("lets Finance decide a waiting request, and the history says who did", () => {
        sendArea().then((created) => {
            act(created, "approve", { fundId: 1 }).then((approved) => expect(approved.status).to.eq("approved"));
            cy.makePrivateFinanceOnlyAPICall("GET", `${FINANCE}/${created.id}`, null, 200).its("body.history").then((history) => {
                expect(history.find(({ action }) => action === "expense.approve").after).to.include({ inPlaceOfApprover: true });
            });
        });
    });

    it("gives an approver no Finance page", () => {
        cy.useMemberSession(APPROVER);
        for (const page of ["/finance/", "/finance/expenses", "/finance/deposits", "/finance/reports"]) {
            cy.request({ url: page, failOnStatusCode: false, followRedirect: false }).its("status").should("not.eq", 200);
        }
        cy.request({ url: "/api/expenses", failOnStatusCode: false, headers: { Accept: "application/json" } }).its("status").should("be.oneOf", [401, 403]);
    });
});
