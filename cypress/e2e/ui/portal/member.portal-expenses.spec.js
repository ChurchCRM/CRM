/// <reference types="cypress" />

import { clearTestExpenses, setCategoryApprover } from "../../../support/expense-fixtures";

// Lena Black (100) signs in by emailed code; Finance answers through the staff API.
describe("Member asks to be paid back in the Member Portal", () => {
    const MEMBER = 100;
    const SETTING = "bPortalShowExpenses";
    const marker = `Portal expense UI ${Date.now()}`;
    const payTo = `Check by mail ${Date.now()}`;
    let saved;

    const receipt = (fileName) => ({ contents: Cypress.Buffer.from("%PDF-1.4\n%%EOF\n"), fileName, mimeType: "application/pdf" });
    const openMenu = () => cy.get("#portal-nav");
    const requestId = () => cy.location("pathname").should("match", /\/portal\/expenses\/\d+$/).then((path) => Number(path.split("/").pop()));
    const finance = (id, action, extra = {}) =>
        cy.makePrivateFinanceOnlyAPICall("GET", `/api/expenses/${id}`, null, 200).then(({ body }) =>
            cy.makePrivateFinanceOnlyAPICall("POST", `/api/expenses/${id}/actions`, { action, version: body.version, ...extra }, 200),
        );
    const fill = () => {
        cy.get("#expense-amount").type("33.21");
        cy.get("#expense-date").type("2026-06-18");
        cy.get("#expense-category").select("Food and Hospitality");
        cy.get("#expense-description").type(marker);
        cy.get("#expense-pay-to").clear().type(payTo);
    };
    const noSidewaysScroll = () =>
        cy.document().should((doc) => expect(doc.documentElement.scrollWidth).to.be.at.most(doc.documentElement.clientWidth));

    before(() => {
        cy.getSystemConfig(SETTING).then((value) => { saved = value; });
        cy.setSystemConfig(SETTING, "1");
    });

    after(() => {
        cy.restoreSystemConfig(SETTING, saved);
        clearTestExpenses(marker);
    });

    it("sends a receipt from a phone, changes it when sent back, and sees the payment", () => {
        cy.viewport(390, 844);
        cy.useMemberSession(MEMBER);
        cy.visit("/portal/expenses");
        openMenu().find('a[href$="/portal/expenses"]').should("have.class", "is-active");
        cy.get("#portal-expense-new").click();
        cy.get("#portal-expense-form label").each(($label) => {
            const control = $label.attr("for");
            if (control) cy.get(`#${control}`).should("exist");
        });
        noSidewaysScroll();
        fill();

        // The server refuses a request without a usable receipt, and what was typed stays.
        cy.get("#expense-receipt-files").invoke("prop", "required", false);
        cy.contains("button", "Send Request").click();
        cy.get("#expense-receipts-problem").should("contain.text", "Add a photo or PDF of the receipt.");
        cy.focused().should("have.id", "expense-receipt-files").and("have.attr", "aria-invalid", "true");
        cy.get("#expense-description").should("have.value", marker);
        cy.get("#expense-amount").should("have.value", "33.21");

        cy.get("#expense-receipt-files").selectFile(receipt("groceries.pdf"));
        cy.contains("button", "Send Request").click();
        cy.get("#portal-expense").should("contain.text", "Waiting for Finance").and("contain.text", payTo);
        cy.get("#portal-expense-receipts").should("contain.text", "groceries.pdf");
        cy.get("#portal-expense-change").should("not.exist");
        noSidewaysScroll();

        requestId().then((id) => {
            finance(id, "return", { reason: "Please add the second page" });
            cy.visit("/portal/expenses");
            cy.get(`[data-expense-id="${id}"]`)
                .should("contain.text", "Needs your changes")
                .and("contain.text", "Please add the second page")
                .contains("a", "Change and Send Again").click();
            cy.get("#portal-expense-reason").should("contain.text", "Please add the second page");
            cy.get("#expense-amount").should("have.value", "33.21").clear().type("35.00");
            cy.get("#expense-receipt-files").selectFile(receipt("second page.pdf"));
            cy.contains("button", "Send Again").click();
            cy.get("#portal-expense").should("contain.text", "Waiting for Finance").and("contain.text", "35.00");
            cy.get("#portal-expense-receipts").should("contain.text", "groceries.pdf").and("contain.text", "second page.pdf");

            finance(id, "approve", { fundId: 1 });
            cy.reload();
            cy.get("#portal-expense").should("contain.text", "Approved, payment on its way");
            finance(id, "pay", { payment: { date: "2026-06-20", method: "CHECK" } });
            cy.reload();
            cy.get('[data-expense-status="paid"]').should("contain.text", "Check").and("contain.text", "2026");
            cy.get("#portal-expense-cancel").should("not.exist");
            cy.get("#portal-expense-history").should("contain.text", "Request sent back").and("contain.text", "Payment recorded");
        });
    });

    it("starts with the last way to be paid, and cancels after asking", () => {
        cy.useMemberSession(MEMBER);
        cy.visit("/portal/expenses/new");
        cy.get("#expense-pay-to").should("have.value", payTo);
        fill();
        cy.get("#expense-receipt-files").selectFile(receipt("groceries.pdf"));
        cy.contains("button", "Send Request").click();
        cy.get("#portal-expense-cancel").click();
        cy.get("#portal-expense-keep").click();
        cy.get("#portal-expense-cancel-dialog").should("not.be.visible");
        cy.get("#portal-expense-cancel").click();
        cy.get("#portal-expense-cancel-dialog").contains("button", "Cancel Request").click();
        cy.get("#portal-expense").should("contain.text", "Canceled");
        cy.get("#portal-expense-cancel, #portal-expense-change").should("not.exist");
    });

    it("shows why a request was declined", () => {
        cy.useMemberSession(MEMBER);
        cy.visit("/portal/expenses/new");
        fill();
        cy.get("#expense-receipt-files").selectFile(receipt("groceries.pdf"));
        cy.contains("button", "Send Request").click();
        requestId().then((id) => {
            finance(id, "decline", { reason: "This was already paid" });
            cy.reload();
            cy.get("#portal-expense").should("contain.text", "Declined").and("contain.text", "This was already paid");
        });
    });

    it("keeps a request as a donation, which Finance records as donated and never queues for payment", () => {
        cy.useMemberSession(MEMBER);
        cy.visit("/portal/expenses/new");
        cy.get("#expense-pay-to-field").should("be.visible");
        fill();
        cy.get("#expense-donate-yes").check();
        cy.get("#expense-pay-to-field").should("not.be.visible");
        cy.get("#expense-receipt-files").selectFile(receipt("groceries.pdf"));
        cy.contains("button", "Send Request").click();
        cy.get("#portal-expense").should("contain.text", "Kept as your donation").and("not.contain.text", payTo);
        requestId().then((id) => {
            finance(id, "approve", { fundId: 1 });
            cy.reload();
            cy.get('[data-expense-status="donated"]').should("contain.text", "Donated");
            cy.get("#portal-expense-cancel, #portal-expense-change").should("not.exist");
            cy.makePrivateFinanceOnlyAPICall("GET", "/api/expenses?status=approved", null, 200).then(({ body }) => {
                expect(body.expenses.map((expense) => expense.id)).not.to.include(id);
            });
            cy.makePrivateFinanceOnlyAPICall("GET", `/api/expenses/${id}`, null, 200).then(({ body }) => {
                expect(body.status).to.eq("donated");
                expect(body.donate).to.eq(true);
            });
        });
    });

    it("has no menu entry while the setting is off", () => {
        cy.setSystemConfig(SETTING, "0");
        cy.useMemberSession(MEMBER);
        cy.visit("/portal/");
        openMenu().find('a[href$="/portal/expenses"]').should("not.exist");
        cy.setSystemConfig(SETTING, "1");
    });

    it("lets the person responsible for Food and Hospitality approve a request on a phone", () => {
        const APPROVER = 3;
        // Food and Hospitality is the second category.
        setCategoryApprover(2, APPROVER);
        cy.viewport(390, 844);
        cy.useMemberSession(MEMBER);
        cy.visit("/portal/expenses/new");
        fill();
        cy.get("#expense-receipt-files").selectFile(receipt("groceries.pdf"));
        cy.contains("button", "Send Request").click();
        cy.get("#portal-expense").should("contain.text", "Waiting for Food and Hospitality approval");
        requestId().then((id) => {
            cy.useMemberSession(APPROVER);
            cy.visit("/portal/expenses/approvals");
            openMenu().find('a[href$="/portal/expenses"]').should("have.class", "is-active");
            cy.get('[data-cy="expenses-approve-tab"]').should("have.attr", "aria-current", "page");
            noSidewaysScroll();
            cy.get(`[data-expense-id="${id}"]`)
                .should("contain.text", "Lena Black").and("contain.text", "33.21").and("contain.text", "Food and Hospitality")
                .and("contain.text", marker).and("contain.text", "groceries.pdf")
                .and("not.contain.text", payTo);

            // A reason is needed to send back, and the dialog stays until it is given.
            cy.get(`[data-expense-id="${id}"] [data-decision="return"]`).click();
            cy.get("#portal-decision-dialog").should("be.visible");
            cy.get("#portal-decision-submit").click();
            cy.get("#portal-decision-dialog").should("be.visible");
            cy.get("#portal-decision-reason").type("Add the second page");
            cy.get("#portal-decision-submit").click();
            cy.get(`[data-expense-id="${id}"]`).should("not.exist");

            cy.useMemberSession(MEMBER);
            cy.visit(`/portal/expenses/${id}`);
            cy.get("#portal-expense").should("contain.text", "Needs your changes").and("contain.text", "Add the second page");
        });
        setCategoryApprover(2, null);
    });

    it("sends an approved request to Finance", () => {
        const APPROVER = 3;
        setCategoryApprover(2, APPROVER);
        cy.useMemberSession(MEMBER);
        cy.visit("/portal/expenses/new");
        fill();
        cy.get("#expense-receipt-files").selectFile(receipt("groceries.pdf"));
        cy.contains("button", "Send Request").click();
        requestId().then((id) => {
            cy.useMemberSession(APPROVER);
            cy.visit("/portal/expenses/approvals");
            cy.get(`[data-expense-id="${id}"] [data-decision="approve"]`).click();
            cy.get(`[data-expense-id="${id}"]`).should("not.exist");
            cy.useMemberSession(MEMBER);
            cy.visit(`/portal/expenses/${id}`);
            cy.get("#portal-expense").should("contain.text", "Waiting for Finance");
        });
        setCategoryApprover(2, null);
    });

    it("shows the To approve tab only to an approver", () => {
        cy.useMemberSession(MEMBER);
        cy.visit("/portal/expenses");
        cy.get('[data-cy="expenses-approve-tab"]').should("not.exist");
        cy.request({ url: "/portal/expenses/approvals", failOnStatusCode: false }).its("status").should("eq", 403);
    });
});
