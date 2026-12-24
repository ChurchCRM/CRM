/// <reference types="cypress" />

describe("An administrator records the church's own member numbers", () => {
    const lastName = `ExtIdSpec${Date.now()}`;
    let customFieldId;
    let reimportFieldId;
    let importFamilyId;

    const peopleByFirstName = (surname = lastName) =>
        cy.request(`/api/persons/search/${surname}`).then(({ body }) => {
            const people = {};
            body.forEach(({ objid }) => {
                cy.request(`/api/person/${objid}`).then(({ body: person }) => {
                    people[person.FirstName] = person;
                });
            });
            return cy.wrap(people);
        });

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
            cy.cleanupImportedPeople(body.map((hit) => hit.objid));
        });
        if (importFamilyId) {
            cy.cleanupFamilies([importFamilyId]);
        }
        if (customFieldId) {
            cy.makePrivateAdminAPICall("DELETE", `/admin/api/system/custom-fields/person/${customFieldId}`, null, 200);
        }
        if (reimportFieldId) {
            cy.makePrivateAdminAPICall("DELETE", `/admin/api/system/custom-fields/person/${reimportFieldId}`, null, 200);
        }
    });

    it("sets an External Person ID in the editor and loads more from a CSV", () => {
        cy.visit("/people/person/new");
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
            cy.visit(`/people/person/${people.Edited.Id}/edit`);
            cy.get("#ExternalID").should("have.value", "0001042").clear();
            cy.get('button[name="PersonSubmit"]').click();
            cy.get("#person-profile-header").should("be.visible");
            cy.get("#personExternalId").should("not.exist");
        });
    });

    it("rejects an External Person ID over 50 characters in the editor without saving", () => {
        const fifty = "A".repeat(50);
        const multibyteFifty = "名".repeat(50);
        // 50 characters, but 100 UTF-16 code units: an HTML maxlength would cut it short.
        const astralFifty = "😀".repeat(50);

        const enterExternalId = (value) => {
            cy.get("#ExternalID").invoke("val", value);
        };
        const saveAndReturnTo = (personId) => {
            cy.get('button[name="PersonSubmit"]').click();
            cy.get("#person-profile-header").should("be.visible");
            cy.visit(`/people/person/${personId}/edit`);
        };
        const storedExternalId = (personId) => cy.request(`/api/person/${personId}`).its("body.ExternalId");

        cy.visit("/people/person/new");
        cy.get("#ExternalID").should("not.have.attr", "maxlength");
        cy.get("#FirstName").type("Limit");
        cy.get("#LastName").type(lastName);
        cy.get("#ExternalID").type("007");
        cy.get('button[name="PersonSubmit"]').click();
        cy.get("#personExternalId").should("contain.text", "007");

        peopleByFirstName().then((people) => {
            const personId = people.Limit.Id;
            storedExternalId(personId).should("eq", "007");

            cy.visit(`/people/person/${personId}/edit`);
            cy.get("#FirstName").clear().type("Renamed");
            enterExternalId(`${fifty}B`);
            cy.get('button[name="PersonSubmit"]').click();
            cy.get(".alert-danger").should("contain.text", "Changes not saved");
            cy.get("#ExternalIDError").should("contain.text", "at most 50 characters").and("contain.text", "51");
            cy.get("#ExternalID").should("have.value", `${fifty}B`);
            cy.get("#FirstName").should("have.value", "Renamed");
            cy.request(`/api/person/${personId}`).then(({ body }) => {
                expect(body.FirstName).to.eq("Limit");
                expect(body.ExternalId).to.eq("007");
            });

            cy.visit(`/people/person/${personId}/edit`);
            enterExternalId(fifty);
            saveAndReturnTo(personId);
            storedExternalId(personId).should("eq", fifty);

            enterExternalId("0");
            saveAndReturnTo(personId);
            storedExternalId(personId).should("eq", "0");
            cy.get("#ExternalID").should("have.value", "0");

            enterExternalId(multibyteFifty);
            saveAndReturnTo(personId);
            storedExternalId(personId).should("eq", multibyteFifty);

            enterExternalId(`${multibyteFifty}名`);
            cy.get('button[name="PersonSubmit"]').click();
            cy.get("#ExternalIDError").should("contain.text", "at most 50 characters").and("contain.text", "51");
            storedExternalId(personId).should("eq", multibyteFifty);

            cy.visit(`/people/person/${personId}/edit`);
            enterExternalId(astralFifty);
            saveAndReturnTo(personId);
            storedExternalId(personId).should("eq", astralFifty);

            enterExternalId(`${astralFifty}😀`);
            cy.get('button[name="PersonSubmit"]').click();
            cy.get("#ExternalIDError").should("contain.text", "at most 50 characters").and("contain.text", "51");
            storedExternalId(personId).should("eq", astralFifty);
        });
    });

    it("names the effective ID column of a short CSV row and rejects the whole file", () => {
        const multibyteFifty = "番".repeat(50);
        const tooLong = `${multibyteFifty}番`;
        const rows = (thirdRowId) =>
            [
                "FirstName,LastName,Member Code,Given Name,Replacement Code",
                `EarlierName,${lastName},${tooLong},BatchZeros,007`,
                `BatchLong,${lastName},${thirdRowId}`,
                `BatchZero,${lastName},0`,
                `SkippedBlankName,${lastName},${tooLong},`,
            ].join("\n");
        const mapIdColumns = () => {
            cy.get('.mapping-select[data-header="Member Code"]').select("ExternalPersonID");
            cy.get('.mapping-select[data-header="Replacement Code"]').select("ExternalPersonID");
            cy.get('.mapping-select[data-header="Given Name"]').should("have.value", "FirstName");
        };

        cy.visit("/people/person/new");
        cy.get("#FirstName").type("Existing");
        cy.get("#LastName").type(lastName);
        cy.get("#ExternalID").type("0042");
        cy.get('button[name="PersonSubmit"]').click();
        cy.get("#personExternalId").should("contain.text", "0042");

        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");
        uploadCsv("over-limit.csv", `${rows(tooLong)}\n`);
        mapIdColumns();
        cy.get("#execute-import").click();

        cy.wait("@execute").then(({ response }) => {
            expect(response.statusCode).to.eq(400);
            expect(response.body.rowErrors).to.have.length(1);
            expect(response.body.rowErrors[0]).to.include({ row: 3, column: "Member Code", field: "ExternalPersonID" });
        });
        cy.get('#crm-toasts .toast[data-type="danger"]')
            .should("contain.text", "Nothing was imported")
            .and("contain.text", 'Row 3, column "Member Code" (External Person ID): 51 characters, the limit is 50.');
        cy.get("#upload-card").should("be.visible");
        cy.get("#summary-card").should("not.be.visible");

        peopleByFirstName().then((people) => {
            expect(Object.keys(people).filter((name) => /^(Batch|EarlierName|SkippedBlankName)/.test(name))).to.be.empty;
            expect(people.Existing.ExternalId).to.eq("0042");
        });

        uploadCsv("corrected.csv", `${rows(multibyteFifty)}\n`);
        mapIdColumns();
        cy.get("#execute-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "3");

        peopleByFirstName().then((people) => {
            expect(people.BatchZeros.ExternalId).to.eq("007");
            expect(people.BatchLong.ExternalId).to.eq(multibyteFifty);
            expect(people.BatchZero.ExternalId).to.eq("0");
            expect(people.Existing.ExternalId).to.eq("0042");
        });
    });

    it("auto-maps the template column", () => {
        uploadCsv("external-ids-header.csv", "FirstName,LastName,ExternalPersonID\n");
        cy.get('.mapping-select[data-header="ExternalPersonID"]').should("have.value", "ExternalPersonID");
    });

    it("updates the same people and keeps their household when a CSV is imported again", () => {
        const headers = "FirstName,LastName,ExternalPersonID,FamilyID,Email";
        const householdName = `${lastName}House`;
        const primaryId = `000${householdName}-1`;
        const secondaryId = `000${householdName}-2`;
        const originalEmail = "csv-reimport@example.com";
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");

        uploadCsv("household.csv", [
            headers,
            `Original,${householdName},${primaryId},household,${originalEmail}`,
            `Sibling,${householdName},${secondaryId},household,`,
        ].join("\n"));
        cy.get("#execute-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "2");
        cy.get("#summary-families").should("have.text", "1");

        peopleByFirstName(householdName).then(({ Original, Sibling }) => {
            importFamilyId = Original.FamId;
            expect(importFamilyId).to.be.greaterThan(0);
            expect(Sibling.FamId).to.eq(importFamilyId);
            cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
            uploadCsv("revised-household.csv", [
                headers,
                `Renamed,${householdName},${primaryId},household,`,
                `Sibling,${householdName},${secondaryId},household,`,
            ].join("\n"));
            cy.get("#execute-import").click();
            cy.get("#duplicate-review-rows tr").should("have.length", 2);
            cy.get("#accept-duplicate-recommendations").click();
            cy.get("#execute-group-import").click();
            cy.wait("@execute").its("response.statusCode").should("eq", 200);
            cy.get("#summary-imported").should("have.text", "0");
            cy.get("#summary-updated").should("have.text", "2");
            cy.get("#summary-household-notice").should("be.visible");
            cy.get("#summary-families").should("have.text", "0");
            cy.request(`/api/persons/search/${householdName}`).its("body").should((matches) => {
                expect(matches.map(({ objid }) => Number(objid))).to.have.members([Original.Id, Sibling.Id]);
            });
            cy.request(`/api/person/${Original.Id}`).its("body").should("include", {
                FirstName: "Renamed",
                FamId: importFamilyId,
                Email: originalEmail,
            });
            cy.request(`/api/person/${Sibling.Id}`).its("body.FamId").should("eq", importFamilyId);
        });
    });

    it("keeps the saved name when a re-imported row leaves the name cells blank", () => {
        const surname = `${lastName}Blank`;
        const group = `${surname} Study`;
        const externalId = `${surname}-1`;
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");

        uploadCsv("blank-name.csv", `FirstName,LastName,ExternalPersonID\nKept,${surname},${externalId}\n`);
        cy.get("#execute-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "1");

        peopleByFirstName(surname).then(({ Kept }) => {
            cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
            uploadCsv("blank-name-again.csv", [
                "FirstName,LastName,ExternalPersonID,Email,Group",
                `,,${externalId},blank-name@example.com,${group}`,
                `New,,${surname}-2,,${group}`,
            ].join("\n"));
            cy.get("#import-group-type").select("Bible Study");
            cy.get("#preview-import").click();
            cy.get("#duplicate-review-rows tr").should("have.length", 1).and("contain.text", `Kept ${surname}`);
            cy.get("#accept-duplicate-recommendations").click();
            cy.get("#execute-group-import").click();
            cy.wait("@execute").its("response.statusCode").should("eq", 200);
            cy.get("#summary-imported").should("have.text", "0");
            cy.get("#summary-updated").should("have.text", "1");
            cy.get("#summary-skipped").should("have.text", "1");

            cy.request(`/api/person/${Kept.Id}`).its("body").should("include", {
                FirstName: "Kept",
                LastName: surname,
                Email: "blank-name@example.com",
            });
            cy.request("/api/groups/").its("body").then((groups) => {
                const { Id } = groups.find(({ Name }) => Name === group);
                cy.request(`/api/groups/${Id}/members`).its("body.Person2group2roleP2g2rs").should((members) => {
                    expect(members.map(({ Person }) => Person.FirstName)).to.deep.eq(["Kept"]);
                });
                cy.makePrivateAdminAPICall("DELETE", `/api/groups/${Id}`, null, 200);
            });
        });
    });

    it("updates a person saved without a first name when the re-imported first name cell is blank", () => {
        const surname = `${lastName}NoFirst`;
        const group = `${surname} Study`;
        const externalId = `${surname}-1`;
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");

        // The person editor saves a last name with no first name.
        cy.visit("/people/person/new");
        cy.get("#LastName").type(surname);
        cy.get("#ExternalID").type(externalId);
        cy.get('button[name="PersonSubmit"]').click();
        cy.get("#personExternalId").should("contain.text", externalId);

        peopleByFirstName(surname).then((people) => {
            const [saved] = Object.values(people);
            cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
            uploadCsv("blank-first.csv", [
                "FirstName,LastName,ExternalPersonID,Email,Group",
                `,${surname},${externalId},no-first@example.com,${group}`,
                `,${surname},${surname}-2,,${group}`,
            ].join("\n"));
            cy.get("#import-group-type").select("Bible Study");
            cy.get("#preview-import").click();
            cy.get("#duplicate-review-rows tr").should("have.length", 1).and("contain.text", surname);
            cy.get("#duplicate-review-rows select option").then((options) => {
                expect([...options].map((option) => option.value)).to.deep.eq(["", String(saved.Id)]);
            });
            cy.get("#accept-duplicate-recommendations").click();
            cy.get("#execute-group-import").click();
            cy.wait("@execute").its("response.statusCode").should("eq", 200);
            // The second row would create a person, which still takes both names.
            cy.get("#summary-imported").should("have.text", "0");
            cy.get("#summary-updated").should("have.text", "1");
            cy.get("#summary-skipped").should("have.text", "1");

            cy.request(`/api/person/${saved.Id}`).its("body").should((person) => {
                expect(person.FirstName || "").to.eq("");
                expect(person.LastName).to.eq(surname);
                expect(person.Email).to.eq("no-first@example.com");
            });
            cy.request(`/api/persons/search/${surname}`).its("body").should((matches) => {
                expect(matches.map(({ objid }) => Number(objid))).to.deep.eq([saved.Id]);
            });
            cy.request("/api/groups/").its("body").then((groups) => {
                const { Id } = groups.find(({ Name }) => Name === group);
                cy.request(`/api/groups/${Id}/members`).its("body.Person2group2roleP2g2rs").should((members) => {
                    expect(members.map(({ Person }) => Person.LastName)).to.deep.eq([surname]);
                });
                cy.makePrivateAdminAPICall("DELETE", `/api/groups/${Id}`, null, 200);
            });
        });
    });

    it("refuses to keep a blank-name row as a separate person", () => {
        const surname = `${lastName}Solo`;
        const externalId = `${surname}-1`;
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");

        uploadCsv("solo.csv", `FirstName,LastName,ExternalPersonID\nSolo,${surname},${externalId}\n`);
        cy.get("#execute-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);

        peopleByFirstName(surname).then(({ Solo }) => {
            cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
            uploadCsv("solo-blank.csv", `FirstName,LastName,ExternalPersonID\n,,${externalId}\n`);
            cy.get("#execute-import").click();
            cy.get("#duplicate-review-rows tr").should("have.length", 1).and("contain.text", `Solo ${surname}`);
            cy.get("#duplicate-review-rows select option").then((options) => {
                expect([...options].map((option) => option.value)).to.deep.eq(["", String(Solo.Id)]);
            });
            cy.get("#accept-duplicate-recommendations").click();
            // The page offers no Keep Both here, so send the decision the server must refuse.
            cy.intercept("POST", "**/admin/api/import/csv/execute", (req) => {
                for (const line of Object.keys(req.body.duplicateDecisions)) {
                    req.body.duplicateDecisions[line] = "both";
                }
            }).as("forged");
            cy.get("#execute-group-import").click();
            cy.wait("@forged").its("response").should((response) => {
                expect(response.statusCode).to.eq(400);
                expect(response.body.message).to.eq("Review the possible duplicates before importing.");
            });
            cy.request(`/api/persons/search/${surname}`).its("body").should((matches) => {
                expect(matches.map(({ objid }) => Number(objid))).to.deep.eq([Solo.Id]);
            });
        });
    });

    it("skips a second row repeating an External Person ID when no Group is mapped", () => {
        const surname = `${lastName}Repeat`;
        const externalId = `${surname}-1`;
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");

        uploadCsv("repeated-id.csv", [
            "FirstName,LastName,ExternalPersonID",
            `First,${surname},${externalId}`,
            `Second,${surname},${externalId}`,
        ].join("\n"));
        cy.get("#execute-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "1");
        cy.get("#summary-updated").should("have.text", "0");
        cy.get("#summary-skipped").should("have.text", "1");
        cy.get("#summary-families").should("have.text", "1");

        peopleByFirstName(surname).then((people) => {
            expect(Object.keys(people)).to.deep.eq(["First"]);
            expect(people.First.ExternalId).to.eq(externalId);
        });
    });

    it("keeps saved Gender, Grade, Envelope and custom-field values when re-imported cells are blank or unrecognized", () => {
        const surname = `${lastName}Unreadable`;
        const externalId = `${surname}-1`;
        // #newFieldName caps at maxlength=40, so keep the name short and unique.
        const fieldName = `Reimport Flag ${String(Date.now()).slice(-8)}`;
        const familyEnvelope = 7000000 + (Date.now() % 100000);
        const personEnvelope = familyEnvelope + 1;
        const headers = `FirstName,LastName,ExternalPersonID,Gender,Grade,Envelope,${fieldName}`;
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");

        const reimport = (fileName, gender, grade, envelope, flag) => {
            cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
            uploadCsv(fileName, [headers, `Kept,${surname},${externalId},${gender},${grade},${envelope},${flag}`].join("\n"));
            cy.get("#execute-import").click();
            cy.get("#duplicate-review-rows tr").should("have.length", 1).and("contain.text", `Kept ${surname}`);
            cy.get("#accept-duplicate-recommendations").click();
            cy.get("#execute-group-import").click();
            cy.wait("@execute").its("response.statusCode").should("eq", 200);
            cy.get("#summary-imported").should("have.text", "0");
            cy.get("#summary-updated").should("have.text", "1");
        };

        const expectSavedValues = (personId, envelope) => {
            cy.request(`/api/person/${personId}`).then(({ body }) => {
                expect(body.Gender).to.eq(2);
                expect(body.GradeId).to.eq(8);
                expect(Number(body.Envelope || 0)).to.eq(envelope);
                const flag = body.singlePersonCustom.find((entry) => entry.id === reimportFieldId);
                expect(flag, "custom-field value").to.exist;
                expect(flag.value).to.eq("true");
            });
        };

        cy.visit("/admin/people/custom-fields");
        cy.get("#newFieldType").select("1");
        cy.get("#newFieldName").type(fieldName);
        cy.get('button[name="addField"]').click();
        cy.get(`input[value="${fieldName}"]`)
            .closest("tr")
            .find(".js-delete-field")
            .invoke("attr", "data-field-id")
            .then((fieldId) => {
                reimportFieldId = fieldId;
            });

        cy.then(() => {
            uploadCsv("unreadable.csv", [headers, `Kept,${surname},${externalId},Female,3RD,${familyEnvelope},Yes`].join("\n"));
            cy.get(`.mapping-select[data-header="${fieldName}"]`).should("have.value", `pcustom_${reimportFieldId}`);
            cy.get("#execute-import").click();
            cy.wait("@execute").its("response.statusCode").should("eq", 200);
            cy.get("#summary-imported").should("have.text", "1");
        });

        peopleByFirstName(surname).then(({ Kept }) => {
            // A new household keeps its envelope number on the family.
            expectSavedValues(Kept.Id, 0);
            cy.request(`/api/family/${Kept.FamId}`).then(({ body }) => expect(Number(body.Envelope)).to.eq(familyEnvelope));

            reimport("unreadable-blank.csv", "", "", "", "");
            expectSavedValues(Kept.Id, 0);
            cy.request(`/api/family/${Kept.FamId}`).then(({ body }) => expect(Number(body.Envelope)).to.eq(familyEnvelope));

            // A readable envelope on a later import lands on the person.
            reimport("unreadable-envelope.csv", "", "", personEnvelope, "");
            expectSavedValues(Kept.Id, personEnvelope);

            reimport("unreadable-text.csv", "Unknownish", "Not A Grade", "7B", "maybe");
            expectSavedValues(Kept.Id, personEnvelope);
            cy.request(`/api/family/${Kept.FamId}`).then(({ body }) => expect(Number(body.Envelope)).to.eq(familyEnvelope));
        });
    });

    it("preserves a custom-field mapping and distinguishes both columns in the template", () => {
        cy.visit("/admin/people/custom-fields");
        cy.get("#newFieldType").select("1");
        cy.get("#newFieldName").type("ExternalPersonID");
        cy.get('button[name="addField"]').click();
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
