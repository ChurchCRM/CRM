/// <reference types="cypress" />

describe("Giving statements preview reconciliation (#13440)", () => {
    const groupKeys = [];

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        groupKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404]));
    });

    it("separates gift count from allocations, shows recipients, and reconciles anonymous gifts between PDF and CSV", () => {
        const date = "2025-11-18";
        // One split check across two funds (1 gift, 2 allocations, $100.00) for family 1.
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment",
            iMethod: "CHECK",
            iCheckNo: "1001",
            Date: date,
            FamilyID: 1,
            FYID: 29,
            FundSplit: JSON.stringify([
                { FundID: "1", Amount: 60, NonDeductible: 0, Comment: "" },
                { FundID: "2", Amount: 40, NonDeductible: 0, Comment: "" },
            ]),
        }, 200).then(({ body }) => groupKeys.push(body.groupKey));

        // One anonymous gift ($25.00) excluded from PDF/email but included in CSV.
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment",
            iMethod: "CASH",
            Date: date,
            FamilyID: null,
            FYID: 29,
            FundSplit: JSON.stringify([
                { FundID: "1", Amount: 25, NonDeductible: 0, Comment: "anon-reconcile" },
            ]),
        }, 200).then(({ body }) => groupKeys.push(body.groupKey));

        cy.visit(`/finance/reports/giving-statements?DateStart=${date}&DateEnd=${date}&datetype=Payment&preview=1`);
        cy.get("#previewStatements").should("have.text", "1");
        cy.get("#previewGifts").should("have.text", "1");
        cy.get("#previewAllocations").should("have.text", "2");
        cy.get("#previewTotal").should("contain.text", "100.00");
        cy.get("#previewAnonymous").should("be.visible").and("contain.text", "25.00");
        cy.get("#previewCsvReconcile").should("be.visible").and("contain.text", "125.00");
        cy.get("#previewRecipients tbody tr").should("have.length", 1);

        cy.visit("/finance/reports/giving-statements");
        cy.get("#DateStart").invoke("val", date);
        cy.get("#DateEnd").invoke("val", date);
        cy.get("#previewReport").click();

        cy.get("#givingPreviewModal").should("be.visible");
        cy.get("#modalStatements").should("have.text", "1");
        cy.get("#modalGifts").should("have.text", "1");
        cy.get("#modalAllocations").should("have.text", "2");
        cy.get("#modalTotal").should("contain.text", "100.00");
        cy.get("#modalAnonymous").should("be.visible").and("contain.text", "25.00");
        cy.get("#modalCsvReconcile").should("be.visible").and("contain.text", "125.00");
        cy.get("#modalRecipientsBody tr").should("have.length", 1);
    });
});
