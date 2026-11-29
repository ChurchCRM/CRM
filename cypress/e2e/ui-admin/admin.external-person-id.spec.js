/// <reference types="cypress" />

describe("An administrator records the church's own member numbers", () => {
    const lastName = `ExtIdSpec${Date.now()}`;
    const personIds = [];

    const peopleByFirstName = () =>
        cy.request(`/api/persons/search/${lastName}`).then(({ body }) => {
            const ids = body.map((hit) => Number(hit.objid));
            const people = {};
            ids.forEach((id) => {
                personIds.push(id);
                cy.request(`/api/person/${id}`).then(({ body: person }) => {
                    people[person.FirstName] = person;
                });
            });
            return cy.wrap(people);
        });

    before(() => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
    });

    after(() => {
        cy.cleanupPeople([...new Set(personIds)]);
    });

    it("sets an External Person ID in the editor and loads more from a CSV", () => {
        cy.visit("PersonEditor.php");
        cy.get("#FirstName").type("Edited");
        cy.get("#LastName").type(lastName);
        cy.get("#ExternalID").type("0001042");
        cy.get('button[name="PersonSubmit"]').click();
        cy.get("#personExternalId").should("contain.text", "0001042");

        cy.visit("admin/import/csv");
        cy.get("#csvFile").selectFile(
            {
                contents: Cypress.Buffer.from(`FirstName,LastName,Member Code\nImported,${lastName},0001078\n`),
                fileName: "external-ids.csv",
                mimeType: "text/csv",
            },
            { force: true },
        );
        cy.get("#csv-import-form").submit();
        cy.get('.mapping-select[data-header="Member Code"]').select("ExternalPersonID");
        cy.get("#execute-import").click();
        cy.get("#summary-imported").should("have.text", "1");

        peopleByFirstName().then((people) => {
            expect(people.Imported.ExternalId).to.eq("0001078");
            expect(people.Edited.ExternalId).to.eq("0001042");

            cy.visit(`PersonEditor.php?PersonID=${people.Edited.Id}`);
            cy.get("#ExternalID").should("have.value", "0001042").clear();
            cy.get('button[name="PersonSubmit"]').click();
            cy.get("#person-profile-header").should("be.visible");
            cy.get("#personExternalId").should("not.exist");
        });
    });

    it("auto-maps the template column", () => {
        cy.visit("admin/import/csv");
        cy.get("#csvFile").selectFile(
            {
                contents: Cypress.Buffer.from("FirstName,LastName,ExternalPersonID\n"),
                fileName: "external-ids-header.csv",
                mimeType: "text/csv",
            },
            { force: true },
        );
        cy.get("#csv-import-form").submit();
        cy.get('.mapping-select[data-header="ExternalPersonID"]').should("have.value", "ExternalPersonID");
    });
});
