/// <reference types="cypress" />

import { basePath } from "../../../support/urls";

describe("Finance Deposits", () => {
    const createdKeys = [];
    const createdDepositIds = [];

    beforeEach(() => {
        cy.setupAdminSession();
    });

    // The payment tests below record gifts dated today on family 1, which the portal
    // specs expect to have none this year, so the payments are removed again, along
    // with the deposit created to hold one of them. Deposit 5 is seeded and stays;
    // only the payment added to it goes.
    after(() => {
        cy.setupAdminSession();
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
        cy.then(() => createdDepositIds.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404])));
    });

    it("downloads CSV when the server rejects HEAD requests", () => {
        cy.intercept("HEAD", "**/api/deposits/csv?ids=5", { statusCode: 405 }).as("head");
        cy.intercept("GET", "**/api/deposits/csv?ids=5").as("download");
        cy.visit("/finance/deposit/search?fyid=0&depositId=5");
        cy.get('tr[data-deposit-id="5"] .row-select').check();
        cy.get("#btnExportCSV").click();
        cy.wait("@download").then((interception) => {
            expect(interception.response.statusCode).to.equal(200);
            expect(interception.response.body.status).to.eq("preparing");
            cy.fileFromIntercept(interception).its("body").should("include", "Deposit");
        });
        cy.get("@head.all").should("have.length", 0);
    });

    it("downloads OFX when the server rejects HEAD requests", () => {
        cy.intercept("HEAD", "**/api/deposits/5/ofx", { statusCode: 405 }).as("head");
        cy.intercept("GET", "**/api/deposits/5/ofx").as("download");
        cy.visit("/finance/deposit/search?fyid=0&depositId=5");
        cy.get('tr[data-deposit-id="5"] .row-select').check();
        cy.get("#btnExportOFX").click();
        cy.wait("@download").then(({ response }) => {
            expect(response.statusCode).to.equal(200);
            const filename = response.headers["content-disposition"].split("filename=")[1].replaceAll('"', "");
            cy.readFile(`${Cypress.config("downloadsFolder")}/${filename}`).should("include", "OFXHEADER:100");
        });
        cy.get("@head.all").should("have.length", 0);
    });

    it("shows the server error when a deposit export fails", () => {
        cy.intercept("GET", "**/api/deposits/5/ofx", {
            statusCode: 404,
            body: { message: "No Payments on this Deposit" },
        }).as("exportError");
        cy.visit("/finance/deposit/search?fyid=0&depositId=5");
        cy.get('tr[data-deposit-id="5"] .row-select').check();
        cy.get("#btnExportOFX").click();
        cy.wait("@exportError");
        cy.get('#crm-toasts [role="alert"]').should("contain.text", "No Payments on this Deposit");
    });

    it("Create Deposit on the Finance Dashboard opens the new-deposit form and lands on the editor", () => {
        const comment = "From dashboard " + Date.now();
        cy.visit("/finance/");
        cy.contains("Finance Dashboard");

        cy.contains("a", "Create Deposit").click();
        cy.url().should("contain", "/finance/deposit/search").and("not.contain", "new=1");
        cy.get("#newDepositModal").should("be.visible");
        // Typing races the modal's fade-in and drops characters; the handler reads .val().
        cy.get("#depositComment").invoke("val", comment);
        cy.get("#addNewDeposit").click();

        cy.location("pathname").should("match", /\/finance\/deposit\/\d+$/);
        cy.get("#Comment").should("have.value", comment);
    });

    it("Create a new Deposit without comment", () => {
        cy.visit("/finance/deposit/search");
        cy.get("[data-bs-target='#newDepositModal']").click();
        cy.get("#newDepositModal").should("be.visible");
        cy.get("#newDepositModal .modal-body > div").last().find("textarea#depositComment").should("have.attr", "placeholder");
        cy.get("#depositComment").invoke("val", "");
        cy.get("#addNewDeposit").click();

        cy.location("pathname").should("match", /\/finance\/deposit\/\d+$/);
        cy.get("#Comment").should("have.value", "");
    });

    it("Saving the New Deposit dialog with an empty date asks for a date and sends no request", () => {
        cy.intercept("POST", `${basePath()}/api/deposits`).as("createDeposit");
        cy.visit("/finance/deposit/search");
        cy.get("[data-bs-target='#newDepositModal']").click();
        cy.get("#newDepositModal").should("be.visible");
        cy.get("#depositDate").should("not.have.value", "");
        cy.get("#depositDate").invoke("val", "");
        cy.get("#addNewDeposit").click();

        cy.get("#crm-toasts .toast").should("be.visible").and("contain", "Please select a date");
        cy.get("#newDepositModal").should("be.visible");
        cy.location("pathname").should("eq", `${basePath()}/finance/deposit/search`);
        cy.get("@createDeposit.all").should("have.length", 0);
    });

    describe("in a church time zone where the date is not the UTC date", () => {
        const timeZone = new Date().getUTCHours() < 11 ? "Pacific/Pago_Pago" : "Pacific/Kiritimati";
        let savedTimeZone;

        before(() => {
            cy.getSystemConfig("sTimeZone").then((zone) => {
                savedTimeZone = zone;
            });
            cy.setSystemConfig("sTimeZone", timeZone);
        });

        after(() => {
            cy.restoreSystemConfig("sTimeZone", savedTimeZone);
        });

        it("The New Deposit dialog pre-fills today's date in the church time zone", () => {
            cy.visit("/finance/deposit/search");
            cy.get("[data-bs-target='#newDepositModal']").click();
            cy.get("#newDepositModal").should("be.visible");
            cy.get("#depositDate").should(($input) => {
                expect($input.val()).to.eq(new Intl.DateTimeFormat("en-CA", { timeZone }).format(new Date()));
            });
        });
    });

    it("The New Deposit dialog shows the server message when a deposit is refused", () => {
        cy.intercept("POST", `${basePath()}/api/deposits`, {
            statusCode: 400,
            body: { message: "Invalid deposit date." },
        }).as("createDeposit");
        cy.visit("/finance/deposit/search");
        cy.get("[data-bs-target='#newDepositModal']").click();
        cy.get("#newDepositModal").should("be.visible");
        cy.get("#addNewDeposit").click();
        cy.wait("@createDeposit");

        cy.get("#crm-toasts .toast").should("be.visible").and("contain", "Invalid deposit date.");
        cy.location("pathname").should("eq", `${basePath()}/finance/deposit/search`);
        cy.get("#newDepositModal").should("be.visible");
    });

    it("The New Deposit dialog shows a refusal message as text, not markup", () => {
        cy.intercept("POST", `${basePath()}/api/deposits`, {
            statusCode: 400,
            body: { error: "<b>Deposit refused</b>" },
        }).as("createDeposit");
        cy.visit("/finance/deposit/search");
        cy.get("[data-bs-target='#newDepositModal']").click();
        cy.get("#newDepositModal").should("be.visible");
        cy.get("#addNewDeposit").click();
        cy.wait("@createDeposit");

        cy.get("#crm-toasts .toast .crm-toast-message").should("contain", "<b>Deposit refused</b>");
        cy.get("#crm-toasts .toast .crm-toast-message b").should("not.exist");
    });

    it("Create a new Deposit", () => {
        const uniqueSeed = Date.now().toString();
        const name = "New Test Deposit " + uniqueSeed;

        cy.visit("/finance/deposit/search");
        cy.contains("Deposits");
        cy.get("[data-bs-target='#newDepositModal']").click();
        cy.get("#depositComment").type(name);
        cy.get("#addNewDeposit").click();

        cy.location("pathname")
            .should("match", /\/finance\/deposit\/\d+$/)
            .then((path) => createdDepositIds.push(path.split("/").pop()));

        cy.get(".btn-success").click();
        cy.url().should("contain", "/finance/payment/new");

        cy.get(".fund-select").first().select(1);
        cy.get(".fund-amount").first().type("1000");
        cy.get("#CheckNo").type(uniqueSeed);
        cy.get("#FamilyID").invoke("val", "1");

        cy.intercept("POST", "**/api/payments/pledges").as("createDepositPayment");
        cy.get("#savePledgeBtn").click();
        cy.wait("@createDepositPayment").then(({ response }) => createdKeys.push(response.body.groupKey));
        cy.location("pathname").should("match", /\/finance\/deposit\/\d+$/);
    });

    it("Open the Deposits page & Add Payment", () => {
        cy.visit("/finance/deposit/5");
        cy.contains("Deposit Slip Number: 5");
        cy.contains("Payments");

        cy.get(".btn-success").click();
        cy.url().should("contain", "/finance/payment/new");

        cy.get(".fund-select").first().select(1);
        cy.get(".fund-amount").first().type("1000");
        cy.get("#CheckNo").type("111");
        cy.get("#FamilyID").invoke("val", "1");

        cy.intercept("POST", "**/api/payments/pledges").as("deposit5Payment");
        cy.get("#savePledgeBtn").click();
        cy.wait("@deposit5Payment").then(({ response }) => createdKeys.push(response.body.groupKey));
        cy.location("pathname").should("match", /\/finance\/deposit\/\d+$/);
    });

    it("Unknown deposit id redirects to the search page", () => {
        cy.visit("/finance/deposit/9999");
        cy.url().should("contain", "/finance/deposit/search");
        cy.contains("Deposits");
    });

    it("Deposit id 0 redirects to the search page", () => {
        cy.visit("/finance/deposit/0");
        cy.url().should("contain", "/finance/deposit/search");
        cy.contains("Deposits");
    });

    it("Create a Deposit with XSS attempt - should be sanitized", () => {
        const uniqueSeed = Date.now().toString();
        const xssPayload = "<script>alert('XSS')</script>Test" + uniqueSeed;
        const sanitizedComment = "alert(&#039;XSS&#039;)Test" + uniqueSeed; // The script tags should be stripped, quotes escaped

        // Create the deposit directly via the API to test server-side sanitization.
        // Using cy.request() here is intentional: the test targets the POST /api/deposits
        // endpoint's sanitization behavior, not the modal UI itself.  Typing the raw
        // XSS payload (<script>…</script>) through a Bootstrap modal input is fragile
        // because Bootstrap's transition management can interrupt Cypress keystroke
        // delivery, causing only part of the value to be committed.
        cy.request({
            method: "POST",
            url: "/api/deposits",
            body: {
                depositType:    "Bank",
                depositComment: xssPayload,
                depositDate:    new Date().toISOString().split("T")[0],
            },
            headers: { "Content-Type": "application/json" },
        }).then((response) => {
            expect(response.status).to.eq(200);
            const depositId = response.body.Id;

            cy.visit(`/finance/deposit/${depositId}`);

            // Verify the comment field contains sanitized text (script tags stripped, quotes escaped)
            cy.get("#Comment").should("have.value", sanitizedComment);
        });

    });

    it("Payments table has row actions and bulk select enables Delete Selected", () => {
        cy.visit("/finance/deposit/5");
        cy.get("#paymentsTable tbody tr").should("have.length.greaterThan", 0);
        cy.get("#paymentsTable tbody tr").first().find(".dropdown-menu").should("exist");

        cy.get("#deleteSelectedRows").should("be.disabled");
        cy.get("#paymentsTable tbody .row-select").first().check();
        cy.get("#deleteSelectedRows").should("not.be.disabled");
        cy.get("#paymentsTable tbody .row-select").first().uncheck();
        cy.get("#deleteSelectedRows").should("be.disabled");

        // Indeterminate select-all is not checked, so uncheck() would not clear rows.
        cy.get("#selectAllPayments").check();
        cy.get("#paymentsTable tbody .row-select:not(:checked)").should("have.length", 0);
        cy.get("#deleteSelectedRows").should("not.be.disabled");
        cy.get("#selectAllPayments").uncheck();
        cy.get("#paymentsTable tbody .row-select:checked").should("have.length", 0);
        cy.get("#deleteSelectedRows").should("be.disabled");
    });

    it("Previous and Next navigate between deposits", () => {
        cy.visit("/finance/deposit/5");
        cy.contains("a.btn", "Next").click();
        cy.location("pathname").should("match", /\/finance\/deposit\/\d+$/).and("not.match", /\/finance\/deposit\/5$/);
        cy.contains("a.btn", "Previous").click();
        cy.location("pathname").should("match", /\/finance\/deposit\/5$/);
    });

});
