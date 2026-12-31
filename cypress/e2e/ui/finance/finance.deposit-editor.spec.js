/// <reference types="cypress" />

describe("Deposit editor: what a treasurer does", { defaultCommandTimeout: 30000 }, () => {
    // Family 3 is used here on purpose: family 1's pledge list is asserted on by the
    // fiscal-year specs, and the payments this spec adds would push its seeded rows off page 1.
    const FAMILY_ID = "3";

    const payment = (depositId, fundId, amount, overrides = {}) => ({
        type: "Payment",
        iMethod: "CASH",
        Date: "2025-10-25",
        FamilyID: FAMILY_ID,
        FYID: 29,
        tScanString: "",
        DepositID: depositId,
        FundSplit: JSON.stringify([{ FundID: String(fundId), Amount: amount, NonDeductible: 0, Comment: "" }]),
        ...overrides,
    });

    const createdDeposits = [];

    const createDeposit = (comment) =>
        cy
            .request("POST", "/api/deposits", {
                depositType: "Bank",
                depositComment: comment,
                depositDate: "2025-10-25",
            })
            .its("body.Id")
            .then((id) => {
                createdDeposits.push(id);
                return id;
            });

    const addPayment = (depositId, fundId, amount) =>
        cy.request("POST", "/api/payments/pledges", payment(depositId, fundId, amount));

    beforeEach(() => {
        cy.setupAdminSession();
        cy.intercept("GET", "**/api/deposits/*/payments*").as("loadPayments");
    });

    // Payments left on family 3 turn its delete page into a donations list, and a closed
    // deposit refuses to delete its payments, so each deposit is reopened first.
    after(() => {
        cy.setupAdminSession();
        createdDeposits.forEach((id) => {
            cy.reopenDeposit(id, [200, 404, 409]);
            cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404]);
        });
    });

    it("retains payment defaults only for the deposit where the payment was saved", () => {
        createDeposit("Payment defaults first deposit").then((firstId) => {
            createDeposit("Payment defaults second deposit").then((secondId) => {
                cy.visit(`/finance/payment/new?depositId=${secondId}`);
                cy.get("#Date").invoke("val").then((defaultDate) => {
                    cy.get("#Method").should("have.value", "CHECK");
                    cy.visit(`/finance/payment/new?depositId=${firstId}`);
                    cy.get("#FamilyName-ts-control").should("exist");
                    cy.intercept("GET", "**/api/fiscalyear?date=2025-10-25").as("paymentFiscalYear");
                    cy.intercept("POST", "**/api/payments/pledges").as("savePayment");
                    cy.get("#Date").clear().type("2025-10-25").trigger("change");
                    cy.wait("@paymentFiscalYear").its("response.body.fyId").as("paymentFiscalYearId");
                    cy.get("#Method").select("CASH");
                    cy.get("#FamilyID").invoke("val", FAMILY_ID);
                    cy.get(".fund-select").first().select(1);
                    cy.get(".fund-amount").first().clear().type("25");
                    cy.get("#saveAndAddBtn").click();
                    cy.wait("@savePayment").its("response.statusCode").should("eq", 200);
                    cy.get(".fund-amount").first().should("have.value", "");
                    cy.get("#Date").should("have.value", "2025-10-25");
                    cy.get("@paymentFiscalYearId").then((fyId) => {
                        cy.get("#FYID").should("have.value", String(fyId));
                    });
                    cy.get("#Method").should("have.value", "CASH");

                    cy.visit(`/finance/payment/new?depositId=${secondId}`);
                    cy.get("#Date").should("have.value", defaultDate);
                    cy.get("#Method").should("have.value", "CHECK");
                    cy.get("#checkNumberGroup").should("be.visible");

                    cy.visit(`/finance/payment/new?depositId=${firstId}`);
                    cy.get("#Date").should("have.value", "2025-10-25");
                    cy.get("@paymentFiscalYearId").then((fyId) => {
                        cy.get("#FYID").should("have.value", String(fyId));
                    });
                    cy.get("#Method").should("have.value", "CASH");
                    cy.get("#Method").select("CHECK");
                    cy.get("#checkNumberGroup").should("be.visible");
                });
            });
        });
    });

    it("edits the comment, closes the deposit, and can no longer add or delete payments", () => {
        cy.setSystemConfig('bEnableDepositPostedNotification', "false");
        const comment = `Sunday offering ${Date.now()}`;
        createDeposit("Draft").then((id) => {
            addPayment(id, 1, 100);

            cy.visit(`/finance/deposit/${id}`);
            cy.wait("@loadPayments");
            cy.get("#paymentsTable tbody .row-select").should("have.length", 1);
            cy.get("#Comment").clear().type(comment);
            cy.get("#Closed").check();
            cy.intercept('POST', `**/api/deposits/${id}`).as('saveDeposit');
            cy.get("#saveDeposit").click();

            cy.get("#Comment", { timeout: 10000 }).should("have.value", comment);
            cy.get("#Closed").should("be.checked");
            cy.contains(".badge", "Closed");
            cy.get("#DepositSlipEditor").contains("a", "Record New Payment").should("not.exist");
            cy.get("#DepositSlipEditor").contains("a", "Add Existing Payments").should("not.exist");
            cy.get("#paymentsTable tbody .row-select").should("not.exist");

            cy.wait('@saveDeposit');
            cy.request(`/api/deposits/${id}`).its("body.Closed").should("be.oneOf", [true, 1, "1"]);
        });
    });

    it("keeps a reopen made elsewhere when a page opened on the closed deposit saves", () => {
        createDeposit(`Stale page ${Date.now()}`).then((id) => {
            cy.request("POST", `/api/deposits/${id}`, { depositType: "Bank", depositComment: "Closed before the page opened", depositDate: "2025-10-25", depositClosed: true });
            cy.visit(`/finance/deposit/${id}`);
            cy.get("#Closed").should("be.checked").and("be.disabled");
            cy.reopenDeposit(id);
            cy.intercept("POST", `**/api/deposits/${id}`).as("saveDeposit");
            cy.get("#Comment").clear().type("Saved from the stale page");
            cy.get("#saveDeposit").click();
            cy.wait("@saveDeposit").its("response.statusCode").should("eq", 200);
            cy.request(`/api/deposits/${id}`).its("body").should((body) => {
                expect(body.Closed).to.be.oneOf([false, 0, "0"]);
                expect(body.Comment).to.eq("Saved from the stale page");
            });
        });
    });

    it("needs the page's CSRF token to reopen from a session, and makes the reopened deposit the one payments go to", () => {
        createDeposit(`Reopen token ${Date.now()}`).then((reopenedId) => {
            createDeposit(`Selected ${Date.now()}`).then((otherId) => {
                cy.request("POST", `/api/deposits/${reopenedId}`, { depositType: "Bank", depositComment: "Closed for the token check", depositDate: "2025-10-25", depositClosed: true });
                cy.visit(`/finance/deposit/${reopenedId}`);
                cy.window().its("depositEditorConfig.csrfToken").then((token) => {
                    cy.visit(`/finance/deposit/${otherId}`);
                    const reopen = (headers) =>
                        cy.request({ method: "POST", url: `/api/deposits/${reopenedId}/reopen`, body: { reason: "Correcting a payment" }, headers, failOnStatusCode: false });
                    reopen({}).its("status").should("eq", 403);
                    reopen({ "X-CSRF-Token": token }).its("status").should("eq", 200);
                    cy.visit("/finance/");
                    cy.contains(`Open deposit #${reopenedId}`).should("be.visible");
                });
            });
        });
    });

    it("reopens a closed deposit with a reason, corrects a payment, closes it again, and shows each step in History", () => {
        cy.setSystemConfig("bEnableDepositPostedNotification", "false");
        const reason = "Second envelope was counted twice";
        createDeposit(`Reopen ${Date.now()}`).then((id) => {
            addPayment(id, 1, 30);
            addPayment(id, 1, 30);
            cy.request("POST", `/api/deposits/${id}`, { depositType: "Bank", depositComment: "Reopen", depositDate: "2025-10-25", depositClosed: true });

            cy.visit(`/finance/deposit/${id}`);
            cy.wait("@loadPayments");
            cy.get("#Closed").should("be.checked").and("be.disabled");
            cy.get("#reopenDeposit").click();
            cy.get(".bootbox-prompt .bootbox-accept").click();
            cy.get(".bootbox-prompt").should("not.exist");
            cy.contains("Enter a reason for reopening this deposit.");
            cy.request(`/api/deposits/${id}`).its("body.Closed").should("be.oneOf", [true, 1, "1"]);

            cy.get("#reopenDeposit").click();
            cy.get(".bootbox-prompt .bootbox-input").type(reason);
            cy.get(".bootbox-prompt .bootbox-accept").click();
            cy.contains(".badge", "Open", { timeout: 10000 });
            cy.wait("@loadPayments");
            cy.get("#Closed").should("not.be.checked").and("not.be.disabled");

            cy.get("#paymentsTable tbody .row-select").first().check();
            cy.get("#deleteSelectedRows").should("not.be.disabled").click();
            cy.get(".bootbox .btn-danger").click();
            cy.wait("@loadPayments");
            cy.get("#payment-count").should("have.text", "1");

            cy.get("#Closed").check();
            cy.get("#saveDeposit").click();
            cy.contains(".badge", "Closed", { timeout: 10000 });

            cy.get("#deposit-history .list-group-item").should("have.length", 3).then((items) => {
                expect(items.eq(0)).to.contain.text("Closed");
                expect(items.eq(1)).to.contain.text("Reopened");
                expect(items.eq(1)).to.contain.text(`Reason: ${reason}`);
                expect(items.eq(2)).to.contain.text("Closed");
            });
            cy.request(`/api/deposits/${id}/payments`).its("body").should("have.length", 1);

            cy.get("#Comment").clear().type("Counted again");
            cy.get("#saveDeposit").click();
            cy.contains("Deposit saved successfully");
            cy.request(`/api/deposits/${id}`).its("body").should((deposit) => {
                expect(deposit.Comment).to.eq("Counted again");
                expect(deposit.Closed).to.be.oneOf([true, 1, "1"]);
            });
            cy.reload();
            cy.contains(".badge", "Closed");
            cy.get("#deposit-history .list-group-item").should("have.length", 3);
        });
    });

    it("removes a mistakenly entered payment and keeps the others", () => {
        createDeposit(`Cleanup ${Date.now()}`).then((id) => {
            addPayment(id, 1, 25);
            addPayment(id, 1, 40);

            cy.visit(`/finance/deposit/${id}`);
            cy.wait("@loadPayments");
            cy.get("#paymentsTable tbody .row-select").should("have.length", 2);
            cy.get("#payment-count").should("have.text", "2");

            cy.get("#paymentsTable tbody .row-select").first().check();
            cy.get("#deleteSelectedRows").should("not.be.disabled").click();
            cy.get(".bootbox .btn-danger").click();

            cy.wait("@loadPayments");
            cy.get("#paymentsTable tbody .row-select").should("have.length", 1);
            cy.get("#payment-count").should("have.text", "1");
            cy.request(`/api/deposits/${id}/payments`).its("body").should("have.length", 1);
        });
    });

    it("clicking a fund in the chart shows only that fund's payments, and Clear Filter shows all", () => {
        createDeposit(`Funds ${Date.now()}`).then((id) => {
            addPayment(id, 1, 10);
            addPayment(id, 2, 20);

            cy.visit(`/finance/deposit/${id}`);
            cy.wait("@loadPayments");
            cy.get("#paymentsTable tbody .row-select").should("have.length", 2);

            cy.get("#fund-bar .apexcharts-bar-area").first().click({ force: true });
            cy.get("#paymentsTable tbody .row-select").should("have.length", 1);
            cy.get("#clearFundFilter").should("be.visible").click();
            cy.get("#paymentsTable tbody .row-select").should("have.length", 2);
        });
    });

    it("Generate Report warns on an empty deposit and requests the PDF when there are payments", () => {
        createDeposit(`Report ${Date.now()}`).then((id) => {
            cy.visit(`/finance/deposit/${id}`);
            cy.wait("@loadPayments");
            cy.get("#generateDepositReport").click();
            cy.contains("No Payments on this Deposit");

            addPayment(id, 1, 15);
            cy.intercept("GET", `**/finance/reports/print-deposit/download*`).as("pdf");
            cy.visit(`/finance/deposit/${id}`);
            cy.wait("@loadPayments");
            cy.get("#generateDepositReport").click();
            cy.wait("@pdf", { requestTimeout: 60000 }).its("response.statusCode").should("eq", 200);
        });
    });

    it("a payment added from the deposit returns to that deposit with the payment listed", () => {
        createDeposit(`Add payment ${Date.now()}`).then((id) => {
            cy.visit(`/finance/deposit/${id}`);
            cy.wait("@loadPayments");
            cy.get("#DepositSlipEditor").contains("a", "Record New Payment").click();
            cy.url().should("contain", "/finance/payment/new");
            cy.get("#FamilyName-ts-control").should("exist");
            cy.get(".fund-select").first().select(1);
            cy.get(".fund-amount").first().type("75");
            cy.get("#CheckNo").type(String(Date.now()).slice(-6));
            cy.get("#FamilyID").invoke("val", FAMILY_ID);
            cy.get("#savePledgeBtn").click();

            cy.location("pathname").should("match", new RegExp(`/finance/deposit/${id}$`));
            cy.wait("@loadPayments");
            cy.get("#paymentsTable tbody .row-select").should("have.length", 1);
        });
    });

    it("folds the funds chart away on a phone and shows it on desktop", () => {
        createDeposit("funds collapse").then((id) => {
            addPayment(id, 1, 10);
            cy.viewport(390, 800);
            cy.visit(`/finance/deposit/${id}`);
            cy.wait("@loadPayments");
            cy.get("#fundsBody").should("not.be.visible");
            cy.get("#fundsToggle").click();
            cy.get("#fundsBody").should("be.visible");
            cy.get("#fund-bar svg").invoke("width").should("be.gt", 200);
            cy.viewport(1280, 800);
            cy.get("#fundsToggle").should("not.be.visible");
            cy.get("#fundsBody").should("be.visible");
        });
    });

    it("escapes HTML in a deposit save error toast instead of rendering it", () => {
        const payload = '<img src=x onerror="window.__notifyXss=1">Save blocked';

        createDeposit(`Escape toast ${Date.now()}`).then((id) => {
            cy.intercept("POST", `**/api/deposits/${id}`, {
                statusCode: 400,
                body: { message: payload },
            }).as("saveDeposit");

            cy.visit(`/finance/deposit/${id}`);
            cy.wait("@loadPayments");
            cy.get("#saveDeposit").should("be.visible").click();

            cy.wait("@saveDeposit");
            cy.get("#crm-toasts .toast").should("be.visible").and("contain.text", payload);
            cy.get("#crm-toasts .toast img").should("not.exist");
            cy.window().its("__notifyXss").should("be.undefined");
        });
    });
});

