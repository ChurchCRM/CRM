/// <reference types="cypress" />

/**
 * Treasurer at a church that does not record check numbers (#9772).
 * With "Require check number on check payments" off, a check saves with a
 * blank or 0 check number as often as needed; a real number still has to be
 * unique per family.
 */
describe("Treasurer records checks without check numbers", () => {
    const familyId = 1;
    let depositId;
    let savedRequireCheckNumber;

    before(() => {
        cy.getSystemConfig("bRequireCheckNumber").then((value) => {
            savedRequireCheckNumber = value;
        });
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/deposits",
            { depositType: "Bank", depositComment: `Checks without numbers ${Date.now()}` },
            200,
        ).then((response) => {
            depositId = response.body.Id;
        });
    });

    after(() => {
        cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, 200);
        cy.restoreSystemConfig("bRequireCheckNumber", savedRequireCheckNumber);
    });

    beforeEach(() => cy.setupAdminSession());

    const saveCheck = (checkNumber, amount) => {
        cy.intercept("POST", "**/api/payments/pledges").as("savePayment");
        cy.visit(`/finance/pledge/new?type=Payment&depositId=${depositId}&familyId=${familyId}`);
        cy.get("#Method").select("CHECK");
        cy.get("#CheckNo").clear();
        if (checkNumber !== "") {
            cy.get("#CheckNo").type(checkNumber);
        }
        cy.get(".fund-select").first().select(1);
        cy.get(".fund-amount").first().clear().type(amount);
        cy.get("#savePledgeBtn").click();
        return cy.wait("@savePayment").its("response");
    };

    it("turns off the requirement in Finance Settings, then saves blank and 0 check numbers twice for one family", () => {
        cy.intercept("POST", "**/admin/api/system/config/bRequireCheckNumber").as("saveRequireCheckNumber");
        cy.visit("/admin/finance/options");
        cy.get("#financeDeposits .settings-panel-fields", { timeout: 10000 }).should("not.be.disabled");
        cy.get("#financeDeposits input[name='bRequireCheckNumber']").uncheck({ force: true });
        cy.wait("@saveRequireCheckNumber").its("response.statusCode").should("eq", 200);
        cy.getSystemConfig("bRequireCheckNumber").should("eq", "0");

        saveCheck("", "11").its("statusCode").should("eq", 200);
        saveCheck("", "12").its("statusCode").should("eq", 200);
        saveCheck("0", "13").its("statusCode").should("eq", 200);
        saveCheck("0", "14").its("statusCode").should("eq", 200);

        cy.request(`/api/deposits/${depositId}/payments`).then((response) => {
            const amounts = response.body.map((payment) => Number(payment.sumAmount));
            expect(amounts).to.have.members([11, 12, 13, 14]);
        });
    });

    it("records and edits an optional bank transfer reference with check numbers required", () => {
        cy.setSystemConfig("bRequireCheckNumber", "1");
        cy.intercept("POST", "**/api/payments/pledges").as("saveTransfer");
        cy.visit(`/finance/pledge/new?type=Payment&depositId=${depositId}&familyId=${familyId}`);
        cy.get("#Method").select("TRANSFER");
        cy.get("#CheckNo").should("not.be.visible");
        cy.get("#TransferReference").should("be.visible").type("SEPA\\ABC-001");
        cy.get(".fund-select").first().select(1);
        cy.get(".fund-amount").first().clear().type("31");
        cy.get("#savePledgeBtn").click();
        cy.wait("@saveTransfer").its("response.statusCode").should("eq", 200);
        cy.request(`/api/deposits/${depositId}/payments`).then(({ body }) => {
            const payment = body.find((row) => row.Method === "TRANSFER");
            expect(payment.TransferReference).to.eq("SEPA\\ABC-001");
            expect(payment.CheckNo).to.eq(null);
            cy.request(`/finance/reports/deposits/download?deposit=${depositId}&method[]=TRANSFER&output=csv`)
                .its("body").should("include", "SEPA\\ABC-001");
            cy.visit(`/finance/pledge/${encodeURIComponent(payment.GroupKey)}/edit`);
            cy.get("#Method").should("have.value", "TRANSFER");
            cy.get("#TransferReference").should("have.value", "SEPA\\ABC-001").clear().type("00123");
            cy.intercept("PUT", "**/api/payments/*").as("editTransfer");
            cy.get("#savePledgeBtn").click();
            cy.wait("@editTransfer").its("response.statusCode").should("eq", 200);

            cy.visit(`/finance/pledge/${encodeURIComponent(payment.GroupKey)}/edit`);
            cy.get("#TransferReference").should("have.value", "00123").clear().type("123");
            cy.get("#savePledgeBtn").click();
            cy.wait("@editTransfer").its("response.statusCode").should("eq", 200);
            cy.visit(`/finance/pledge/${encodeURIComponent(payment.GroupKey)}`);
            cy.get("#pledge-history").should("contain.text", "00123 → 123");

            cy.visit(`/finance/pledge/${encodeURIComponent(payment.GroupKey)}/edit`);
            cy.get("#TransferReference").should("have.value", "123").clear();
            cy.get("#savePledgeBtn").click();
            cy.wait("@editTransfer").its("response.statusCode").should("eq", 200);
            cy.request(`/api/deposits/${depositId}/payments`).its("body").then((rows) => {
                expect(rows.find((row) => row.GroupKey === payment.GroupKey).TransferReference).to.eq(null);
            });
        });
    });

    it("still rejects a real check number the family already used", () => {
        cy.setSystemConfig("bRequireCheckNumber", "0");
        const checkNumber = String(Math.floor(Math.random() * 90000000) + 10000000);

        saveCheck(checkNumber, "21").its("statusCode").should("eq", 200);
        saveCheck(checkNumber, "22").then((response) => {
            expect(response.statusCode).to.eq(400);
            expect(response.body.message).to.contain(`Check number '${checkNumber}' for selected family already exists.`);
        });
        cy.location("pathname").should("match", /\/finance\/pledge\/new$/);
    });
});
