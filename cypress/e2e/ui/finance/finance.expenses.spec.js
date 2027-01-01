import { clearTestExpenses } from "../../../support/expense-fixtures";

const base = "/finance/expenses";
const reference = `Expense UI ${Date.now()}`;
const category = `UI Category ${Date.now()}`;
const payee = "=Example Venue";

describe("Recording and finding expenses", () => {
    let categoryId;

    beforeEach(() => clearTestExpenses(reference, category));
    after(() => clearTestExpenses(reference, category));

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
            cy.request(href).then(({ headers, body }) => {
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

    it("keeps stored values untranslated while translating headers in non-English CSV exports", () => {
        const ref = `Expense Locale ${Date.now()}`;
        const storedPayee = "Events";
        let originalLanguage;

        cy.getSystemConfig("sLanguage").then((value) => {
            originalLanguage = value;
        });
        cy.setupFinanceOnlySession();
        cy.then(() => cy.makePrivateFinanceOnlyAPICall("POST", "/api/expenses", {
            payee: storedPayee,
            date: "2026-06-15",
            amount: "10.00",
            categoryId: 1,
            fundId: 1,
            reference: ref,
        }, 201));
        cy.setSystemConfig("sLanguage", "fr_FR");

        cy.request(`${base}/export?q=${encodeURIComponent(ref)}`).then(({ headers, body }) => {
            expect(headers["content-type"]).to.include("text/csv");
            const rows = body.trim().split(/\r?\n/);
            expect(rows).to.have.length(2);
            expect(rows[0]).to.include("Catégorie");
            expect(rows[0]).to.include("Fonds");
            expect(rows[0]).to.include("Montant");
            expect(rows[1]).to.include(storedPayee);
            expect(rows[1]).to.not.include("Evénements");
        }).then(() => {
            if (originalLanguage !== undefined) {
                cy.restoreSystemConfig("sLanguage", originalLanguage);
            }
            clearTestExpenses(ref);
        });
    });
});
