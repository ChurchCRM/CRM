import { clearTestExpenses } from "../../../support/expense-fixtures";
import { stripBasePath } from "../../../support/urls";

const base = "/finance/expenses";
const reference = `Expense UI ${Date.now()}`;
const category = `UI Category ${Date.now()}`;
const payee = "=Example Venue";

// A 6 MB JPEG carrying an EXIF block, the shape of a phone photo with a location in it.
const phonePhoto = () => cy.window().then((win) => {
    const canvas = win.document.createElement("canvas");
    canvas.width = 2400;
    canvas.height = 3200;
    canvas.getContext("2d").fillRect(100, 100, 2000, 2800);
    const jpeg = Cypress.Buffer.from(canvas.toDataURL("image/jpeg").split(",")[1], "base64");
    const segment = (marker, data) => Cypress.Buffer.concat([
        Cypress.Buffer.from([0xff, marker, (data.length + 2) >> 8, (data.length + 2) & 0xff]), data,
    ]);
    const exif = segment(0xe1, Cypress.Buffer.from("Exif\0\0II*\0\x08\0\0\0\0\0GPS-LOCATION", "latin1"));
    const padding = Array(100).fill(segment(0xfe, Cypress.Buffer.alloc(65000, 32)));
    return Cypress.Buffer.concat([jpeg.subarray(0, 2), exif, ...padding, jpeg.subarray(2)]);
});
const reference2 = `Receipt UI ${Date.now()}`;