describe("Deposit editor: a treasurer closes a deposit and keeps its payments", { defaultCommandTimeout: 30000 }, () => {
    const FAMILY_ID = "3";

    const payment = (depositId, method, amount) => ({
        type: "Payment",
        iMethod: method,
        Date: "2025-10-25",
        FamilyID: FAMILY_ID,
        FYID: 29,
        tScanString: "",
        DepositID: depositId,
        FundSplit: JSON.stringify([{ FundID: "1", Amount: amount, NonDeductible: 0, Comment: "" }]),
    });

    const createdDeposits = [];

    const createDeposit = (type, comment) =>
        cy
            .request("POST", "/api/deposits", {
                depositType: type,
                depositComment: comment,
                depositDate: "2025-10-25",
            })
            .its("body.Id")
            .then((id) => {
                createdDeposits.push({ id, type });
                return id;
            });

    beforeEach(() => {
        cy.setupAdminSession();
        cy.intercept("GET", "**/api/deposits/*/payments*").as("loadPayments");
    });

    // A closed deposit refuses to delete its payments, so each deposit is
    // reopened under its own type first, as in the spec above.
    after(() => {
        cy.setupAdminSession();
        createdDeposits.forEach(({ id }) => {
            cy.reopenDeposit(id, [200, 404, 409]);
            cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404]);
        });
    });

    [
        { type: "CreditCard", method: "CREDITCARD", label: "credit card" },
        { type: "BankDraft", method: "BANKDRAFT", label: "bank draft" },
        { type: "Bank", method: "CASH", label: "bank" },
    ].forEach(({ type, method, label }) => {
        it(`closing a ${label} deposit keeps its payments`, () => {
            createDeposit(type, `Close ${label} ${Date.now()}`).then((id) => {
                cy.request("POST", "/api/payments/pledges", payment(id, method, 60));
                cy.request("POST", "/api/payments/pledges", payment(id, method, 25));

                cy.visit(`/finance/deposit/${id}`);
                cy.wait("@loadPayments");
                cy.get("#payment-count").should("have.text", "2");
                cy.get("#Closed").check();
                cy.get("#saveDeposit").click();
                cy.contains(".badge", "Closed", { timeout: 10000 });

                cy.reload();
                cy.wait("@loadPayments");
                cy.get("#Closed").should("be.checked");
                cy.get("#payment-count").should("have.text", "2");

                cy.request(`/api/deposits/${id}`).its("body.Closed").should("be.oneOf", [true, 1, "1"]);
                cy.request(`/api/deposits/${id}/payments`).its("body").should("have.length", 2);
            });
        });
    });
});

