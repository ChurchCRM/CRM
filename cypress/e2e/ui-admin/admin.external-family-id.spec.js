/// <reference types="cypress" />

describe("An administrator records the church's own household numbers", () => {
    const run = Date.now();
    const lastName = `ExtFamSpec${run}`;
    // External Family IDs match across the whole database, so each run uses its own.
    const editedId = `00${run}`;
    const newId = `07${run}`;
    const lateId = `08${run}`;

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

    const family = (familyId) => cy.request(`/api/family/${familyId}`).its("body");

    const createFamily = (firstName, externalId) => {
        cy.visit("FamilyEditor.php");
        cy.get("#FamilyName").type(lastName);
        cy.get("#ExternalID").type(externalId);
        cy.get('input[name="FirstName1"]').type(firstName);
        cy.get('button[name="FamilySubmit"]').click();
        cy.get("#family-profile-header").should("be.visible");
        return cy.location("pathname").then((pathname) => Number(pathname.split("/").pop()));
    };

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
            const familyIds = new Set();
            body.forEach(({ objid }) => {
                cy.makePrivateAdminAPICall("GET", `/api/person/${objid}`, null, 200).then(({ body: person }) => {
                    familyIds.add(person.FamId);
                });
            });
            cy.then(() => cy.cleanupFamilies([...familyIds]));
        });
    });

    it("sets an External Family ID in the editor and lands CSV rows on the right families", () => {
        createFamily("Edited", editedId).then((editedFamilyId) => {
            cy.get("#familyExternalId").should("contain.text", editedId);

            // "Joined" carries the existing family's number, "Created" a new one,
            // and household 2 gives its number only on its second row.
            uploadCsv(
                "external-family-ids.csv",
                [
                    "FirstName,LastName,FamilyID,Household Number,City",
                    `Joined,${lastName},,${editedId},Elsewhere`,
                    `Created,${lastName},,${newId},Springfield`,
                    `Sibling,${lastName},,${newId},Springfield`,
                    `LateFirst,${lastName},2,,Shelbyville`,
                    `LateSecond,${lastName},2,${lateId},Shelbyville`,
                ].join("\n"),
            );
            cy.get('.mapping-select[data-header="Household Number"]').select("ExternalFamilyID");
            cy.get("#execute-import").click();
            cy.get("#summary-imported").should("have.text", "5");
            cy.get("#summary-families").should("have.text", "2");

            peopleByFirstName().then((people) => {
                expect(people.Joined.FamId).to.eq(editedFamilyId);
                expect(people.Created.FamId).to.not.eq(editedFamilyId);
                expect(people.Sibling.FamId).to.eq(people.Created.FamId);
                expect(people.LateSecond.FamId).to.eq(people.LateFirst.FamId);

                family(editedFamilyId).then((matched) => {
                    expect(matched.ExternalId).to.eq(editedId);
                    expect(matched.City).to.not.eq("Elsewhere");
                });
                family(people.Created.FamId).its("ExternalId").should("eq", newId);
                family(people.LateFirst.FamId).its("ExternalId").should("eq", lateId);
            });

            cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
            cy.visit(`FamilyEditor.php?FamilyID=${editedFamilyId}`);
            cy.get("#ExternalID").should("have.value", editedId).clear();
            cy.get('button[name="FamilySubmit"]').click();
            cy.get("#family-profile-header").should("be.visible");
            cy.get("#familyExternalId").should("not.exist");
        });
    });

    it("rejects an External Family ID over 50 characters in the editor and the import", () => {
        const fifty = "名".repeat(50);
        const tooLong = `${fifty}名`;

        createFamily("Limited", `09${run}`).then((familyId) => {
            cy.visit(`FamilyEditor.php?FamilyID=${familyId}`);
            // Types past the input's maxlength so the server check is what stops it.
            cy.get("#ExternalID").invoke("removeAttr", "maxlength").invoke("val", tooLong);
            cy.get('button[name="FamilySubmit"]').click();
            cy.get("#ExternalIDError").should("contain.text", "at most 50 characters").and("contain.text", "51");
            family(familyId).its("ExternalId").should("eq", `09${run}`);
        });

        uploadCsv(
            "over-limit.csv",
            `FirstName,LastName,Household Number\nBatchFine,${lastName},10${run}\nBatchLong,${lastName},${tooLong}\n`,
        );
        cy.get('.mapping-select[data-header="Household Number"]').select("ExternalFamilyID");
        cy.get("#execute-import").click();
        cy.get('#crm-toasts .toast[data-type="danger"]').should(
            "contain.text",
            'Row 3, column "Household Number" (External Family ID): 51 characters, the limit is 50.',
        );
        cy.get("#upload-card").should("be.visible");

        peopleByFirstName().then((people) => {
            expect(Object.keys(people).filter((name) => name.startsWith("Batch"))).to.be.empty;
        });
    });

    it("auto-maps the template column", () => {
        uploadCsv("external-family-ids-header.csv", "FirstName,LastName,ExternalFamilyID\n");
        cy.get('.mapping-select[data-header="ExternalFamilyID"]').should("have.value", "ExternalFamilyID");
    });
});
