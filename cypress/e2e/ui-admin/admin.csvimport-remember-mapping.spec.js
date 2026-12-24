import { visitPeopleImport } from "../../support/people-import";

describe("CSV import remembers column mappings for a source and header set", () => {
    const lastName = `RecallMap${Date.now()}`;
    const matchingCsv = (firstName, email) => [
        "Given,Family,Contact Mail,Ignore Me",
        `${firstName},${lastName},${email},unused`,
    ].join("\n");
    const reorderedMatchingCsv = [
        "Contact Mail,Ignore Me,Family,Given",
        `reordered@example.com,unused,${lastName},Reordered`,
    ].join("\n");
    const differentHeadersCsv = [
        "Given,Family,Extra",
        `Other,${lastName},value`,
    ].join("\n");

    const attach = (csv, fileName) => {
        cy.get("#dropzone").selectFile(
            { contents: Cypress.Buffer.from(csv), fileName, mimeType: "text/csv" },
            { action: "drag-drop" },
        );
        cy.get("#csv-import-form").submit();
    };

    after(() => {
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${lastName}`, null, 200).then(({ body }) => {
            const personIds = (body || []).map(({ objid }) => objid);
            const familyIds = [];
            personIds.forEach((id) => {
                cy.makePrivateAdminAPICall("GET", `/api/person/${id}`, null, [200, 404]).then((resp) => {
                    const familyId = Number(resp.body?.FamId || 0);
                    if (familyId > 0 && !familyIds.includes(familyId)) familyIds.push(familyId);
                });
            });
            cy.then(() => {
                cy.cleanupFamilies(familyIds);
                cy.cleanupPeople(personIds);
            });
        });
    });

    it("restores saved mappings for matching headers and does not apply them to differing headers", () => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");

        visitPeopleImport();
        cy.window().then((win) => win.localStorage.clear());
        attach(matchingCsv("First", "first.recall@example.com"), "first.csv");
        cy.wait("@upload").its("response.statusCode").should("eq", 200);

        cy.get('#mapping-tbody .mapping-select[data-header="Given"]').select("FirstName");
        cy.get('#mapping-tbody .mapping-select[data-header="Family"]').select("LastName");
        cy.get('#mapping-tbody .mapping-select[data-header="Contact Mail"]').select("Email");
        cy.get('#mapping-tbody .mapping-select[data-header="Ignore Me"]').select("");
        cy.get("#execute-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "1");

        // Re-uploading the same headers (even reordered) restores the saved mapping.
        visitPeopleImport();
        attach(reorderedMatchingCsv, "second.csv");
        cy.wait("@upload").its("response.statusCode").should("eq", 200);
        cy.get('#mapping-tbody .mapping-select[data-header="Given"]').should("have.value", "FirstName");
        cy.get('#mapping-tbody .mapping-select[data-header="Family"]').should("have.value", "LastName");
        cy.get('#mapping-tbody .mapping-select[data-header="Contact Mail"]').should("have.value", "Email");
        cy.get('#mapping-tbody .mapping-select[data-header="Ignore Me"]').should("have.value", "");

        // Uploading a file with differing headers does not restore the previous mapping.
        visitPeopleImport();
        attach(differentHeadersCsv, "third.csv");
        cy.wait("@upload").its("response.statusCode").should("eq", 200);
        cy.get('#mapping-tbody .mapping-select[data-header="Given"]').should("have.value", "");
        cy.get('#mapping-tbody .mapping-select[data-header="Family"]').should("have.value", "");
        cy.get('#mapping-tbody .mapping-select[data-header="Extra"]').should("have.value", "");
    });

    it("ignores a preview that finishes after Start Over and a replacement upload", () => {
        let previewHeld = false;
        const mapColumns = () => {
            cy.get('#mapping-tbody .mapping-select[data-header="Given"]').select("FirstName");
            cy.get('#mapping-tbody .mapping-select[data-header="Family"]').select("LastName");
            cy.get('#mapping-tbody .mapping-select[data-header="Contact Mail"]').select("Email");
        };
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");
        cy.intercept({ method: "POST", url: "**/admin/api/import/csv/preview-groups", times: 1 }, (req) => {
            req.continue((res) => {
                previewHeld = true;
                res.setDelay(10000);
            });
        }).as("stalePreview");

        visitPeopleImport();
        cy.window().then((win) => win.localStorage.clear());
        attach(matchingCsv("Stale", "stale.recall@example.com"), "stale.csv");
        cy.wait("@upload").its("response.statusCode").should("eq", 200);
        mapColumns();
        cy.get("#execute-import").click();
        // Start Over discards the upload, so the server has to answer the preview first.
        cy.wrap(null).should(() => expect(previewHeld).to.eq(true));

        cy.get("#restart-import").click();
        attach(matchingCsv("Replacement", "replacement.recall@example.com"), "replacement.csv");
        cy.wait("@upload").its("response.statusCode").should("eq", 200);
        mapColumns();
        cy.get("#execute-import").should("be.visible").and("be.enabled");

        cy.wait("@stalePreview").its("response.statusCode").should("eq", 200);
        cy.window().its("jQuery.active").should("eq", 0);
        cy.get("@execute.all").should("have.length", 0);
        cy.get("#mapping-card").should("be.visible");
        cy.window().then((win) => {
            expect(Object.keys(win.localStorage).filter((key) => key.startsWith("churchcrm.csvImportMapping."))).to.be.empty;
        });

        cy.get("#execute-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "1");
        cy.get("@execute.all").should("have.length", 1);
    });
});
