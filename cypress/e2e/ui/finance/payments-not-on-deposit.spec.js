/// <reference types="cypress" />

import { flagAsProblem } from "../../../support/problem-payment-fixtures";

// Treasurer finds the payments that are on no deposit, from any year, and puts them on an open deposit (#14801).
const page = "/finance/payment/undeposited";

describe("Treasurer puts payments that are on no deposit onto a deposit", () => {
    const run = `${Date.now()}`.slice(-6);
    const familyName = `NoDeposit${run}`;
    const anonymousAmount = `17.${run.slice(-2)}`;
    const keys = {};
    let familyId;
    let depositId;

    const pay = (name, fields, funds) =>
        cy
            .makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                type: "Payment", iMethod: "CASH", FamilyID: String(familyId),
                FundSplit: JSON.stringify(funds.map(([fund, amount]) => ({ FundID: String(fund), Amount: amount, NonDeductible: 0, Comment: "" }))),
                ...fields,
            }, 200)
            .then(({ body }) => {
                keys[name] = body.groupKey;
            });
    const row = (name) => cy.get(`#undepositedPayments tr[data-group-key="${keys[name]}"]`);
    const search = (text) => cy.get("#undepositedPayments_wrapper input[type=search]").clear().type(text);

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/families", {
            family: { name: familyName, address1: "14 Sample Lane", city: "Sample City", state: "MI", zip: "48000", country: "US" },
            members: [{ firstName: "Pat", lastName: familyName, roleId: 1, gender: 2 }],
        }, 201).then(({ body }) => {
            familyId = body.family.id;
        });
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: familyName, depositDate: "2026-12-28" }, 200).then(({ body }) => {
            depositId = body.Id;
        });
        cy.then(() => {
            pay("oldYear", { Date: "2009-05-03", iMethod: "CHECK", iCheckNo: `9${run.slice(-3)}` }, [[1, 100]]);
            pay("split", { Date: "2026-11-09" }, [[1, 40], [2, 20]]);
            pay("flagged", { Date: "2026-11-23" }, [[1, 30]]);
            pay("anonymous", { Date: "2026-11-16", FamilyID: null }, [[1, Number(anonymousAmount)]]);
        });
        cy.then(() => flagAsProblem(keys.flagged));
    });
    beforeEach(() => cy.setupAdminSession());
    after(() => {
        cy.then(() => Object.values(keys).forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404])));
        cy.then(() => depositId && cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, [200, 404]));
        cy.then(() => familyId && cy.cleanupFamilies([familyId]));
    });

    it("lists every payment on no deposit from any year, once per payment, with the anonymous ones", () => {
        cy.visit(page);
        search(familyName);
        cy.get("#undepositedDeposit").should("have.value", "");
        row("oldYear").should("contain", "2009-05-03").and("contain", familyName).and("contain", "Check Payment #").and("contain", "100.00");
        row("split").should("have.length", 1).and("contain", "60.00")
            .find("[data-bs-toggle=tooltip]").should("contain", "2 funds").and("have.attr", "data-bs-original-title").and("include", "General Fund");
        row("flagged").find('[data-badge="problem"]').should("contain", "Problem");
        row("flagged").find(".row-select").should("exist");
        search(anonymousAmount);
        row("anonymous").should("contain", "Anonymous").and("contain", anonymousAmount);

        cy.visit(`${page}?from=2026-01-01`);
        search(familyName);
        row("split").should("exist");
        cy.get(`#undepositedPayments tr[data-group-key="${keys.oldYear}"]`).should("not.exist");
    });

    it("adds existing payments to the open deposit selected by the Deposit Editor", () => {
        cy.intercept("POST", `**/api/deposits/${depositId}/payments`).as("add");
        cy.visit(`/finance/deposit/${depositId}`);
        cy.get("#DepositSlipEditor").contains("a", "Add Existing Payments").click();
        cy.location("pathname").should("match", /\/finance\/payment\/undeposited$/);
        cy.get("#undepositedDeposit").should("have.value", String(depositId));

        cy.get("#undepositedFrom").type("2026-01-01");
        cy.get("#undepositedApply").click();
        cy.location("search").should("include", "from=2026-01-01");
        cy.get("#undepositedDeposit").should("have.value", String(depositId));
        cy.get("#undepositedFilters").contains("a", "Clear").click();
        cy.get("#undepositedFrom").should("have.value", "");

        search(familyName);
        cy.get("#undepositedBulk").should("not.be.visible");
        row("oldYear").find(".row-select").check();
        row("split").find(".row-select").check();
        cy.get("#undepositedAdd").should("be.enabled").and("contain", "Add Payments: 2");
        cy.get("#undepositedAdd").click();
        cy.get(".bootbox-confirm").should("contain", `deposit #${depositId} (2026-12-28, Bank)`).and("contain", "Payments: 2").and("contain", "160.00");
        cy.get(".bootbox-confirm .bootbox-accept").click();
        cy.wait("@add").its("response.statusCode").should("eq", 200);
        cy.get("#crm-toasts .toast").should("be.visible").and("contain", `Payments added to deposit #${depositId}: 2`);
        cy.get(`#undepositedPayments tr[data-group-key="${keys.oldYear}"]`).should("not.exist");
        cy.get(`#undepositedPayments tr[data-group-key="${keys.split}"]`).should("not.exist");

        cy.reload();
        search(familyName);
        row("flagged").should("exist");
        cy.get(`#undepositedPayments tr[data-group-key="${keys.oldYear}"]`).should("not.exist");
        cy.request(`/api/deposits/${depositId}/payments`).its("body").then((payments) => {
            expect(payments.map((payment) => payment.GroupKey)).to.have.members([keys.oldYear, keys.split]);
        });
    });

    it("opens the list from the Finance menu and from the Deposits page", () => {
        cy.visit("/finance/deposit/search");
        cy.get("#undepositedPaymentsNotice").should("contain", "not on any deposit").contains("a", "Review").click();
        cy.location("pathname").should("match", /\/finance\/payment\/undeposited$/);
        cy.get("#undepositedSummary").should("contain", "Payments:");
        cy.get('#sidebar-menu a[href$="/finance/payment/undeposited"]').should("contain", "Undeposited Payments");
    });
});
