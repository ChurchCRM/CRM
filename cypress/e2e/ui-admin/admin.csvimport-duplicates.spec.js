import { checkImportLayout } from "../../support/import-layout";

describe("Review likely duplicates in a people import", () => {
    const surname = `DuplicateImport${Date.now()}`;
    const externalId = `${surname}-01`;
    const header = "FirstName,LastName,ExternalPersonID,Email,MobilePhone,FamilyID,City";

    const upload = (rows) => {
        cy.get("#csvFile").selectFile({
            contents: Cypress.Buffer.from([header, ...rows].join("\n")),
            fileName: "people.csv",
            mimeType: "text/csv",
        }, { force: true });
        cy.get("#csv-import-form button[type=submit]").click();
        cy.wait("@upload").its("response.statusCode").should("eq", 200);
        cy.get("#mapping-card").should("be.visible");
    };

    after(() => {
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${surname}`, null, 200).then(({ body }) => {
            const families = new Set();
            const people = body.map(({ objid }) => objid);
            for (const id of people) {
                cy.makePrivateAdminAPICall("GET", `/api/person/${id}`, null, 200).then(({ body: person }) => {
                    if (person.FamId > 0) families.add(person.FamId);
                });
            }
            cy.then(() => {
                cy.cleanupFamilies([...families]);
                cy.cleanupPeople(people);
            });
        });
    });

    it("waits for decisions, reuses an email match, keeps a phone match, and updates an External ID match", () => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        cy.intercept("POST", "**/admin/api/import/csv/preview-groups").as("preview");
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");
        cy.visit("/admin/import/people");
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });

        upload([
            `Robin,${surname},,robin@example.com,,old,Townsville`,
            `Morgan,${surname},,,(212) 555-0100,old,Townsville`,
            `Jamie,${surname},${externalId},,,old,Townsville`,
        ]);
        cy.get("#execute-import").click();
        cy.wait("@preview").its("response.statusCode").should("eq", 200);
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "3");
        cy.get("#restart-import-summary").click();

        upload([
            `Robin,${surname},,ROBIN@example.com,,new,Springfield`,
            `Morgan,${surname},,,212-555-0100,new,Springfield`,
            `James,${surname},${externalId},,,,Springfield`,
            `Avery,${surname},,robin@example.com,,new,Springfield`,
        ]);
        cy.get("#execute-import").click();
        cy.wait("@preview").then(({ request, response }) => {
            expect(response.statusCode).to.eq(200);
            expect(response.body.duplicates.map(({ line }) => line)).to.deep.eq([2, 3, 4]);
            cy.request({
                method: "POST",
                url: "/admin/api/import/csv/execute",
                body: request.body,
                headers: { "X-CSRF-Token": request.headers["x-csrf-token"] },
                failOnStatusCode: false,
            }).its("status").should("eq", 400);
        });
        cy.get("#duplicate-review-rows tr").should("have.length", 3);
        cy.get("#execute-group-import").should("be.disabled");
        checkImportLayout("#group-preview-card", "#duplicate-review", "#accept-duplicate-recommendations");
        cy.request(`/api/persons/search/${surname}`).its("body").should("have.length", 3);

        cy.get("#accept-duplicate-recommendations").click();
        cy.get('#duplicate-review-rows select[data-line="2"]').find(":selected").should("contain.text", "Use existing record");
        cy.get('#duplicate-review-rows select[data-line="3"]').select("Keep Both");
        cy.get("#execute-group-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "2");
        cy.get("#summary-updated").should("have.text", "1");
        cy.get("#summary-families").should("have.text", "1");
        cy.get("#summary-duplicates-found").should("have.text", "3");
        cy.get("#summary-duplicates-existing").should("have.text", "2");
        cy.get("#summary-duplicates-kept").should("have.text", "1");

        cy.request(`/api/persons/search/${surname}`).its("body").should((people) => {
            expect(people).to.have.length(5);
            expect(people.filter(({ text }) => text.includes("Robin"))).to.have.length(1);
            expect(people.filter(({ text }) => text.includes("Morgan"))).to.have.length(2);
            expect(people.some(({ text }) => text.includes("Jamie"))).to.eq(false);
        }).then((people) => {
            const robin = people.find(({ text }) => text.includes("Robin"));
            const james = people.find(({ text }) => text.includes("James"));
            cy.request(`/api/person/${robin.objid}`).its("body.City").should("eq", "Townsville");
            cy.request(`/api/person/${james.objid}`).its("body").should("include", {
                ExternalId: externalId,
                City: "Springfield",
            });
        });
    });
});
