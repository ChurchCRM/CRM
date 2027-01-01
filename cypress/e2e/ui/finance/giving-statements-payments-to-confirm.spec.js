/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";
import { flagAsProblem, flagFundRow } from "../../../support/problem-payment-fixtures";

// Treasurer prepares a year's statements (#13437). A payment flagged as a problem is left off
// every US statement and named; a card payment in an open deposit and a payment on no deposit
// stay on the statements and are listed to confirm. The Canadian checks still see all of them.
// The preview's reconciled totals (#13440) leave out exactly the payments the PDF and CSV leave out.
const statements = "/finance/reports/giving-statements";
const year = 2003;
const kept = "380.00";
const withProblem = "420.00";
const anonymousKept = "20.00";
const csvKept = "400.00";

const mailpit = (path) => cy.request(`${Cypress.mailpitUrl()}/api/v1/${path}`);
const newStatementEmail = (knownIds, attemptsLeft = 20) =>
    mailpit("messages?limit=200").then(({ body }) => {
        const message = body.messages.find((entry) => !knownIds.includes(entry.ID) && entry.Subject.includes("Giving Statement"));
        if (!message) {
            expect(attemptsLeft, "new giving statement email").to.be.greaterThan(0);
            cy.wait(500);
            return newStatementEmail(knownIds, attemptsLeft - 1);
        }
        return mailpit(`message/${message.ID}`).then(({ body: full }) => {
            const pdf = full.Attachments.find((part) => part.ContentType === "application/pdf");
            expect(pdf, "PDF attachment").to.exist;
            return cy
                .request({ url: `${Cypress.mailpitUrl()}/api/v1/message/${message.ID}/part/${pdf.PartID}`, encoding: "binary" })
                .then((part) => pdfText(part.body))
                .then((lines) => lines.join(" "));
        });
    });

before(() => cy.useChurchTimeZone());
after(() => cy.useHostTimeZone());

