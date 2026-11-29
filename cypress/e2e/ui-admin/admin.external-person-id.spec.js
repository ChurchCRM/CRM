/// <reference types="cypress" />

describe("An administrator records the church's own member numbers", () => {
    const lastName = `ExtIdSpec${Date.now()}`;
    let customFieldId;

    const peopleByFirstName = () =>
        cy.request(`/api/persons/search/${lastName}`).then(({ body }) => {
            const people = {};
            body.forEach(({ objid }) => {
                cy.request(`/api/person/${objid}`).then(({ body: person }) => {
                    people[person.FirstName] = person;
                });
            });
            return cy.wrap(people);
        });

    const uploadCsv = (fileName, csv) => {
        cy.visit("admin/import/csv");
        // A submit before the page binds its handler posts the form natively.
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });
        cy.get("#csvFile").selectFile({ contents: Cypress.Buffer.from(csv), fileName, mimeType: "text/csv" }, { force: true });
        cy.get("#csv-import-form").submit();
        cy.get("#mapping-card").should("be.visible");
    };

    beforeEach(() => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
    });

    after(() => {
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${lastName}`, null, 200).then(({ body }) => {
            cy.cleanupPeople(body.map((hit) => hit.objid));
        });
        if (customFieldId) {
            cy.makePrivateAdminAPICall("DELETE", `/admin/api/system/custom-fields/person/${customFieldId}`, null, 200);
        }
    });

    it("sets an External Person ID in the editor and loads more from a CSV", () => {
        cy.visit("PersonEditor.php");
        cy.get("#FirstName").type("Edited");
        cy.get("#LastName").type(lastName);
        cy.get("#ExternalID").type("0001042");
        cy.get('button[name="PersonSubmit"]').click();
        cy.get("#personExternalId").should("contain.text", "0001042");

        uploadCsv("external-ids.csv", `FirstName,LastName,Member Code\nImported,${lastName},0001078\n`);
        cy.get('.mapping-select[data-header="Member Code"]').select("ExternalPersonID");
        cy.get("#execute-import").click();
        cy.get("#summary-imported").should("have.text", "1");

        peopleByFirstName().then((people) => {
            expect(people.Imported.ExternalId).to.eq("0001078");
            expect(people.Edited.ExternalId).to.eq("0001042");

            cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
            cy.visit(`PersonEditor.php?PersonID=${people.Edited.Id}`);
            cy.get("#ExternalID").should("have.value", "0001042").clear();
            cy.get('button[name="PersonSubmit"]').click();
            cy.get("#person-profile-header").should("be.visible");
            cy.get("#personExternalId").should("not.exist");
        });
    });

    it("auto-maps the template column", () => {
        uploadCsv("external-ids-header.csv", "FirstName,LastName,ExternalPersonID\n");
        cy.get('.mapping-select[data-header="ExternalPersonID"]').should("have.value", "ExternalPersonID");
    });

    it("preserves a custom-field mapping and distinguishes both columns in the template", () => {
        cy.visit("/PersonCustomFieldsEditor.php");
        cy.get("#newFieldType").select("1");
        cy.get("#newFieldName").type("ExternalPersonID");
        cy.get('button[name="AddField"]').click();
        cy.get('input[value="ExternalPersonID"]')
            .closest("tr")
            .find(".js-delete-field")
            .invoke("attr", "data-field-id")
            .then((fieldId) => {
                customFieldId = fieldId;
                uploadCsv("existing-custom.csv", "FirstName,LastName,ExternalPersonID\n");
                cy.get('.mapping-select[data-header="ExternalPersonID"]').should("have.value", `pcustom_${fieldId}`);
                uploadCsv("template-columns.csv", "FirstName,LastName,ExternalPersonID,ExternalPersonID (Person Custom)\n");
                cy.get('.mapping-select[data-header="ExternalPersonID"]').should("have.value", "ExternalPersonID");
                cy.get('.mapping-select[data-header="ExternalPersonID (Person Custom)"]').should("have.value", `pcustom_${fieldId}`);
            });
    });
});
