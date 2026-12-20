function expectImportNavigation(page, step, total, title) {
    cy.get(".breadcrumb .breadcrumb-item").then(($items) => {
        const labels = [...$items].map((item) => item.textContent.trim());
        expect(labels).to.deep.equal(["Home", "Admin", "Set Up Your Data", "Import Data", page]);
    });
    cy.contains(".card:not(.d-none) .text-secondary.small", `Step ${step} of ${total}`)
        .should("be.visible")
        .closest(".card")
        .find("h3.card-title")
        .should("contain.text", title);
}

function uploadPeopleCsv(csv, fileName) {
    cy.window().should((win) => {
        expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
    });
    cy.get("#csvFile").selectFile(
        { contents: Cypress.Buffer.from(csv), fileName, mimeType: "text/csv" },
        { force: true },
    );
    cy.get('#csv-import-form button[type="submit"]').click();
    cy.wait("@upload").its("response.statusCode").should("eq", 200);
    cy.get("#mapping-card").should("be.visible");
}

describe("Staff sees the same import navigation", () => {
    beforeEach(() => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
    });

    it("counts three people-import steps under the setup breadcrumb", () => {
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        cy.intercept("POST", "**/admin/api/import/csv/preview-groups").as("preview");
        cy.visit("/admin/import/people");
        expectImportNavigation("Import People", 1, 3, "Upload CSV");

        uploadPeopleCsv(
            ["FirstName,LastName,Group", "Ada,Navigation,Choir"].join("\n"),
            "people-navigation.csv",
        );
        expectImportNavigation("Import People", 2, 3, "Check the Column Matches");

        cy.get('.mapping-select[data-header="Group"]').select("Group");
        cy.get("#import-group-type").select("Bible Study");
        cy.get("#preview-import").click();
        cy.wait("@preview").its("response.statusCode").should("eq", 200);
        cy.get("#group-preview-card").should("be.visible");
        expectImportNavigation("Import People", 3, 3, "Preview import");

        cy.get("#edit-import-mapping").click();
        cy.get("#restart-import").click();
        expectImportNavigation("Import People", 1, 3, "Upload CSV");
    });

    it("counts four roster-import steps under the setup breadcrumb", () => {
        cy.intercept("POST", "**/admin/api/import/roster/upload").as("upload");
        cy.intercept("POST", "**/admin/api/import/roster/preview").as("preview");
        cy.visit("/admin/import/rosters");
        expectImportNavigation("Import Group Rosters", 1, 4, "Upload CSV");

        uploadPeopleCsv(
            ["Group,Person", "Choir,Nobody Navigation"].join("\n"),
            "roster-navigation.csv",
        );
        expectImportNavigation("Import Group Rosters", 2, 4, "Check the Column Matches");

        cy.get('.mapping-select[data-header="Group"]').select("Group");
        cy.get('.mapping-select[data-header="Person"]').select("Person");
        cy.get("#import-group-type").select("Sunday School Class");
        cy.get("#preview-import").click();
        cy.wait("@preview").its("response.statusCode").should("eq", 200);
        cy.get("#roster-match-card").should("be.visible");
        expectImportNavigation("Import Group Rosters", 3, 4, "Resolve Unmatched People");

        cy.get("#preview-resolved-roster").click();
        cy.wait("@preview").its("response.statusCode").should("eq", 200);
        cy.get("#group-preview-card").should("be.visible");
        expectImportNavigation("Import Group Rosters", 4, 4, "Preview import");

        cy.get("#edit-import-mapping").click();
        cy.get("#restart-import").click();
        expectImportNavigation("Import Group Rosters", 1, 4, "Upload CSV");
    });

    it("counts six finance-import steps under the setup breadcrumb", () => {
        cy.intercept("POST", "**/admin/import/finance").as("financeImport");
        const submit = (action = "next") => {
            cy.get(`#finance-import-form button[name="action"][value="${action}"]`).click();
            cy.wait("@financeImport").its("response.statusCode").should("eq", 303);
        };

        cy.visit("/admin/import/finance");
        expectImportNavigation("Import Finance Records", 1, 6, "What are you bringing over?");
        cy.get('input[name="mode"][value="Payment"]').check();
        submit();
        expectImportNavigation("Import Finance Records", 2, 6, "Upload CSV");

        cy.get("#finance-import-file").selectFile({
            contents: Cypress.Buffer.from(["Family Name,Date,Amount", "Nobody Navigation,2024-01-15,10.00"].join("\n")),
            fileName: "finance-navigation.csv",
            mimeType: "text/csv",
        }, { force: true });
        submit();
        expectImportNavigation("Import Finance Records", 3, 6, "Check the Column Matches");
        submit();
        expectImportNavigation("Import Finance Records", 4, 6, "Match families");
        submit("skip-unmatched");
        expectImportNavigation("Import Finance Records", 5, 6, "Map funds");
        submit();
        expectImportNavigation("Import Finance Records", 6, 6, "Preview import");
        submit("cancel");
        expectImportNavigation("Import Finance Records", 1, 6, "What are you bringing over?");
    });
});
