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

    it("keeps remembered mappings isolated by import source", () => {
    cy.adminRequestLogin();
    cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");

    visitPeopleImport();

    cy.get("#import-source").then(($source) => {
        const sources = [...$source.find("option")]
            .map((option) => option.value)
            .filter((value) => value !== "");

        const distinctSources = [...new Set(sources)];
        expect(distinctSources.length).to.be.greaterThan(1);

        const [sourceA, sourceB] = distinctSources;
        const headers = ["Given", "Family", "Contact Mail", "Ignore Me"];
        const mode = $source[0].ownerDocument.querySelector("#csv-import-form").dataset.importMode;

        const mappingKey = (source) =>
            `churchcrm.csvImportMapping.${mode}.${source}.${JSON.stringify([...headers].sort())}`;

        cy.window().then((win) => {
            win.localStorage.clear();
            win.localStorage.setItem(
                mappingKey(sourceA),
                JSON.stringify({ Given: "FirstName", Family: "LastName" }),
            );
        });

        cy.get("#import-source").select(sourceB);
        attach(matchingCsv("SourceB", "source-b@example.com"), "source-b.csv");
        cy.wait("@upload").its("response.statusCode").should("eq", 200);

        cy.get('#mapping-tbody .mapping-select[data-header="Given"]')
            .should("not.have.value", "FirstName");

        visitPeopleImport();

        cy.get("#import-source").select(sourceA);
        attach(matchingCsv("SourceA", "source-a@example.com"), "source-a.csv");
        cy.wait("@upload").its("response.statusCode").should("eq", 200);

        cy.get('#mapping-tbody .mapping-select[data-header="Given"]')
            .should("have.value", "FirstName");

        cy.get('#mapping-tbody .mapping-select[data-header="Family"]')
            .should("have.value", "LastName");
    });
});
    it("isolates remembered mappings between people and roster modes", () => {
    const headers = ["Small Group", "Legacy Match", "Position"];
    const csv = [
        headers.join(","),
        "Youth Group,Alex Smith,Teacher",
    ].join("\n");

    const key = (mode, source) =>
        `churchcrm.csvImportMapping.${mode}.${source}.${JSON.stringify([...headers].sort())}`;

    cy.adminRequestLogin();

    visitPeopleImport();

    cy.window().then((win) => {
        const mode = win.document.querySelector("#csv-import-form").dataset.importMode;
        const source = win.document.querySelector("#import-source").value;

        win.localStorage.clear();
        win.localStorage.setItem(
            key(mode, source),
            JSON.stringify({ "Small Group": "FirstName" }),
        );
        win.localStorage.setItem(
            key("roster", "roster"),
            JSON.stringify({ "Small Group": "Group" }),
        );
    });

    cy.intercept("POST", "**/admin/api/import/csv/upload").as("peopleUpload");

    attach(csv, "people-isolation.csv");
    cy.wait("@peopleUpload").its("response.statusCode").should("eq", 200);

    cy.get('#mapping-tbody .mapping-select[data-header="Small Group"]')
        .should("have.value", "FirstName");

    cy.visit("/admin/import/rosters");

    cy.window().should((win) => {
        expect(
            win.jQuery._data(
                win.document.querySelector("#csv-import-form"),
                "events",
            ),
        ).to.have.property("submit");
    });

    cy.intercept("POST", "**/admin/api/import/roster/upload").as("rosterUpload");

    attach(csv, "roster-isolation.csv");
    cy.wait("@rosterUpload").its("response.statusCode").should("eq", 200);

    cy.get('#mapping-tbody .mapping-select[data-header="Small Group"]')
        .should("have.value", "Group");
});

    it("restores Group mappings and their preview controls", () => {
    cy.adminRequestLogin();
    cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");

    visitPeopleImport();

    cy.window().then((win) => {
        const form = win.document.querySelector("#csv-import-form");
        const mode = form.dataset.importMode;
        const source = win.document.querySelector("#import-source").value;
        const headers = ["Given", "Family", "Contact Mail", "Ignore Me"];

        const key = `churchcrm.csvImportMapping.${mode}.${source}.${JSON.stringify([...headers].sort())}`;

        win.localStorage.clear();
        win.localStorage.setItem(
            key,
            JSON.stringify({
                Given: "FirstName",
                Family: "LastName",
                "Ignore Me": "Group",
            }),
        );
    });

    attach(
        matchingCsv("GroupRecall", "group-recall@example.com"),
        "group-recall.csv",
    );

    cy.wait("@upload").its("response.statusCode").should("eq", 200);

    cy.get('#mapping-tbody .mapping-select[data-header="Ignore Me"]')
        .should("have.value", "Group");

    cy.get("#group-mapping").should("be.visible");
    cy.get("#preview-import").should("be.visible");
    cy.get("#execute-import").should("not.be.visible");
});

    it("ignores obsolete field keys in remembered mappings", () => {
    cy.adminRequestLogin();
    cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");

    visitPeopleImport();

    cy.window().then((win) => {
        const mode = win.document.querySelector("#csv-import-form").dataset.importMode;
        const source = win.document.querySelector("#import-source").value;
        const headers = ["Given", "Family", "Contact Mail", "Ignore Me"];

        const key = `churchcrm.csvImportMapping.${mode}.${source}.${JSON.stringify([...headers].sort())}`;

        win.localStorage.clear();
        win.localStorage.setItem(
            key,
            JSON.stringify({
                Given: "RemovedFieldThatNoLongerExists",
                Family: "LastName",
            }),
        );
    });

    attach(matchingCsv("Invalid", "invalid@example.com"), "invalid-mapping.csv");

    cy.wait("@upload").its("response.statusCode").should("eq", 200);

    cy.get('#mapping-tbody .mapping-select[data-header="Given"]')
        .should("not.have.value", "RemovedFieldThatNoLongerExists");

    cy.get('#mapping-tbody .mapping-select[data-header="Family"]')
        .should("have.value", "LastName");
    });

    it("restores saved mappings for matching headers and does not apply them to differing headers", () => {
        cy.adminRequestLogin();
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
        cy.adminRequestLogin();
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

    it("does not overwrite a remembered mapping when execute fails", () => {
        cy.adminRequestLogin();
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        // Let preview-groups succeed for real; fail only the execute POST.
        cy.intercept("POST", "**/admin/api/import/csv/execute", {
            statusCode: 500,
            body: { message: "Import failed. Please try again." },
        }).as("failedExecute");

        visitPeopleImport();

        // Seed the previous (good) mapping for the matchingCsv header set.
        cy.window().then((win) => {
            const form = win.document.querySelector("#csv-import-form");
            const mode = form.dataset.importMode;
            const source = win.document.querySelector("#import-source").value;
            const headers = ["Given", "Family", "Contact Mail", "Ignore Me"];
            const key = `churchcrm.csvImportMapping.${mode}.${source}.${JSON.stringify([...headers].sort())}`;
            win.localStorage.clear();
            win.localStorage.setItem(
                key,
                JSON.stringify({ Given: "FirstName", Family: "LastName", "Contact Mail": "Email", "Ignore Me": "" }),
            );
        });

        attach(matchingCsv("Failed", "failed.recall@example.com"), "failed.csv");
        cy.wait("@upload").its("response.statusCode").should("eq", 200);

        // Choose a different mapping than the seeded one.
        cy.get('#mapping-tbody .mapping-select[data-header="Given"]').select("LastName");
        cy.get('#mapping-tbody .mapping-select[data-header="Family"]').select("FirstName");
        cy.get('#mapping-tbody .mapping-select[data-header="Contact Mail"]').select("Email");
        cy.get('#mapping-tbody .mapping-select[data-header="Ignore Me"]').select("");

        cy.get("#execute-import").click();
        cy.wait("@failedExecute").its("response.statusCode").should("eq", 500);

        // Re-upload the same headers: the original mapping is recalled,
        // not the mapping from the failed execute.
        visitPeopleImport();
        attach(matchingCsv("Retry", "retry.recall@example.com"), "retry.csv");
        cy.wait("@upload").its("response.statusCode").should("eq", 200);
        cy.get('#mapping-tbody .mapping-select[data-header="Given"]').should("have.value", "FirstName");
        cy.get('#mapping-tbody .mapping-select[data-header="Family"]').should("have.value", "LastName");
        cy.get('#mapping-tbody .mapping-select[data-header="Contact Mail"]').should("have.value", "Email");
        cy.get('#mapping-tbody .mapping-select[data-header="Ignore Me"]').should("have.value", "");
    });
});