describe("Recording and finding expenses", () => {
    let categoryId;

    beforeEach(() => clearTestExpenses(reference, category));
    after(() => {
        clearTestExpenses(reference2);
        clearTestExpenses(reference, category);
    });

    it("keeps the receipt with the expense, from a phone-width window", () => {
        cy.viewport(390, 844);
        cy.setupFinanceOnlySession();
        cy.visit(`${base}/new`);
        cy.get("#expense-payee").type("Hardware Store");
        cy.get("#expense-categoryId").select("1");
        cy.get("#expense-fundId").select("1");
        cy.get("#expense-amount").type("9.99");
        cy.get("#expense-reference").type(reference2);

        // Bytes that are not what the name claims are refused and the form is kept.
        cy.get("#expense-receipt-files").selectFile({
            contents: Cypress.Buffer.from("plain text"), fileName: "receipt.pdf", mimeType: "application/pdf",
        });
        cy.contains("button", /^Save$/).click();
        cy.get("#expense-receipts-problem").should("contain.text", "receipt.pdf is not a JPEG, PNG, WebP or PDF file.");
        cy.get("#expense-payee").should("have.value", "Hardware Store");
        cy.get("#expense-amount").should("have.value", "9.99");

        phonePhoto().then((photo) => {
            expect(photo.length).to.be.greaterThan(6 * 1024 * 1024);
            cy.get("#expense-receipt-files").selectFile({ contents: photo, fileName: "IMG_0001.jpeg", mimeType: "image/jpeg" });
        });
        cy.get("#expense-receipt-files").should(($input) => {
            expect($input[0].files[0].name).to.equal("IMG_0001.jpg");
        });
        cy.contains("button", /^Save$/).click();
        cy.location("pathname").should("match", /\/finance\/expenses\/\d+$/);
        cy.get("#expense-receipts img").should(($img) => expect($img[0].naturalHeight).to.equal(1600));
        cy.get("#expense-receipts img").invoke("attr", "src").then((src) => {
            cy.request({ url: stripBasePath(src), encoding: "binary" }).then(({ body, headers }) => {
                expect(headers["content-type"]).to.include("image/jpeg");
                expect(headers["cache-control"]).to.equal("private, no-store");
                expect(body.length).to.be.lessThan(2 * 1024 * 1024);
                expect(body).not.to.include("Exif").and.not.include("GPS-LOCATION");
            });
        });

        // A PDF beside the photo.
        cy.get("#expense-receipt-files").selectFile({
            contents: Cypress.Buffer.from("%PDF-1.4\n%%EOF\n"), fileName: "invoice.pdf", mimeType: "application/pdf",
        });
        cy.contains("button", "Add Receipt").click();
        cy.get("#expense-receipts").contains("a", "invoice.pdf").invoke("attr", "href").then((href) => {
            cy.request(stripBasePath(href)).its("headers.content-type").should("include", "application/pdf");
        });
        cy.get("#expense-history").should("contain.text", "Receipt added").and("contain.text", "invoice.pdf");

        cy.get("#expense-receipts").contains("li", "invoice.pdf").contains("button", "Remove").click();
        cy.get(".bootbox").contains("button", "Yes").click();
        cy.get("#expense-receipts").should("not.contain.text", "invoice.pdf");
        cy.get("#expense-history").should("contain.text", "Receipt removed");

        cy.visit(`${base}?q=${encodeURIComponent(reference2)}`);
        cy.get("#expense-list tbody tr").should("have.length", 1);
        cy.get("#expense-no-receipt").check();
        cy.contains("button", "Apply Filters").click();
        cy.contains("No expenses match these filters.").should("be.visible");
    });

    it("refuses an oversized file before sending, naming the limit", () => {
        cy.setupFinanceOnlySession();
        cy.visit(`${base}/new`);
        cy.get("#expense-payee").type("Hardware Store");
        cy.get("#expense-receipt-files").selectFile({
            contents: Cypress.Buffer.alloc(6 * 1024 * 1024, 32), fileName: "scan.pdf", mimeType: "application/pdf",
        });
        cy.get("#expense-receipts-problem").should("contain.text", "scan.pdf is larger than the limit of");
        cy.get("#expense-receipt-files").should(($input) => expect($input[0].files).to.have.length(0));
        cy.get("#expense-payee").should("have.value", "Hardware Store");
    });

    it("hides the menu link and refuses every expenses page without Finance", () => {
        cy.setupNoFinanceSession();
        cy.visit("/people/dashboard");
        cy.get('a[href$="/finance/expenses"]').should("not.exist");
        for (const path of ["", "/new", "/categories", "/1", "/1/edit", "/export"]) {
            cy.visit(`${base}${path}`, { failOnStatusCode: false });
            cy.location("pathname").should("include", "/v2/access-denied");
        }
    });

    it("records a paid bill, exports the filtered list and deactivates a used category", () => {
        cy.setupFinanceOnlySession();
        cy.visit(base);
        cy.get('a[href$="/finance/expenses"]').should("exist");
        cy.contains("a", "Expense Categories").click();
        cy.get("#category-name-new").type(category);
        cy.get("#category-fund-new").select("2");
        cy.get("#category-name-new").closest("form").contains("button", "Add").click();
        cy.contains("summary", category).should("contain.text", "New Building Fund");
        cy.visit(base);

        cy.contains("a", "Record Expense").click();
        cy.get("#expense-payee").type(payee);
        cy.get("#expense-date").clear().type("2026-06-15");
        cy.get("#expense-categoryId").select(category).invoke("val").then((id) => {
            categoryId = Number(id);
        });
        cy.get("#expense-fundId").should("have.value", "2").select("1");
        cy.get("#expense-description").type("Meeting room");
        cy.get("#expense-method").select("CHECK");
        cy.get("#expense-reference").type(reference);
        cy.get("#expense-amount").type("0");
        cy.contains("button", /^Save$/).click();
        cy.get("#expense-amount-error").should("be.visible");
        cy.get("#expense-amount").clear().type("12.50");
        cy.contains("button", /^Save$/).click();
        cy.location("pathname").should("match", /\/finance\/expenses\/\d+$/);
        cy.contains("dd", payee).should("be.visible");
        cy.contains("dd", "General Fund").should("be.visible");
        cy.contains("dd", reference).should("be.visible");

        cy.contains("a", /^Edit$/).click();
        cy.get("#expense-amount").clear().type("14.50");
        cy.contains("button", /^Save$/).click();
        cy.get("#expense-history").should("contain.text", "Expense edited").and("contain.text", "12.50").and("contain.text", "14.50");

        cy.visit(base);
        cy.get("#expense-search").type(reference);
        cy.contains("button", "Apply Filters").click();
        cy.get("#expense-total").should("contain.text", "14.50");
        cy.get("#expense-list tbody tr").should("have.length", 1).and("contain.text", payee);
        cy.contains("a", "Export CSV").invoke("prop", "href").then((href) => {
            cy.downloadExport(href).then(({ headers, body }) => {
                expect(headers["content-type"]).to.include("text/csv");
                const rows = body.trim().split(/\r?\n/);
                expect(rows).to.have.length(2);
                expect(rows[1]).to.include("\t=Example Venue");
                expect(rows[1]).to.include(reference);
            });
        });

        cy.get("#expense-list").contains("a", payee).click();
        cy.contains("summary", "Cancel Expense").click();
        cy.get("#expense-cancel-reason").type("Recorded on the wrong bill");
        cy.contains("button", "Cancel Expense").click();
        cy.get("#expense-history").should("contain.text", "Recorded on the wrong bill");

        cy.visit(`${base}/categories`);
        cy.contains("summary", category).click().parent().within(() => {
            cy.contains("button", "Delete").click();
        });
        cy.get(".bootbox").contains("button", "Yes").click();
        cy.get("#expense-category-problem").should("contain.text", "This category has expenses");
        cy.contains("summary", category).parent().within(() => {
            cy.get('input[name="active"]').uncheck();
            cy.contains("button", "Save Changes").click();
        });
        cy.contains("summary", category).should("contain.text", "Inactive");
        cy.visit(`${base}/new`);
        cy.get("#expense-categoryId option").should("not.contain.text", category);
        cy.then(() => cy.makePrivateFinanceOnlyAPICall("POST", "/api/expenses", {
            payee, date: "2026-06-15", amount: "1.00", categoryId, fundId: 1, reference,
        }, 400)).its("body.errors").should("have.property", "categoryId");
    });
});

