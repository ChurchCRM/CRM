import { visitPeopleImport } from "../../support/people-import";

// Excel's default "CSV" export uses semicolons in locales with a decimal comma
// (pt_BR, pt_PT, es, fr, de and others). Every importer must read those files
// the same way it reads a comma file (#13189).
describe("CSV imports detect semicolon-delimited files", () => {
    const lastName = `DelimTest${Date.now()}`;
    const peopleRows = (sep) => [
        ["FamilyID", "FirstName", "LastName", "Address1", "City", "Email"].join(sep),
        ["900", "Ana", lastName, '"Rua das Flores, 12; fundos"', "S\u00e3o Paulo", "ana.delimtest@example.com"].join(sep),
        ["900", "Bruno", lastName, "Rua Augusta 5", "Lisboa", "bruno.delimtest@example.com"].join(sep),
    ].join("\n");

    const attach = (csv, fileName) => {
        cy.get("#csvFile").selectFile(
            { contents: Cypress.Buffer.from(csv), fileName, mimeType: "text/csv" },
            { force: true },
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

    it("maps a semicolon people file exactly like the comma file and imports it", () => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");

        visitPeopleImport();
        attach(peopleRows(","), "comma.csv");
        cy.wait("@upload").then(({ response }) => {
            expect(response.statusCode).to.eq(200);
            const comma = response.body;
            expect(comma.headers).to.deep.eq(["FamilyID", "FirstName", "LastName", "Address1", "City", "Email"]);
            expect(comma.sample.Address1).to.eq("Rua das Flores, 12; fundos");

            visitPeopleImport();
            attach(peopleRows(";"), "semicolon.csv");
            cy.wait("@upload").then(({ response: semicolon }) => {
                expect(semicolon.statusCode).to.eq(200);
                expect(semicolon.body.headers).to.deep.eq(comma.headers);
                expect(semicolon.body.mappings).to.deep.eq(comma.mappings);
                expect(semicolon.body.mappings).to.include({ FirstName: "FirstName", LastName: "LastName" });
                expect(semicolon.body.sample).to.deep.eq(comma.sample);
            });
        });

        cy.get("#mapping-card").should("be.visible");
        cy.get('#mapping-tbody .mapping-select[data-header="FirstName"]').should("have.value", "FirstName");
        cy.get('#mapping-tbody .mapping-select[data-header="LastName"]').should("have.value", "LastName");
        cy.get("#execute-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "2");

        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${lastName}`, null, 200).then(({ body }) => {
            const ana = body.find(({ text }) => text.includes("Ana"));
            expect(body).to.have.length(2);
            cy.makePrivateAdminAPICall("GET", `/api/person/${ana.objid}`, null, 200).then(({ body: person }) => {
                expect(person.FirstName).to.eq("Ana");
                expect(person.LastName).to.eq(lastName);
                expect(person.Email).to.eq("ana.delimtest@example.com");
                cy.makePrivateAdminAPICall("GET", `/api/family/${person.FamId}`, null, 200).then(({ body: family }) => {
                    expect(JSON.stringify(family)).to.contain("Rua das Flores, 12; fundos").and.to.contain("S\u00e3o Paulo");
                });
            });
        });
    });

    it("reads a semicolon group roster with the same columns and mappings as a comma roster", () => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
        cy.intercept("POST", "**/admin/api/import/roster/upload").as("rosterUpload");
        const roster = (sep) => [
            ["Small Group", "Legacy Match", "Position"].join(sep),
            ["Grupo de Jovens", "Ana Silva", "Teacher"].join(sep),
        ].join("\n");

        cy.visit("/admin/import/rosters");
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });
        attach(roster(","), "roster.csv");
        cy.wait("@rosterUpload").then(({ response }) => {
            expect(response.statusCode).to.eq(200);
            const comma = response.body;
            expect(comma.headers).to.deep.eq(["Small Group", "Legacy Match", "Position"]);

            cy.visit("/admin/import/rosters");
            cy.window().should((win) => {
                expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
            });
            attach(roster(";"), "roster.csv");
            cy.wait("@rosterUpload").then(({ response: semicolon }) => {
                expect(semicolon.statusCode).to.eq(200);
                expect(semicolon.body.headers).to.deep.eq(comma.headers);
                expect(semicolon.body.mappings).to.deep.eq(comma.mappings);
                expect(semicolon.body.sample).to.deep.eq({ "Small Group": "Grupo de Jovens", "Legacy Match": "Ana Silva", Position: "Teacher" });
            });
        });
        cy.get("#mapping-card").should("be.visible");
        cy.get("#mapping-tbody .mapping-select").should("have.length", 3);
    });

    describe("finance import", () => {
        const headers = ["User ID", "Last Name", "First Name", "Date", "Category", "Amount", "Family ID"];

        function submit(action = "next") {
            cy.get(`button[name="action"][value="${action}"]`).click();
            cy.wait("@financeImport").its("response.statusCode").should("eq", 303);
        }

        function upload(csv) {
            cy.visit("/admin/import/finance");
            cy.get('input[name="mode"][value="Payment"]').check();
            submit();
            cy.get("#finance-import-file").selectFile({
                contents: Cypress.Buffer.from(csv),
                fileName: "finance-export.csv",
                mimeType: "text/csv",
            }, { force: true });
            submit();
        }

        beforeEach(() => {
            cy.setupAdminSession();
            cy.intercept("POST", "**/admin/import/finance").as("financeImport");
        });

        it("splits a semicolon giving export into its columns", () => {
            upload([headers.join(";"), ["200", "Hart", "Demo", "2022-03-15", "General Fund", "125.05", "Hart"].join(";")].join("\n"));
            cy.get(".alert-danger").should("not.exist");
            cy.get("#finance-map-family option").then((options) => {
                const labels = [...options].map((option) => option.textContent.trim());
                headers.forEach((header, index) => expect(labels).to.include(`${header} (${index + 1})`));
            });
            // Leave no draft behind for the next upload.
            submit("cancel");
        });

        it("names the delimiter when the header row is a single column", () => {
            upload([headers.join("|"), ["200", "Hart", "Demo", "2022-03-15", "General Fund", "125.05", "Hart"].join("|")].join("\n"));
            cy.get('[role="alert"]').should("contain.text", "commas, semicolons or tabs");
            cy.get("#finance-map-family").should("not.exist");
            submit("cancel");
        });
    });
});
