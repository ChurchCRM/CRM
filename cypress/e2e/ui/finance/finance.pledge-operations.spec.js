/// <reference types="cypress" />

import { absoluteUrl } from "../../../support/urls";

describe("Pledge Operations", () => {
    const getPaymentPayload = (overrides = {}) => ({
        type: "Payment",
        iMethod: "CASH",
        Date: "2025-10-25",
        // FamilyID "1" and FundID "1" are intentional: Family ID 1 always exists in the
        // test environment (documented in cypress-testing.md). This is not a copy-paste
        // oversight — these are stable test-fixture values.
        FamilyID: "1",
        FYID: 29,
        tScanString: "",
        FundSplit: JSON.stringify([
            { FundID: "1", Amount: 100.00, NonDeductible: 0, Comment: "" },
        ]),
        ...overrides,
    });

    const created = [];

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        created.forEach((groupKey) => {
            cy.request({ method: "DELETE", url: "/api/payments/" + encodeURIComponent(groupKey), failOnStatusCode: false });
        });
    });

    it("Pledge editor shows a Delete button in edit mode", () => {
        cy.request("POST", "/api/payments/pledges", getPaymentPayload()).then((resp) => {
            const groupKey = resp.body.groupKey;
            created.push(groupKey);
            cy.visit("/finance/payment/" + groupKey + "/edit");
            cy.get("#deletePledgeBtn").should("be.visible");
        });
    });

    it("Delete button removes the payment and redirects away", () => {
        cy.request("POST", "/api/payments/pledges", getPaymentPayload()).then((resp) => {
            const groupKey = resp.body.groupKey;
            created.push(groupKey);
            cy.visit("/finance/payment/" + groupKey + "/edit");

            cy.intercept("DELETE", "**/api/payments/" + encodeURIComponent(groupKey)).as("deletePayment");
            cy.get("#deletePledgeBtn").click();

            cy.get(".bootbox-confirm").should("be.visible").find(".bootbox-accept").click();
            cy.wait("@deletePayment").its("response.statusCode").should("eq", 200);
            cy.url().should("not.contain", "/edit");

            cy.request({
                method: "GET",
                url: "/api/payments/pledges/" + groupKey,
                failOnStatusCode: false,
            }).its("status").should("eq", 404);
        });
    });

    it("Cancelling the delete confirmation keeps the payment", () => {
        cy.request("POST", "/api/payments/pledges", getPaymentPayload()).then((resp) => {
            const groupKey = resp.body.groupKey;
            created.push(groupKey);
            cy.visit("/finance/payment/" + groupKey + "/edit");

            cy.intercept("DELETE", "**/api/payments/" + encodeURIComponent(groupKey)).as("deletePayment");
            cy.get("#deletePledgeBtn").click();

            cy.get(".bootbox-confirm").should("be.visible").find(".bootbox-cancel").click();
            cy.get(".bootbox-confirm").should("not.exist");
            cy.get("@deletePayment.all").should("have.length", 0);
            cy.request("/api/payments/pledges/" + groupKey)
                .its("status").should("eq", 200);
        });
    });

    it("Payment details cancel with Escape and delete only after acceptance", () => {
        cy.request("POST", "/api/payments/pledges", getPaymentPayload()).then(({ body }) => {
            const groupKey = body.groupKey;
            created.push(groupKey);
            cy.intercept("DELETE", "**/api/payments/" + encodeURIComponent(groupKey)).as("deletePayment");
            cy.visit("/finance/payment/" + groupKey);
            cy.get("#deletePledgeBtn").click();
            cy.get(".bootbox-confirm").should("be.visible").type("{esc}");
            cy.get(".bootbox-confirm").should("not.exist");
            cy.get("@deletePayment.all").should("have.length", 0);
            cy.request("/api/payments/pledges/" + groupKey).its("status").should("eq", 200);
            cy.get("#deletePledgeBtn").click();
            cy.get(".bootbox-confirm").find(".bootbox-accept").click();
            cy.wait("@deletePayment").its("response.statusCode").should("eq", 200);
            cy.url().should("not.contain", "/finance/payment/");
        });
    });

    it("Editing a pledge via the UI Save button succeeds (issue #9376 regression)", () => {
        // Regression coverage for issue #9376: clicking Save in edit mode fires
        // PUT /api/payments/{groupKey}, which unconditionally deletes from
        // pledge_denominations_pdem and 500'd when that table was missing.
        cy.request("POST", "/api/payments/pledges", getPaymentPayload()).then((resp) => {
            const groupKey = resp.body.groupKey;
            created.push(groupKey);
            cy.visit("/finance/payment/" + groupKey + "/edit");

            cy.intercept("PUT", "**/api/payments/" + encodeURIComponent(groupKey)).as("updatePayment");
            cy.get("#savePledgeBtn").click();

            cy.wait("@updatePayment").its("response.statusCode").should("eq", 200);
            const expectedPath = new URL(absoluteUrl("/finance/payment/" + encodeURIComponent(groupKey))).pathname;
            cy.location("pathname").should("eq", expectedPath);
            cy.request("/api/payments/pledges/" + encodeURIComponent(groupKey)).its("status").should("eq", 200);
        });
    });

    it("DELETE /api/payments/{groupKey} returns 404 for a nonexistent group", () => {
        cy.request({
            method: "DELETE",
            url: "/api/payments/nonexistent-group-key",
            failOnStatusCode: false,
        }).its("status").should("eq", 404);
    });

    it("PUT /api/payments/{groupKey} returns 404 for a nonexistent group", () => {
        cy.request({
            method: "PUT",
            url: "/api/payments/nonexistent-group-key",
            failOnStatusCode: false,
            body: {
                FamilyID: "1",
                Date: "2025-10-25",
                type: "Payment",
                iMethod: "CASH",
                FYID: 29,
                FundSplit: JSON.stringify([
                    { FundID: "1", Amount: 100.00, NonDeductible: 0, Comment: "" },
                ]),
            },
        }).its("status").should("eq", 404);
    });
});