describe("Treasurer confirms payments before sending statements", () => {
    const run = `${Date.now()}`.slice(-6);
    const familyName = `ConfirmSpec${run}`;
    const keys = {};
    const depositIds = {};
    const saved = {};
    let familyId;

    const addPayment = (name, fields) =>
        cy
            .makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                type: "Payment", iMethod: "CASH", FYID: 29, FamilyID: String(familyId),
                FundSplit: JSON.stringify([{ FundID: "1", Amount: fields.amount, NonDeductible: 0, Comment: "" }]),
                ...fields,
            }, 200)
            .then(({ body }) => {
                keys[name] = body.groupKey;
            });
    const deposit = (name, type, date) =>
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: type, depositComment: `${familyName} ${name}`, depositDate: date }, 200).then(({ body }) => {
            depositIds[name] = body.Id;
        });
    const pageText = (href) => cy.request({ url: href, encoding: "binary" }).then((response) => pdfText(response.body)).then((lines) => lines.join(" "));

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/families", {
            family: { name: familyName, address1: "12 Sample Lane", city: "Sample City", state: "MI", zip: "48000", country: "US" },
            members: [{ firstName: "Confirm", lastName: familyName, roleId: 1, gender: 2, email: `confirm.${run}@example.com` }],
        }, 201).then(({ body }) => {
            familyId = body.family.id;
        });
        deposit("closed", "Bank", `${year}-03-03`);
        deposit("open", "CreditCard", `${year}-12-30`);
        cy.then(() => {
            addPayment("clean", { Date: `${year}-03-03`, amount: 100, DepositID: depositIds.closed });
            addPayment("problem", { Date: `${year}-03-03`, amount: 40, iMethod: "CHECK", iCheckNo: "4040", DepositID: depositIds.closed });
            addPayment("card", { Date: `${year}-12-30`, amount: 250, iMethod: "CREDITCARD", DepositID: depositIds.open });
            addPayment("noDeposit", { Date: `${year}-11-10`, amount: 30 });
            addPayment("anonymous", { Date: `${year}-03-03`, amount: 20, iMethod: "CHECK", iCheckNo: "7720", FamilyID: null, DepositID: depositIds.closed });
            addPayment("anonymousProblem", { Date: `${year}-03-03`, amount: 15, iMethod: "CHECK", iCheckNo: "7715", FamilyID: null, DepositID: depositIds.closed });
        });
        cy.then(() => {
            flagAsProblem(keys.problem);
            flagAsProblem(keys.anonymousProblem);
            cy.makePrivateAdminAPICall("POST", `/api/deposits/${depositIds.closed}`, {
                depositType: "Bank", depositComment: `${familyName} closed`, depositDate: `${year}-03-03`, depositClosed: true,
            }, 200);
        });
    });
    beforeEach(() => cy.setupAdminSession());
    after(() => {
        cy.then(() => depositIds.closed && cy.reopenDeposit(depositIds.closed, [200, 409]));
        cy.then(() => Object.values(keys).forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404])));
        cy.then(() => Object.values(depositIds).forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404])));
        cy.then(() => familyId && cy.cleanupFamilies([familyId]));
        cy.then(() => Object.entries(saved).forEach(([key, value]) => cy.restoreSystemConfig(key, value)));
    });

    it("leaves the flagged payment off and lists every payment to confirm on the preview page", () => {
        cy.visit(`${statements}?preview=1&year=${year}&familyId=${familyId}`);
        cy.get("#previewStatements").should("have.text", "1");
        cy.get("#previewGifts").should("have.text", "3");
        cy.get("#previewAllocations").should("have.text", "3");
        cy.get("#previewTotal").should("contain", kept);
        cy.get("#previewRecipients tbody tr").should("have.length", 1).and("contain", familyName).and("contain", kept);

        cy.get('#paymentsToConfirm [data-confirm="problem"]').within(() => {
            cy.get("[data-confirm-text]").should("contain", "1 payment").and("contain", "40.00").and("contain", "left off every statement");
            cy.get("[data-confirm-statement]").should("have.text", familyName)
                .find("a").should("have.attr", "href").and("match", new RegExp(`/people/family/${familyId}$`));
            cy.get("[data-confirm-statement-total]").should("contain", "40.00");
            cy.get("[data-confirm-payment]").should("be.visible").and("have.length", 1)
                .and("contain", "Check Payment #4040").and("contain", "General Fund").and("contain", "40.00");
            cy.get("[data-confirm-payment] a").should("have.attr", "href").and("include", `/finance/payment/${encodeURIComponent(keys.problem)}`);
        });
        cy.get('#paymentsToConfirm [data-confirm="openDeposit"]').within(() => {
            cy.get("[data-confirm-text]").should("contain", "1 credit card or bank draft payment").and("contain", "250.00");
            cy.get("[data-confirm-payment]").should("not.be.visible");
            cy.contains("button", "Review").click();
            cy.get("[data-confirm-payment]").should("be.visible").and("contain", "Credit Card").and("contain", "250.00");
        });
        cy.get('#paymentsToConfirm [data-confirm="noDeposit"]').within(() => {
            cy.get("[data-confirm-text]").should("contain", "1 payment").and("contain", "30.00").and("contain", "not on any deposit");
            cy.contains("button", "Review").click();
            cy.get("[data-confirm-payment]").should("be.visible").and("contain", "Cash").and("contain", "30.00");
            cy.get("[data-confirm-payment] a").should("have.attr", "href").and("include", encodeURIComponent(keys.noDeposit));
            cy.contains("a", "See every payment not on a deposit").should("have.attr", "href").and("match", /\/finance\/payment\/undeposited$/);
        });
        cy.get('#paymentsToConfirm [data-confirm="imported"]').should("not.exist");
        cy.get("#paymentsToConfirm [data-confirm-payment]").should("have.length", 3);
    });

    it("lists the same payments in the preview popup, with totals that reconcile", () => {
        cy.visit(statements);
        cy.get("#DateStart").invoke("val", `${year}-01-01`);
        cy.get("#DateEnd").invoke("val", `${year}-12-31`);
        cy.get("#datetypePayment").check();
        cy.get("#previewReport").click();

        cy.get("#givingPreviewModal").should("be.visible");
        cy.get("#modalStatements").should("have.text", "1");
        cy.get("#modalGifts").should("have.text", "3");
        cy.get("#modalAllocations").should("have.text", "3");
        cy.get("#modalTotal").should("contain", kept);
        cy.get("#modalRecipientsBody tr").should("have.length", 1).and("contain", familyName).and("contain", kept);
        // The anonymous gift is in the CSV; the flagged anonymous one is in neither.
        cy.get("#modalAnonymous").should("be.visible").and("contain", anonymousKept).and("contain", "1 gifts");
        cy.get("#modalCsvReconcile").should("be.visible").and("contain", csvKept);
        cy.get("#modalConfirm").should("be.visible");
        cy.get('#modalConfirm [data-confirm="problem"] [data-confirm-text]').should("contain", "2 payments").and("contain", "55.00").and("contain", "the CSV");
        cy.get('#modalConfirm [data-confirm="problem"] [data-confirm-payment]').should("be.visible").and("have.length", 2);
        cy.contains('#modalConfirm [data-confirm="problem"] [data-confirm-payment]', "Check Payment #4040").should("contain", "40.00");
        cy.contains('#modalConfirm [data-confirm="problem"] [data-confirm-payment]', "Check Payment #7715").should("contain", "15.00");
        cy.contains('#modalConfirm [data-confirm="problem"] [data-confirm-statement]', familyName)
            .find("a").should("have.attr", "href").and("match", new RegExp(`/people/family/${familyId}$`));
        cy.contains('#modalConfirm [data-confirm="problem"] [data-confirm-statement]', "Anonymous")
            .should("not.have.descendants", "a")
            .siblings("[data-confirm-statement-total]").should("contain", "15.00");
        cy.get('#modalConfirm [data-confirm="openDeposit"]').within(() => {
            cy.contains("button", "Review").click();
            cy.get("[data-confirm-payment]").should("be.visible").and("contain", "Credit Card").and("contain", "250.00");
        });
        cy.get('#modalConfirm [data-confirm="noDeposit"] [data-confirm-text]').should("contain", "30.00");
        cy.get('#modalConfirm [data-confirm="noDeposit"] [data-confirm-undeposited]').should("contain", "See every payment not on a deposit")
            .and("have.attr", "href").and("match", /\/finance\/payment\/undeposited$/);
        cy.contains('#modalConfirm [data-confirm="problem"] [data-confirm-payment]', "Check Payment #4040").find("a")
            .should("have.attr", "href").and("include", `/finance/payment/${encodeURIComponent(keys.problem)}`);
    });

    it("names the payments to confirm in one Year-End Giving check", () => {
        cy.visit(`/finance/reports/year-end?year=${year}`);
        cy.get("#yearTotal").should("contain", kept);
        cy.get("#yearConfirm").should("contain", "Payments to Confirm")
            .and("contain", "Left off statements as a problem: 2")
            .and("contain", "On statements, to confirm: 2")
            .and("not.contain", "Imported");
        cy.get("#yearChecklist").should("not.contain", "not on any deposit yet").and("contain", "2 gifts have no giver");
        cy.get("#yearConfirmDetails").should("not.be.visible");
        cy.get("#yearConfirmToggle").click();
        cy.get("#yearConfirmDetails [data-confirm-payment]").should("have.length", 4).and("be.visible");
        cy.get('#yearConfirmDetails [data-confirm="problem"]').should("contain", "Check Payment #4040");
        cy.get('#yearConfirmDetails [data-confirm="openDeposit"]').should("contain", "Credit Card");
        cy.get('#yearConfirmDetails [data-confirm="noDeposit"]').should("contain", "Cash");
        cy.get('#yearConfirmDetails [data-confirm="noDeposit"] [data-confirm-undeposited]').click();
        cy.location("pathname").should("match", /\/finance\/payment\/undeposited$/);
        cy.get("#undepositedPayments_wrapper input[type=search]").type(familyName);
        cy.get(`#undepositedPayments tr[data-group-key="${keys.noDeposit}"]`).should("exist");
    });

    it("gives the same totals in the PDF, the CSV and the emailed statement", () => {
        pageText(`${statements}/download?output=pdf&year=${year}&familyId=${familyId}`).then((text) => {
            expect(text).to.include(kept).and.not.include(withProblem).and.not.include("4040");
        });
        cy.request(`${statements}/download?output=csv&year=${year}&familyId=${familyId}`).then(({ body }) => {
            const rows = String(body).trim().split(/\r?\n/).slice(1).filter((line) => line.includes(familyName));
            expect(rows, "CSV gift rows").to.have.length(3);
            expect(body).to.not.include("4040");
        });
        cy.request(`${statements}/download?output=csv&DateStart=${year}-01-01&DateEnd=${year}-12-31&datetype=Payment`).then(({ body }) => {
            // Sample fields hold no commas, so a plain split reads them.
            const [header, ...rows] = String(body).trim().split(/\r?\n/).map((line) => line.split(",").map((field) => field.replace(/^"|"$/g, "")));
            const amount = header.indexOf("plg_amount");
            const cents = rows.reduce((sum, row) => sum + Math.round(Number(row[amount]) * 100), 0);
            expect(rows, "CSV rows of the year: three family gifts and the anonymous one").to.have.length(4);
            expect(cents, "CSV total matches the preview's CSV Total").to.equal(Math.round(Number(csvKept) * 100));
            expect(String(body)).to.include("7720").and.not.include("7715").and.not.include("4040");
        });

        mailpit("messages?limit=200").then(({ body }) => {
            const knownIds = body.messages.map((message) => message.ID);
            cy.visit(`/people/family/${familyId}`);
            cy.get('form[action$="/giving-statements/email"]')
                .filter(`:has(input[name="year"][value="${year}"])`)
                .find('input[name="csrf_token"]')
                .invoke("val")
                .then((token) => cy.request({
                    method: "POST", url: `${statements}/email`, form: true, followRedirect: false,
                    body: { familyId, year, csrf_token: token },
                }))
                .its("headers.location").should("include", `TaxEmailSent=${year}`);
            newStatementEmail(knownIds).then((text) => {
                expect(text).to.include(kept).and.not.include(withProblem).and.not.include("4040");
            });
        });
    });

    it("leaves the Canadian checks seeing the flagged payment and the payment on no deposit", () => {
        cy.visit(`${statements}?preview=1&year=${year}&familyId=${familyId}`);
        cy.get("#previewTotal").should("contain", kept);

        ["sChurchCountry", "sCurrencySymbol"].forEach((key) => cy.getSystemConfig(key).then((value) => {
            saved[key] = value;
        }));
        cy.setSystemConfig("sChurchCountry", "CA");
        cy.setSystemConfig("sCurrencySymbol", "$");
        cy.freshAdminFormLogin({ enabled: true });
        cy.visit(`${statements}?template=canadian`);
        cy.get("#calendarYear").clear().type(String(year));
        cy.get("#canadianFamily").select(String(familyId));
        cy.get("#canadianReview").click();
        cy.get(`#canadianReportForm fieldset[data-family-id="${familyId}"]`)
            .should("contain", "4 gifts totaling")
            .and("contain", withProblem)
            .and("contain", "A payment is marked as a problem.")
            .and("contain", "A credit card or bank draft payment is in a deposit that is not closed yet.");

        cy.visit(`/finance/receipts/import?familyId=${familyId}&year=${year}`);
        cy.get('input[name="payments[]"]').should("have.length", 4);
    });
});

