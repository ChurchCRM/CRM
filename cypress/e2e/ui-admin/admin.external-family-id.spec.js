/// <reference types="cypress" />

describe("An administrator records the church's own household numbers", () => {
    const run = Date.now();
    const lastName = `ExtFamSpec${run}`;
    // External Family IDs match across the whole database, so each run uses its own.
    const editedId = `00${run}`;
    const newId = `07${run}`;
    const lateId = `08${run}`;
    const sharedId = `11${run}`;
    const inactiveId = `12${run}`;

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
        cy.visit("/people/family/new");
        cy.get("#FamilyName").type(lastName);
        cy.get("#ExternalID").type(externalId);
        cy.get('input[name="FirstName1"]').type(firstName);
        cy.get('button[name="FamilySubmit"]').click();
        cy.get("#family-profile-header").should("be.visible");
        return cy.location("pathname").then((pathname) => Number(pathname.split("/").pop()));
    };

    const uploadCsv = (fileName, csv) => {
        cy.visit("/admin/import/people");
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
                    `TwinFirst,${lastName},3,${sharedId},Ogdenville`,
                    `TwinSecond,${lastName},4,${sharedId},Ogdenville`,
                    `ClaimFirst,${lastName},0,${editedId},Elsewhere`,
                    `ClaimSecond,${lastName},6,${editedId},Elsewhere`,
                ].join("\n"),
            );
            cy.get('.mapping-select[data-header="Household Number"]').select("ExternalFamilyID");
            cy.get("#execute-import").click();
            cy.get("#summary-imported").should("have.text", "9");
            cy.get("#summary-families").should("have.text", "5");

            peopleByFirstName().then((people) => {
                expect(people.Joined.FamId).to.eq(editedFamilyId);
                expect(people.Created.FamId).to.not.eq(editedFamilyId);
                expect(people.Sibling.FamId).to.eq(people.Created.FamId);
                expect(people.LateSecond.FamId).to.eq(people.LateFirst.FamId);
                expect(people.TwinSecond.FamId).to.not.eq(people.TwinFirst.FamId);
                expect(people.ClaimFirst.FamId).to.eq(editedFamilyId);
                expect(people.ClaimSecond.FamId).to.not.eq(editedFamilyId);

                family(editedFamilyId).then((matched) => {
                    expect(matched.ExternalId).to.eq(editedId);
                    expect(matched.City).to.not.eq("Elsewhere");
                });
                family(people.Created.FamId).its("ExternalId").should("eq", newId);
                family(people.LateFirst.FamId).its("ExternalId").should("eq", lateId);
            });

            cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
            cy.visit(`/people/family/${editedFamilyId}/edit`);
            cy.get("#ExternalID").should("have.value", editedId).clear();
            cy.get('button[name="FamilySubmit"]').click();
            cy.get("#family-profile-header").should("be.visible");
            cy.get("#familyExternalId").should("not.exist");
        });
    });

    it("keeps identifiers that differ in case on separate families", () => {
        const externalId = `abc-${run}`;
        createFamily("Lowercase", externalId).then((familyId) => {
            uploadCsv("case-sensitive-family.csv", `FirstName,LastName,ExternalFamilyID\nUppercase,${lastName},${externalId.toUpperCase()}\n`);
            cy.get("#execute-import").click();
            cy.get("#summary-families").should("have.text", "1");

            peopleByFirstName().then((people) => {
                expect(people.Uppercase.FamId).to.not.eq(familyId);
                family(people.Uppercase.FamId).its("ExternalId").should("eq", externalId.toUpperCase());
            });
        });
    });

    it("does not add imported people to a deactivated family", () => {
        createFamily("Dormant", inactiveId).then((familyId) => {
            cy.makePrivateAdminAPICall("POST", `/api/family/${familyId}/activate/false`, null, 200);

            cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
            uploadCsv("deactivated-family.csv", `FirstName,LastName,Household Number\nArrival,${lastName},${inactiveId}\n`);
            cy.get('.mapping-select[data-header="Household Number"]').select("ExternalFamilyID");
            cy.get("#execute-import").click();
            cy.get("#summary-families").should("have.text", "1");

            peopleByFirstName().then((people) => {
                expect(people.Arrival.FamId).to.not.eq(familyId);
            });
        });
    });

    it("rejects an External Family ID over 50 characters in the editor and the import", () => {
        const fifty = "名".repeat(50);
        const tooLong = `${fifty}名`;
        // 50 characters, but 100 UTF-16 code units: an HTML maxlength would cut it short.
        const astralFifty = "😀".repeat(50);

        createFamily("Limited", `09${run}`).then((familyId) => {
            cy.visit(`/people/family/${familyId}/edit`);
            cy.get("#ExternalID").should("not.have.attr", "maxlength");
            cy.get("#ExternalID").invoke("val", astralFifty);
            cy.get('button[name="FamilySubmit"]').click();
            cy.get("#family-profile-header").should("be.visible");
            family(familyId).its("ExternalId").should("eq", astralFifty);

            cy.visit(`/people/family/${familyId}/edit`);
            cy.get("#ExternalID").invoke("val", tooLong);
            cy.get('button[name="FamilySubmit"]').click();
            cy.get("#ExternalIDError").should("contain.text", "at most 50 characters").and("contain.text", "51");
            family(familyId).its("ExternalId").should("eq", astralFifty);
        });

        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");
        uploadCsv(
            "over-limit.csv",
            [
                "FirstName,LastName,Household Number,Given Name,Replacement Number",
                `EarlierName,${lastName},${tooLong},BatchFine,10${run}`,
                `BatchLong,${lastName},${tooLong}`,
            ].join("\n"),
        );
        cy.get('.mapping-select[data-header="Household Number"]').select("ExternalFamilyID");
        cy.get('.mapping-select[data-header="Replacement Number"]').select("ExternalFamilyID");
        cy.get("#execute-import").click();
        cy.wait("@execute").then(({ response }) => {
            expect(response.statusCode).to.eq(400);
            expect(response.body.rowErrors).to.have.length(1);
            expect(response.body.rowErrors[0]).to.include({ row: 3, column: "Household Number", field: "ExternalFamilyID" });
        });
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
