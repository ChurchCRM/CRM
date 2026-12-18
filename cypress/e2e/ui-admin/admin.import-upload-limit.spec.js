import { visitPeopleImport } from "../../support/people-import";

describe("Import upload limit", () => {
    beforeEach(() => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
    });

    it("states the server's limit on the people and roster imports and names size when a file is too big", () => {
        cy.visit("/admin/import/rosters");
        cy.get("#upload-limit").should("contain", "Maximum upload size:").and("contain", "MB");

        visitPeopleImport();
        cy.get("#upload-limit").should("contain", "Maximum upload size:").and("contain", "MB");
        // Stand in for a file bigger than the server accepts without sending one.
        cy.get("#csv-import-form").invoke("attr", "data-max-bytes", "10");
        cy.get("#csvFile").selectFile({
            contents: Cypress.Buffer.from("FirstName,LastName\nAnn,Limit\n"),
            fileName: "people.csv",
            mimeType: "text/csv",
        }, { force: true });
        cy.get("#csv-import-form").submit();
        cy.get("#statusError").should("be.visible");
        cy.get("#errorMessage").should("contain", "File size exceeds the server limit of");
        cy.get("#mapping-card").should("not.be.visible");
    });
});