describe("Deposit search: deleting deposits", { defaultCommandTimeout: 30000 }, () => {
    beforeEach(() => cy.setupAdminSession());

    it("a treasurer selects two empty deposits and deletes them", () => {
        const tag = `Delete me ${Date.now()}`;
        const create = (suffix) =>
            cy
                .request("POST", "/api/deposits", {
                    depositType: "Bank",
                    depositComment: `${tag} ${suffix}`,
                    depositDate: "2025-10-25",
                })
                .its("body.Id");

        create("a").then((a) => {
            create("b").then((b) => {
                cy.visit("/finance/deposit/search?fyid=0");
                // The search page has no table search box (filters live in
                // the collapsible form), so show every row before picking
                // the two new deposits by ID.
                cy.get("#depositsTable_wrapper .dt-length select").select("-1");
                cy.get(`#depositsTable .row-select[data-deposit-id="${a}"]`).check({ force: true });
                cy.get(`#depositsTable .row-select[data-deposit-id="${b}"]`).check({ force: true });
                cy.get("#btnDeleteSelected").should("not.be.disabled").click();
                cy.get(".bootbox .btn-danger").click();

                cy.get(`#depositsTable .row-select[data-deposit-id="${a}"]`).should("not.exist");
                cy.get(`#depositsTable .row-select[data-deposit-id="${b}"]`).should("not.exist");
                cy.request({ url: `/api/deposits/${a}`, failOnStatusCode: false }).its("status").should("not.eq", 200);
            });
        });
    });
});