describe("Treasurer keeps a flagged payment off the statements", () => {
    const year = 2004;
    const run = `${Date.now()}`.slice(-6);
    const familyName = `FlaggedSpec${run}`;
    const keys = {};
    const depositIds = {};
    let familyId;
    let fyId;

    const split = (...funds) => JSON.stringify(funds.map(([FundID, Amount]) => ({ FundID, Amount, NonDeductible: 0, Comment: "" })));
    const payment = (fields) => ({ type: "Payment", iMethod: "CHECK", FYID: fyId, FamilyID: String(familyId), ...fields });
    const addPayment = (name, fields) =>
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", payment(fields), 200).then(({ body }) => {
            keys[name] = body.groupKey;
        });
    const editPayment = (name, fields) => cy.makePrivateAdminAPICall("PUT", `/api/payments/${encodeURIComponent(keys[name])}`, payment(fields), 200);
    const deposit = (name, date) =>
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: `${familyName} ${name}`, depositDate: date }, 200).then(({ body }) => {
            depositIds[name] = body.Id;
        });
    const problemList = (container) => `${container} [data-confirm="problem"]`;

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${year}-06-01`, null, 200).then(({ body }) => {
            fyId = body.fyId;
        });
        cy.makePrivateAdminAPICall("POST", "/api/families", {
            family: { name: familyName, address1: "14 Sample Lane", city: "Sample City", state: "MI", zip: "48000", country: "US" },
            members: [{ firstName: "Flagged", lastName: familyName, roleId: 1, gender: 2, email: `flagged.${run}@example.com` }],
        }, 201).then(({ body }) => {
            familyId = body.family.id;
        });
        deposit("inPeriod", `${year}-06-01`);
        deposit("nextYear", `${year + 1}-01-15`);
        cy.then(() => {
            addPayment("clean", { Date: `${year}-06-01`, iMethod: "CASH", DepositID: depositIds.inPeriod, FundSplit: split(["1", 100]) });
            addPayment("refunded", { Date: `${year}-06-01`, iCheckNo: "5101", DepositID: depositIds.inPeriod, FundSplit: split(["1", 60]) });
            addPayment("split", { Date: `${year}-06-01`, iCheckNo: "5102", DepositID: depositIds.inPeriod, FundSplit: split(["1", 50]) });
            addPayment("noDeposit", { Date: `${year}-07-01`, iCheckNo: "5103", FundSplit: split(["1", 35]) });
            addPayment("nextYear", { Date: `${year}-12-20`, iCheckNo: "5104", DepositID: depositIds.nextYear, FundSplit: split(["1", 45]) });
        });
        cy.then(() => ["refunded", "split", "noDeposit", "nextYear"].forEach((name) => flagAsProblem(keys[name])));
    });
    beforeEach(() => cy.setupAdminSession());
    after(() => {
        cy.then(() => Object.values(keys).forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404])));
        cy.then(() => Object.values(depositIds).forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404])));
        cy.then(() => familyId && cy.cleanupFamilies([familyId]));
    });

    it("keeps a payment flagged when its funds are changed", () => {
        editPayment("refunded", { Date: `${year}-06-01`, iCheckNo: "5101", DepositID: depositIds.inPeriod, FundSplit: split(["2", 60]) });
        editPayment("split", { Date: `${year}-06-01`, iCheckNo: "5102", DepositID: depositIds.inPeriod, FundSplit: split(["1", 30], ["2", 20]) });

        cy.visit(`${statements}?preview=1&year=${year}&familyId=${familyId}`);
        cy.get("#previewGifts").should("have.text", "1");
        cy.get("#previewTotal").should("contain", "100.00");
        cy.get(problemList("#paymentsToConfirm")).within(() => {
            cy.get("[data-confirm-text]").should("contain", "4 payments").and("contain", "190.00");
            cy.get("[data-confirm-payment]").should("have.length", 5);
            cy.contains("[data-confirm-payment]", "#5101").should("contain", "New Building Fund").and("contain", "60.00");
            cy.contains("[data-confirm-payment]", "#5102").should("exist");
        });
        cy.request(`${statements}/download?output=csv&year=${year}&familyId=${familyId}`).then(({ body }) => {
            expect(String(body)).to.not.include("5101").and.not.include("5102");
        });
    });

    it("names every flagged payment of the period once in a Deposit Date preview", () => {
        cy.visit(`${statements}?preview=1&DateStart=${year}-01-01&DateEnd=${year}-12-31&datetype=Deposit&familyId=${familyId}`);
        cy.get("#previewGifts").should("have.text", "1");
        cy.get("#previewTotal").should("contain", "100.00");
        cy.get("#undepositedWarning").should("not.exist");
        cy.get(problemList("#paymentsToConfirm")).within(() => {
            cy.get("[data-confirm-text]").should("contain", "4 payments").and("contain", "190.00").and("not.contain", "Payment Date");
            cy.get("[data-confirm-statement-total]").should("have.length", 1).and("contain", "190.00");
            cy.contains("[data-confirm-payment]", "#5103").should("contain", "35.00");
            cy.contains("[data-confirm-payment]", "#5104").should("contain", "45.00");
        });
    });
});

describe("Treasurer keeps a split payment with one flagged fund row off the statements", () => {
    const year = 2007;
    const run = `${Date.now()}`.slice(-6);
    const familyName = `SplitFlag${run}`;
    const keys = {};
    let depositId;
    let familyId;
    let fyId;

    const split = (...funds) => JSON.stringify(funds.map(([FundID, Amount]) => ({ FundID, Amount, NonDeductible: 0, Comment: "" })));
    const payment = (fields) => ({ type: "Payment", FYID: fyId, FamilyID: String(familyId), Date: `${year}-05-01`, DepositID: depositId, ...fields });
    const addPayment = (name, fields) =>
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", payment(fields), 200).then(({ body }) => {
            keys[name] = body.groupKey;
        });
    const legacy = (FundSplit) => payment({ iMethod: "CHECK", iCheckNo: "5201", FundSplit });
    const expectOnlyCleanGiftOnStatements = () => {
        cy.visit(`${statements}?preview=1&year=${year}&familyId=${familyId}`);
        cy.get("#previewGifts").should("have.text", "1");
        cy.get("#previewTotal").should("contain", "100.00");
        cy.get(`#paymentsToConfirm [data-confirm="problem"]`).within(() => {
            cy.get("[data-confirm-text]").should("contain", "1 payment").and("contain", "100.00");
            cy.get("[data-confirm-payment]").should("have.length", 2);
        });
        cy.request(`${statements}/download?output=csv&year=${year}&familyId=${familyId}`).then(({ body }) => {
            expect(String(body)).to.not.include("5201");
        });
    };

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${year}-06-01`, null, 200).then(({ body }) => {
            fyId = body.fyId;
        });
        cy.makePrivateAdminAPICall("POST", "/api/families", {
            family: { name: familyName, address1: "14 Sample Lane", city: "Sample City", state: "MI", zip: "48000", country: "US" },
            members: [{ firstName: "Split", lastName: familyName, roleId: 1, gender: 2, email: `split.flag.${run}@example.com` }],
        }, 201).then(({ body }) => {
            familyId = body.family.id;
        });
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: familyName, depositDate: `${year}-05-01` }, 200).then(({ body }) => {
            depositId = body.Id;
        });
        cy.then(() => {
            addPayment("clean", { iMethod: "CASH", FundSplit: split(["1", 100]) });
            addPayment("legacy", { iMethod: "CHECK", iCheckNo: "5201", FundSplit: split(["1", 40], ["2", 60]) });
        });
        cy.then(() => flagFundRow(keys.legacy, 1));
    });
    beforeEach(() => cy.setupAdminSession());
    after(() => {
        cy.then(() => Object.values(keys).forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404])));
        cy.then(() => depositId && cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, [200, 404]));
        cy.then(() => familyId && cy.cleanupFamilies([familyId]));
    });

    it("leaves the whole payment off and lists it whole to confirm", () => {
        expectOnlyCleanGiftOnStatements();
    });

    it("gives the same totals after the payment is saved again and after its funds change", () => {
        cy.makePrivateAdminAPICall("PUT", `/api/payments/${encodeURIComponent(keys.legacy)}`, legacy(split(["1", 40], ["2", 60])), 200);
        expectOnlyCleanGiftOnStatements();
        cy.makePrivateAdminAPICall("PUT", `/api/payments/${encodeURIComponent(keys.legacy)}`, legacy(split(["1", 60], ["2", 40])), 200);
        expectOnlyCleanGiftOnStatements();
    });
});

describe("Treasurer downloads the CSV when every donor gift is flagged", () => {
    const year = 2009;
    const run = `${Date.now()}`.slice(-6);
    const familyName = `CsvOnly${run}`;
    const keys = {};
    let familyId;

    const addPayment = (name, fields) =>
        cy
            .makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                type: "Payment", iMethod: "CASH", Date: `${year}-04-01`,
                FundSplit: JSON.stringify([{ FundID: "1", Amount: fields.amount, NonDeductible: 0, Comment: "" }]),
                ...fields,
            }, 200)
            .then(({ body }) => {
                keys[name] = body.groupKey;
            });

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/families", {
            family: { name: familyName, address1: "18 Sample Lane", city: "Sample City", state: "MI", zip: "48000", country: "US" },
            members: [{ firstName: "Csv", lastName: familyName, roleId: 1, gender: 2, email: `csv.only.${run}@example.com` }],
        }, 201).then(({ body }) => {
            familyId = body.family.id;
        });
        cy.then(() => {
            addPayment("flagged", { amount: 50, iMethod: "CHECK", iCheckNo: "5909", FamilyID: String(familyId) });
            addPayment("anonymous", { amount: 12, FamilyID: null });
        });
        cy.then(() => flagAsProblem(keys.flagged));
    });
    beforeEach(() => cy.setupAdminSession());
    after(() => {
        cy.then(() => Object.values(keys).forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404])));
        cy.then(() => familyId && cy.cleanupFamilies([familyId]));
    });

    it("offers the CSV of the anonymous gift and no PDF in Year-End Giving", () => {
        cy.visit(`/finance/reports/year-end?year=${year}`);
        cy.get("#yearEmpty").should("not.exist");
        cy.get("#yearPdf").should("not.exist");
        cy.get("#yearCsv").should("be.visible").and("have.attr", "href").and("include", "/finance/reports/giving-statements/download?output=csv");
        cy.request(`${statements}/download?output=csv&DateStart=${year}-01-01&DateEnd=${year}-12-31`).then(({ body }) => {
            expect(String(body)).to.include("12.00").and.not.include("5909");
        });
    });
});

describe("Treasurer confirms anonymous payments before the year closes", () => {
    const year = 2006;
    const run = `${Date.now()}`.slice(-6);
    const familyName = `AnonConfirmSpec${run}`;
    const keys = {};
    const depositIds = {};
    let familyId;

    const addPayment = (name, fields) =>
        cy
            .makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                type: "Payment", iMethod: "CASH", FamilyID: null,
                FundSplit: JSON.stringify([{ FundID: "1", Amount: fields.amount, NonDeductible: 0, Comment: "" }]),
                ...fields,
            }, 200)
            .then(({ body }) => {
                keys[name] = body.groupKey;
            });

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/families", {
            family: { name: familyName, address1: "16 Sample Lane", city: "Sample City", state: "MI", zip: "48000", country: "US" },
            members: [{ firstName: "Anon", lastName: familyName, roleId: 1, gender: 2, email: `anon.${run}@example.com` }],
        }, 201).then(({ body }) => {
            familyId = body.family.id;
        });
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "CreditCard", depositComment: `${familyName} card`, depositDate: `${year}-05-01` }, 200).then(({ body }) => {
            depositIds.card = body.Id;
        });
        cy.then(() => {
            addPayment("family", { Date: `${year}-03-01`, amount: 30, FamilyID: String(familyId) });
            addPayment("anonymousCash", { Date: `${year}-04-01`, amount: 12 });
            addPayment("anonymousCard", { Date: `${year}-05-01`, amount: 18, iMethod: "CREDITCARD", DepositID: depositIds.card });
        });
    });
    beforeEach(() => cy.setupAdminSession());
    after(() => {
        cy.then(() => Object.values(keys).forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404])));
        cy.then(() => Object.values(depositIds).forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404])));
        cy.then(() => familyId && cy.cleanupFamilies([familyId]));
    });

    it("lists anonymous payments on no deposit or in an open deposit under Anonymous", () => {
        cy.visit(`/finance/reports/year-end?year=${year}`);
        cy.get("#yearConfirm").should("contain", "On statements, to confirm: 1").and("contain", "Anonymous, in the CSV, to confirm: 2");
        cy.get("#yearConfirmToggle").click();
        cy.get('#yearConfirmDetails [data-confirm="noDeposit"]').within(() => {
            cy.get("[data-confirm-text]").should("contain", "1 payment").and("contain", "1 anonymous payment").and("contain", "12.00").and("contain", "in the CSV and on no statement");
            cy.get("[data-confirm-statement]").should("have.length", 2).and("contain", familyName).and("contain", "Anonymous");
            cy.contains("[data-confirm-statement]", "Anonymous").should("not.have.descendants", "a").siblings("[data-confirm-statement-total]").should("contain", "12.00");
        });
        cy.get('#yearConfirmDetails [data-confirm="openDeposit"]').within(() => {
            cy.get("[data-confirm-text]").should("contain", "1 anonymous credit card or bank draft payment").and("contain", "18.00").and("not.contain", "on the statements");
            cy.get("[data-confirm-statement]").should("have.text", "Anonymous");
            cy.get("[data-confirm-payment]").should("contain", "Credit Card").and("contain", "18.00");
        });
        cy.get("#yearConfirmDetails [data-confirm-payment]").should("have.length", 3);
    });

    it("lists the same anonymous payments in the preview popup", () => {
        cy.visit(statements);
        cy.get("#DateStart").invoke("val", `${year}-01-01`);
        cy.get("#DateEnd").invoke("val", `${year}-12-31`);
        cy.get("#datetypePayment").check();
        cy.get("#previewReport").click();
        cy.get("#givingPreviewModal").should("be.visible");
        cy.get("#modalAnonymous").should("contain", "30.00");
        cy.get('#modalConfirm [data-confirm="noDeposit"] [data-confirm-text]').should("contain", "1 anonymous payment").and("contain", "12.00");
        cy.get('#modalConfirm [data-confirm="openDeposit"]').within(() => {
            cy.contains("button", "Review").click();
            cy.contains("[data-confirm-statement]", "Anonymous").siblings("[data-confirm-statement-total]").should("contain", "18.00");
        });
    });
});

describe("Treasurer sees a year whose only gift is anonymous and on no deposit", () => {
    const year = 2001;
    let key;

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment", iMethod: "CASH", FamilyID: null, Date: `${year}-08-01`,
            FundSplit: JSON.stringify([{ FundID: "1", Amount: 14, NonDeductible: 0, Comment: "" }]),
        }, 200).then(({ body }) => {
            key = body.groupKey;
        });
    });
    beforeEach(() => cy.setupAdminSession());
    after(() => {
        cy.then(() => key && cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
    });

    it("warns in Year-End Giving, keeps the gift in the CSV and makes no donor statement", () => {
        cy.visit(`/finance/reports/year-end?year=${year}`);
        cy.get("#yearConfirm").should("contain", "Anonymous, in the CSV, to confirm: 1").and("not.contain", "On statements").find(".avatar").should("have.class", "bg-warning");
        cy.get("#yearConfirmToggle").click();
        cy.get('#yearConfirmDetails [data-confirm="noDeposit"]').within(() => {
            cy.get("[data-confirm-statement]").should("have.text", "Anonymous");
            cy.get("[data-confirm-payment]").should("have.length", 1).and("contain", "14.00");
        });

        cy.visit(`${statements}?preview=1&year=${year}`);
        cy.get("#previewStatements").should("have.text", "0");
        cy.get("#previewAnonymous").should("contain", "14.00");
        cy.request(`${statements}/download?output=csv&year=${year}`).then(({ body }) => {
            expect(String(body)).to.include("14.00");
        });
    });
});
