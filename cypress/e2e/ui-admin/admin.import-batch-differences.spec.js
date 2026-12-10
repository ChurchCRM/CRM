describe("Check Import differences", () => {
    const surname = `CheckImportDiff${Date.now()}`;
    const header = "FirstName,LastName,FamilyID";
    const people = [];
    const families = new Set();

    after(() => {
        cy.cleanupFamilies([...families]);
        cy.cleanupPeople(people);
    });

    it("uses the singular for one missing person and the plural for two", () => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        cy.intercept("POST", "**/admin/api/import/csv/preview-groups").as("preview");
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");
        cy.visit("/admin/import/people");
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });

        cy.get("#csvFile").selectFile({
            contents: Cypress.Buffer.from([header, `Ada,${surname},one`, `Ben,${surname},one`, `Cy,${surname},one`].join("\n")),
            fileName: `${surname}.csv`,
            mimeType: "text/csv",
        }, { force: true });
        cy.get("#csv-import-form button[type=submit]").click();
        cy.wait("@upload").its("response.statusCode").should("eq", 200);
        cy.get("#execute-import").click();
        cy.wait("@preview").its("response.statusCode").should("eq", 200);
        cy.wait("@execute", { responseTimeout: 120000 }).its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "3");

        cy.request(`/api/persons/search/${surname}`).its("body").then((found) => {
            expect(found).to.have.length(3);
            found.forEach(({ objid }) => people.push(objid));
            cy.request(`/api/person/${found[0].objid}`).its("body.FamId").then((familyId) => families.add(familyId));
        });

        cy.get("#summary-check-import").click();
        cy.get("#importBatchMatches").should("be.visible");
        cy.location().then(({ pathname, search }) => cy.wrap(`${pathname}${search}`).as("batchPage"));

        cy.then(() => cy.cleanupPeople([people[0]]));
        cy.get("@batchPage").then((batchPage) => cy.visit(batchPage));
        cy.get("#importBatchDifferences li").should("have.length", 1).first().should(
            "have.text",
            "People: 1 added by this import is no longer in ChurchCRM. It was removed or merged after the import.",
        );

        cy.then(() => cy.cleanupPeople([people[1]]));
        cy.get("@batchPage").then((batchPage) => cy.visit(batchPage));
        cy.get("#importBatchDifferences li").should("have.length", 1).first().should(
            "have.text",
            "People: 2 added by this import are no longer in ChurchCRM. They were removed or merged after the import.",
        );
    });
});
