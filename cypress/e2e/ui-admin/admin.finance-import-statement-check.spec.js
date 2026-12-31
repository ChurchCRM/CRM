/// <reference types="cypress" />

// An administrator imports a past year of giving, then checks that year's statements (#13437).
// Imported payments are never on a deposit: the preview and Year-End Giving count them in one
// line instead of listing each one to confirm.
const year = 2002;

before(() => cy.useChurchTimeZone());
after(() => cy.useHostTimeZone());

describe("Admin checks an imported year before sending statements", () => {
    const run = `${Date.now()}`.slice(-6);
    const familyName = `ImportedYear${run}`;
    const fileName = `imported-year-${run}.csv`;
    let familyId;

    const submit = (action = "next") => {
        cy.get(`button[name="action"][value="${action}"]`).click();
        cy.wait("@financeImport").its("response.statusCode").should("eq", 303);
    };

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/families", {
            family: { name: familyName, address1: "16 Sample Lane", city: "Sample City", state: "MI", zip: "48000", country: "US" },
            members: [{ firstName: "Imported", lastName: familyName, roleId: 1, gender: 2 }],
        }, 201).then(({ body }) => {
            familyId = body.family.id;
        });
    });
    beforeEach(() => {
        cy.setupAdminSession();
        cy.intercept("POST", "**/admin/import/finance").as("financeImport");
    });
    const removeBatches = () => {
        cy.visit("/admin/import/batches");
        cy.get("body").then(($body) => {
            const rows = $body.find("#importBatches tbody tr[data-batch-id]").filter((_, row) => row.querySelector("th")?.textContent.trim() === fileName);
            if (rows.length > 0) {
                cy.wrap(rows.first()).contains("Check Import").click();
                cy.contains("button", "Remove Import Batch").click();
                cy.get(".bootbox-confirm .bootbox-accept").click();
                cy.location("pathname").should("match", /\/admin\/import\/batches$/);
                removeBatches();
            }
        });
    };
    after(() => {
        cy.setupAdminSession();
        removeBatches();
        cy.then(() => familyId && cy.cleanupFamilies([familyId]));
    });

    it("counts the imported payments in one line on the preview and on Year-End Giving", () => {
        cy.visit("/admin/import/finance");
        cy.get('input[name="mode"][value="Payment"]').check();
        submit();
        cy.get("#finance-import-file").selectFile({
            contents: Cypress.Buffer.from([
                "Family Name,Date,Amount,Fund,Check Number,Note",
                `${familyName},${year}-02-12,45,General Fund,801,`,
                `${familyName},${year}-08-20,55,General Fund,,`,
            ].join("\n")),
            fileName,
            mimeType: "text/csv",
        });
        submit();
        submit();
        submit();
        cy.get("#finance-fund-0").select("1");
        submit();
        submit("commit");
        cy.get('#finance-import-counts [data-count="imported"]').should("have.text", "2");

        cy.visit(`/finance/reports/giving-statements?preview=1&year=${year}&familyId=${familyId}`);
        cy.get("#previewTotal").should("contain", "100.00");
        cy.get('#paymentsToConfirm [data-confirm="imported"] [data-confirm-text]')
            .should("contain", "2 imported payments")
            .and("contain", "100.00")
            .and("contain", "They are on the statements");
        cy.get("#paymentsToConfirm [data-confirm-payment]").should("not.exist");
        cy.get('#paymentsToConfirm [data-confirm="noDeposit"]').should("not.exist");

        cy.visit(`/finance/reports/year-end?year=${year}`);
        cy.get("#yearConfirm").should("contain", "Imported, on no deposit: 2").and("not.contain", "to confirm");
        cy.get("#yearConfirm .avatar").should("have.class", "bg-blue-lt");

        cy.visit(`/finance/payment/undeposited?from=${year}-01-01&to=${year}-12-31`);
        cy.get("#undepositedImportedHidden").should("contain", "hidden (2 payments)");
        cy.contains("#undepositedPayments tbody tr", familyName).should("not.exist");
        cy.get("#undepositedImported").check();
        cy.location("search").should("include", "imported=1");
        cy.get("#undepositedImportedHidden").should("not.exist");
        cy.get("#undepositedPayments_wrapper input[type=search]").type(familyName);
        cy.get("#undepositedPayments tbody tr[data-imported]").should("have.length", 2).each(($row) => {
            cy.wrap($row).should("contain", familyName).find('[data-badge="imported"]').should("contain", "Imported");
            cy.wrap($row).find(".row-select").should("not.exist");
        });
        cy.get("#undepositedPayments tbody tr[data-imported]").first().invoke("attr", "data-group-key").then((groupKey) => {
            cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: familyName, depositDate: `${year}-12-31` }, 200).then(({ body }) => {
                cy.makePrivateAdminAPICall("POST", `/api/deposits/${body.Id}/payments`, { groupKeys: [groupKey] }, 400)
                    .its("body.message").should("eq", "Imported payments cannot be added to a deposit.");
                cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${body.Id}`, null, 200);
            });
        });
    });
});