describe("Paying someone back", () => {
    const marker = `Expense request UI ${Date.now()}`;
    const requester = `Uireq${Date.now()}`;
    const selfApproval = "bExpenseAllowSelfApproval";
    const requesterIds = [];
    let allowSelf;

    const fillRequest = (name) => {
        cy.visit(`${base}/new`);
        cy.get("#expense-is-request").check();
        cy.get("#expense-payee").should("not.be.visible").and("be.disabled");
        cy.get("#expense-method").should("not.be.visible");
        cy.get("#expense-personId").siblings(".ts-wrapper").find("input").type(name);
        cy.get("#expense-personId-ts-dropdown .option", { timeout: 10000 }).contains(name).click();
        cy.get("#expense-date").clear().type("2026-06-18");
        cy.get("#expense-amount").type("33.21");
        cy.get("#expense-categoryId").select("Food and Hospitality");
        cy.get("#expense-fundId").select("1");
        cy.get("#expense-payTo").type("Check by mail");
        cy.get("#expense-description").type(marker);
        cy.get("#expense-receipt-files").selectFile({
            contents: Cypress.Buffer.from("%PDF-1.4\n%%EOF\n"), fileName: "groceries.pdf", mimeType: "application/pdf",
        });
        cy.contains("button", /^Save$/).click();
        cy.location("pathname").should("match", /\/finance\/expenses\/\d+$/);
    };
    const queueRow = (tab) => {
        cy.visit(base);
        cy.get(`#expense-tab-${tab}`).click();
        return cy.contains("#expense-queue tbody tr", marker);
    };

    before(() => {
        cy.getSystemConfig(selfApproval).then((value) => { allowSelf = value; });
        cy.setSystemConfig(selfApproval, "0");
        cy.makePrivateAdminAPICall("POST", "/api/persons", { person: { firstName: requester, lastName: "Example" } }, 201)
            .then(({ body }) => requesterIds.push(body.person.id));
    });

    after(() => {
        cy.restoreSystemConfig(selfApproval, allowSelf);
        clearTestExpenses(marker);
        cy.then(() => cy.cleanupPeople(requesterIds));
    });

    it("takes a request from review to payment, with a correction on the way", () => {
        cy.setupFinanceOnlySession({ forceLogin: true });
        fillRequest(requester);
        cy.get("#expense-details").should("contain.text", requester).and("contain.text", "Waiting for Finance").and("contain.text", "Check by mail");
        cy.get("#expense-receipts").should("contain.text", "groceries.pdf");
        cy.get("#expense-receipt-files, [data-remove-receipt]").should("not.exist");

        queueRow("review").contains("a", "Review").click();
        cy.contains("summary", "Send Back").click();
        cy.get("#expense-return-reason").type("Please check the amount");
        cy.contains("button", "Send Back").click();
        cy.get("#expense-history").should("contain.text", "Please check the amount");
        cy.get("[data-remove-receipt]").should("be.visible");
        cy.get("#expense-receipt-files").selectFile({
            contents: Cypress.Buffer.from("%PDF-1.4\n%%EOF\n"), fileName: "second-page.pdf", mimeType: "application/pdf",
        });
        cy.contains("button", "Add Receipt").click();
        cy.get("#expense-receipts").should("contain.text", "second-page.pdf");
        cy.contains("a", "Correct and Send Again").click();
        cy.get("#expense-requester").should("contain.text", requester);
        cy.get("#expense-amount").clear().type("32.10");
        cy.contains("button", "Send Again").click();
        cy.get("#expense-details").should("contain.text", "32.10").and("contain.text", "Waiting for Finance");

        cy.get("#expense-approve-fund").select("2");
        cy.contains("button", /^Approve$/).click();
        cy.get("#expense-details").should("contain.text", "Approved").and("contain.text", "New Building Fund");

        queueRow("pay").contains("a", "Pay").click();
        cy.get("#expense-pay-date").invoke("val").should("match", /^\d{4}-\d{2}-\d{2}$/);
        cy.get("#expense-pay-method").select("CHECK");
        cy.get("#expense-pay-reference").type("Check 204");
        cy.contains("button", "Record Payment").click();
        cy.get("#expense-details").should("contain.text", "Paid").and("contain.text", "Check 204");
        cy.contains("summary", "Undo Payment").should("be.visible");
        for (const tab of ["review", "pay"]) {
            cy.visit(`${base}?tab=${tab}`);
            cy.get(".page-body, #main-content").should("not.contain.text", marker);
        }
    });

    it("warns about another expense with the same amount and date, and shows the waiting count", () => {
        cy.setupFinanceOnlySession({ forceLogin: true });
        fillRequest(requester);
        cy.get("[data-expense-duplicate]").should("not.exist");
        fillRequest(requester);
        cy.get("[data-expense-duplicate]").should("have.length", 1).and("contain.text", requester);

        cy.get("#expensesWaiting").should("not.have.class", "d-none").invoke("text").then((badge) => {
            cy.visit(base);
            cy.get("#expense-tabs .badge").then(($badges) => {
                const total = [...$badges].reduce((sum, element) => sum + Number(element.textContent), 0);
                expect(total).to.equal(Number(badge));
            });
        });
    });

    it("does not let someone in Finance decide their own request", () => {
        cy.setupFinanceOnlySession({ forceLogin: true });
        fillRequest("Financeonly");
        cy.get("#expense-own-request").should("be.visible");
        cy.get("#expense-approve").should("not.exist");
        cy.contains("summary", "Decline").should("not.exist");
        cy.contains("summary", "Cancel Expense").should("be.visible");
    });
});
