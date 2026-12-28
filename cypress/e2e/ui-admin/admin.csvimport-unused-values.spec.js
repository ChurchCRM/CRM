import { visitPeopleImport } from "../../support/people-import";

// The people import used to drop values it could not match or parse without
// saying so, and Check Import still reported a clean run (#13187).
describe("People import reports values it could not use", () => {
    const lastName = `UnusedValsTest${Date.now()}`;

    const attach = (csv, fileName) => {
        cy.get("#csvFile").selectFile(
            { contents: Cypress.Buffer.from(csv), fileName, mimeType: "text/csv" },
            { force: true },
        );
        cy.get("#csv-import-form").submit();
        cy.get("#mapping-card").should("be.visible");
    };

    const unusedRows = (selector) =>
        cy.get(`${selector} tbody tr`).then(($rows) =>
            $rows
                .toArray()
                .map((tr) => Cypress.$(tr).find("td").map((_, td) => td.innerText.trim()).get()),
        );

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

    beforeEach(() => {
        cy.adminRequestLogin();
    });

    it("names each unused value per row and field in the summary and on Check Import", () => {
        const csv = [
            "FamilyID,FirstName,LastName,Classification,BirthDate,Gender,FamilyRole,Envelope,Tithe Start Date",
            `7001,Clara,${lastName},Space Captain,not-a-date,Female,Head of Household,101,2020-01-15`,
            `7001,David,${lastName},Member,1980-05-12,Unknownish,Leader,7B,soon`,
            `7002,Eve,${lastName},Member,1990-01-01,Female,Spouse,55,2019-06-01`,
            `7004,Grace,${lastName},Member,1990-01-01,Female,Head of Household,8388608,2019-06-01`,
        ].join("\n");

        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");
        visitPeopleImport();
        attach(csv, "unused-values.csv");
        cy.get('#mapping-tbody select.mapping-select[data-header="Tithe Start Date"]').should(($sel) =>
            expect($sel.val()).to.match(/^pcustom_c\d+$/),
        );
        cy.get("#execute-import").click();
        cy.wait("@execute").then(({ response }) => {
            expect(response.statusCode).to.eq(200);
            expect(response.body.imported).to.eq(4);
            expect(response.body.unusedValuesTotal).to.eq(7);
        });

        cy.get("#summary-card").should("be.visible");
        cy.get("#summary-imported").should("have.text", "4");
        cy.get("#summary-unused-values").should("be.visible");
        cy.get("#summary-unused-notice").should("contain.text", "could not use 7 values");
        unusedRows("#summary-unused-values").then((rows) => {
            // Columns are read in mapping order, so compare the entries regardless of order.
            const fields = rows.map(([line, name, field, value]) => [line, name, field, value]).sort();
            expect(fields).to.deep.eq([
                ["2", `Clara ${lastName}`, "Classification", "Space Captain"],
                ["2", `Clara ${lastName}`, "Birth Date", "not-a-date"],
                ["3", `David ${lastName}`, "Gender", "Unknownish"],
                ["3", `David ${lastName}`, "Envelope", "7B"],
                ["3", `David ${lastName}`, "Family Role", "Leader"],
                ["3", `David ${lastName}`, "Tithe Start Date", "soon"],
                ["5", `Grace ${lastName}`, "Envelope", "8388608"],
            ].sort());
        });

        // A bad envelope number is no longer cast to a different number.
        cy.request("GET", `/api/search/${lastName}`).then(({ body }) => {
            const persons = body.find((group) => group.text.startsWith("Persons"));
            const ids = {};
            (persons?.children || []).forEach((child) => {
                const match = child.uri.match(/\/people\/view\/(\d+)/);
                if (match) ids[child.text.split(" ")[0]] = match[1];
            });
            expect(ids.David, "David imported").to.exist;
            cy.makePrivateAdminAPICall("GET", `/api/person/${ids.David}`, null, 200).then(({ body: person }) => {
                expect(Number(person.Envelope || 0), "David envelope not coerced from 7B").to.eq(0);
            });
            cy.makePrivateAdminAPICall("GET", `/api/person/${ids.Clara}`, null, 200).then(({ body: person }) => {
                expect(Number(person.Envelope || 0), "new household envelope stays off the person").to.eq(0);
                cy.makePrivateAdminAPICall("GET", `/api/family/${person.FamId}`, null, 200).then(({ body: family }) => {
                    expect(Number(family.Envelope)).to.eq(101);
                });
            });
        });

        cy.get("#summary-check-import").click();
        cy.location("pathname").should("match", /\/admin\/import\/batches\/\d+$/);
        cy.get("#importBatchUnusedNotice").should("be.visible").and("contain.text", "could not use 7 values");
        cy.get("#importBatchMatches").should("not.exist");
        unusedRows("#importBatchUnusedValues").then((rows) => {
            expect(rows.map(([line, , field, value]) => [line, field, value]).sort()).to.deep.eq([
                ["2", "Classification", "Space Captain"],
                ["2", "Birth Date", "not-a-date"],
                ["3", "Gender", "Unknownish"],
                ["3", "Envelope", "7B"],
                ["3", "Family Role", "Leader"],
                ["3", "Tithe Start Date", "soon"],
                ["5", "Envelope", "8388608"],
            ].sort());
        });
    });

    it("shows the first 200 of the full count when more than 200 values were not used", () => {
        // 105 rows x 2 rejected cells (Classification and Gender) = 210 rejected
        // values, above the 200 entries the summary and report can list (#13768).
        // Its own surname keeps these people out of the other tests' capped searches.
        const capLastName = `CapTest${Date.now()}`;
        const lines = ["FamilyID,FirstName,LastName,Classification,Gender"];
        for (let i = 0; i < 105; i++) {
            lines.push(`${8100 + i},Bulk${i},${capLastName},Space Captain,Unknownish`);
        }

        cy.intercept("POST", "**/admin/api/import/csv/execute").as("executeOverCap");
        visitPeopleImport();
        attach(lines.join("\n"), "unused-values-over-cap.csv");
        cy.get("#execute-import").click();
        cy.wait("@executeOverCap").then(({ response }) => {
            expect(response.statusCode).to.eq(200);
            expect(response.body.imported).to.eq(105);
            expect(response.body.unusedValuesTotal).to.eq(210);
            expect(response.body.unusedValues).to.have.length(200);
        });

        cy.get("#summary-card").should("be.visible");
        cy.get("#summary-unused-notice").should("contain.text", "could not use 210 values");
        cy.get("#summary-unused-shown").should("be.visible").and("contain.text", "Showing the first 200 of 210");
        cy.get("#summary-unused-values tbody tr").should("have.length", 200);

        cy.get("#summary-check-import").click();
        cy.location("pathname").should("match", /\/admin\/import\/batches\/\d+$/);
        cy.get("#importBatchUnusedNotice").should("be.visible").and("contain.text", "could not use 210 values");
        cy.get("#importBatchUnusedShown").should("contain.text", "Showing the first 200 of 210");
        cy.get("#importBatchUnusedValues tbody tr").should("have.length", 200);

        cy.contains("button", "Remove Import Batch").click();
        cy.get(".bootbox-confirm .bootbox-accept").click();
        cy.contains('[role="alert"]', "Import batch removed.", { timeout: 120000 }).should("be.visible");
    });

    it("keeps a repeated household envelope on the family and leaves the person unset", () => {
        const csv = [
            "FamilyID,FirstName,LastName,Envelope",
            `7102,Cara,${lastName},301`,
            `7102,Drew,${lastName},301`,
        ].join("\n");

        visitPeopleImport();
        attach(csv, "repeated-envelope.csv");
        cy.get("#execute-import").click();
        cy.get("#summary-card").should("be.visible");
        cy.get("#summary-unused-values").should("not.be.visible");
        cy.request("GET", `/api/search/${lastName}`).then(({ body }) => {
            const persons = body.find((group) => group.text.startsWith("Persons"));
            const drew = (persons?.children || []).find((child) => child.text.startsWith("Drew "));
            const personId = drew.uri.match(/\/people\/view\/(\d+)/)[1];
            cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).then(({ body: person }) => {
                expect(Number(person.Envelope || 0)).to.eq(0);
                cy.makePrivateAdminAPICall("GET", `/api/family/${person.FamId}`, null, 200).then(({ body: family }) => {
                    expect(Number(family.Envelope)).to.eq(301);
                });
            });
        });
    });

    it("reports malformed birthday parts and unused family values by source row", () => {
        const householdLastName = `${lastName}Household`;
        const externalPersonId = `${householdLastName}-person`;
        const externalFamilyId = `${householdLastName}-family`;
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");
        visitPeopleImport();
        attach(
            [
                "FirstName,LastName,ExternalPersonID,ExternalFamilyID,BirthMonth,BirthDay,SecondAddress1",
                `Alex,${householdLastName},${externalPersonId},${externalFamilyId},09,08,1 Oak St`,
            ].join("\n"),
            "saved-household.csv",
        );
        cy.get("#execute-import").click();
        cy.wait("@execute").its("response.body.unusedValuesTotal").should("eq", 0);
        cy.get("#restart-import-summary").click();

        attach(
            [
                "FirstName,LastName,ExternalPersonID,ExternalFamilyID,FamilyID,BirthMonth,BirthDay,WeddingDate,SecondAddress1,SecondCity,MailingAddress,Emergency Phone,Single Parent",
                `,,${externalPersonId},,,3abc,14.5,,2 Oak St,,,,`,
                `Blair,${householdLastName},,${externalFamilyId},,,,2010-03-04,3 Oak St,,,555-0101,Yes`,
                `Casey,${householdLastName},,,new,04,05,2011-05-06,4 Oak St,,Yes,,`,
                `Ellis,${householdLastName},,,new,,,2011-05-06,4 Oak St,,True,,`,
                `Dana,${householdLastName},,,new,,,2012-05-06,5 Oak St,Springfield,0,555-0102,Yes`,
            ].join("\n"),
            "unused-household-values.csv",
        );
        cy.get("#execute-import").click();
        cy.get("#accept-duplicate-recommendations").click();
        cy.get("#execute-group-import").click();
        cy.wait("@execute").then(({ response }) => {
            expect(response.statusCode).to.eq(200);
            expect(response.body.updated).to.eq(1);
        });

        const creationRow = "This value is only imported on the row that creates the family";
        const newFamily = "This value is only imported for families created by this import";
        const expected = [
            ["2", `Alex ${householdLastName}`, "Birth Month", "3abc", "Not a month from 1 to 12"],
            ["2", `Alex ${householdLastName}`, "Birth Day", "14.5", "Not a day from 1 to 31"],
            ["2", `Alex ${householdLastName}`, "Second Address 1", "2 Oak St", creationRow],
            ["3", `Blair ${householdLastName}`, "Wedding Date", "2010-03-04", creationRow],
            ["3", `Blair ${householdLastName}`, "Second Address 1", "3 Oak St", creationRow],
            ["3", `Blair ${householdLastName}`, "Emergency Phone", "555-0101", newFamily],
            ["3", `Blair ${householdLastName}`, "Single Parent", "Yes", newFamily],
            ["6", `Dana ${householdLastName}`, "Wedding Date", "2012-05-06", creationRow],
            ["6", `Dana ${householdLastName}`, "Second Address 1", "5 Oak St", creationRow],
            ["6", `Dana ${householdLastName}`, "Second City", "Springfield", creationRow],
            ["6", `Dana ${householdLastName}`, "Mailing Address", "0", creationRow],
        ].sort();
        cy.get("#summary-unused-notice").should("contain.text", `could not use ${expected.length} values`);
        unusedRows("#summary-unused-values").then((rows) => expect(rows.sort()).to.deep.eq(expected));
        cy.get("#summary-check-import").click();
        cy.get("#importBatchMatches").should("not.exist");
        unusedRows("#importBatchUnusedValues").then((rows) => expect(rows.sort()).to.deep.eq(expected));

        cy.request(`/api/persons/search/${householdLastName}`).its("body").then((people) => {
            expect(people).to.have.length(5);
            const idOf = (firstName) => people.find(({ text }) => text.startsWith(`${firstName} `)).objid;
            cy.request(`/api/person/${idOf("Alex")}`).its("body").then((person) => {
                expect(person).to.include({ BirthMonth: 9, BirthDay: 8 });
                cy.request(`/api/person/${idOf("Blair")}`).its("body.FamId").should("eq", person.FamId);
                cy.request(`/api/family/${person.FamId}`).its("body.SecondAddress1").should("eq", "1 Oak St");
                cy.request(`/api/people/properties/family/${person.FamId}`).its("body").should((properties) => {
                    expect(properties.map(({ name }) => name)).not.to.include("Single Parent");
                });
            });
            cy.request(`/api/person/${idOf("Casey")}`).its("body").then((person) => {
                expect(person).to.include({ BirthMonth: 4, BirthDay: 5 });
                cy.request(`/api/person/${idOf("Dana")}`).its("body.FamId").should("eq", person.FamId);
                cy.request(`/api/family/${person.FamId}`).its("body.SecondAddress1").should("eq", "4 Oak St");
                cy.request(`/api/people/properties/family/${person.FamId}`).its("body").should((properties) => {
                    expect(properties.map(({ name }) => name)).to.include("Single Parent");
                });
            });
        });
    });

    it("reports a later household envelope that differs from the family number", () => {
        const csv = [
            "FamilyID,FirstName,LastName,Envelope",
            `7101,Ann,${lastName},201`,
            `7101,Ben,${lastName},202`,
        ].join("\n");

        visitPeopleImport();
        attach(csv, "different-envelope.csv");
        cy.get("#execute-import").click();
        cy.get("#summary-unused-values").should("be.visible");
        unusedRows("#summary-unused-values").then((rows) => {
            expect(rows.map(([, , field, value]) => [field, value])).to.deep.eq([["Envelope", "202"]]);
        });
        cy.request("GET", `/api/search/${lastName}`).then(({ body }) => {
            const persons = body.find((group) => group.text.startsWith("Persons"));
            const ben = (persons?.children || []).find((child) => child.text.startsWith("Ben "));
            const personId = ben.uri.match(/\/people\/view\/(\d+)/)[1];
            cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).then(({ body: person }) => {
                expect(Number(person.Envelope || 0)).to.eq(0);
                cy.makePrivateAdminAPICall("GET", `/api/family/${person.FamId}`, null, 200).then(({ body: family }) => {
                    expect(Number(family.Envelope)).to.eq(201);
                });
            });
        });
    });

    it("still reports a clean run when every value was used", () => {
        const csv = [
            "FamilyID,FirstName,LastName,Classification,BirthDate,Gender,FamilyRole,Envelope",
            `7003,Frank,${lastName},Member,1975-03-04,Male,Head of Household,77`,
        ].join("\n");

        visitPeopleImport();
        attach(csv, "clean-values.csv");
        cy.get("#execute-import").click();
        cy.get("#summary-card").should("be.visible");
        cy.get("#summary-unused-values").should("not.be.visible");
        cy.get("#summary-check-import").click();
        cy.get("#importBatchMatches").should("be.visible");
        cy.get("#importBatchUnusedValues").should("not.exist");
    });
});
