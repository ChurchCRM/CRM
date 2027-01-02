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
        cy.get("#expense-reason").type("Recorded on the wrong bill");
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
