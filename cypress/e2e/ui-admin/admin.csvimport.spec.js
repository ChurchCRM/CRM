import { visitPeopleImport } from "../../support/people-import";

describe(
    "CSVImport",
    {
        retries: {
            runMode: 0,
            openMode: 0,
        },
    },
    () => {
        // Every test ends with cy.request()/makePrivateAdminAPICall() to verify
        // imported state, which resets the PHP session on the server. The next
        // test's cached cy.session() cookie then points at a dead server session
        // and cy.visit() lands on the login page — "#csvFile never found". The
        // cy.session() cache (with or without forceLogin) does NOT fix this
        // because it only restores the client cookie, not the server-side PHP
        // session. Bypass cy.session() entirely with a direct form login:
        // clearCookies → POST /session/begin → verify we landed past login.

        beforeEach(() => {
            cy.adminRequestLogin();
        });

        // The importer creates real people and families, and nothing used to
        // remove them — one pass left 22 people and 8 families behind (#9769).
        // Every fixture gives its rows a distinctive LastName, so the imported
        // records can be found again and deleted by family (which takes the
        // members with it) and then by person for anyone unaffiliated.
        const IMPORTED_LAST_NAMES = [
            "ImportTest",
            "EmailImportCheck",
            "BirthDateImportCheck",
            "ExtTest",
            "ExtSfxTest",
            "BareYrTest",
            "CountryTest",
            "ClsRoleTest",
            "GradeImportTest",
            "EmojiTest",
        ];

        after(() => {
            const personIds = [];

            IMPORTED_LAST_NAMES.forEach((lastName) => {
                cy.makePrivateAdminAPICall(
                    "GET",
                    `/api/persons/search/${lastName}`,
                    null,
                    200,
                ).then((resp) => {
                    (resp.body || []).forEach((hit) => {
                        if (hit.objid) {
                            personIds.push(hit.objid);
                        }
                    });
                });
            });

            cy.then(() => {
                const familyIds = [];
                personIds.forEach((personId) => {
                    cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, [
                        200, 404,
                    ]).then((resp) => {
                        const familyId = Number(resp.body?.FamId || 0);
                        if (familyId > 0 && !familyIds.includes(familyId)) {
                            familyIds.push(familyId);
                        }
                    });
                });

                cy.then(() => {
                    cy.cleanupFamilies(familyIds);
                    cy.cleanupPeople(personIds);
                });
            });
        });

        it("Verify CSV Import", () => {
            visitPeopleImport();
            // Attach file to the hidden file input (force needed since it's d-none)
            cy.get("#csvFile").selectFile("cypress/fixtures/test_import.csv", { force: true });
            // Submit the upload form
            cy.get("#csv-import-form").submit();
            // Mapping step should appear — all columns in fixture are auto-mapped
            cy.get("#mapping-card").should("be.visible");
            // Execute the import
            cy.get("#execute-import").click();
            // Summary card should show successful results
            cy.get("#summary-card").should("be.visible");
            cy.get("#summary-imported").should("not.have.text", "0");
            // Verify at least the 5 members from this import exist (test DB may have prior runs)
            cy.request("GET", "/api/search/ImportTest").then((response) => {
                expect(response.status).to.eq(200);
                const personsGroup = response.body.find((g) => g.text.startsWith("Persons"));
                expect(personsGroup.children.length).to.be.at.least(5);
            });
        });

        it("Verify the import page shows the example rows the template no longer carries", () => {
            visitPeopleImport();
            cy.get("#csv-template-example summary").click();
            cy.get("#csv-template-example").should("contain.text", "The template starts empty")
                .find("tbody tr").should("have.length", 3).first().should("contain.text", "1001").and("contain.text", "Smith");
        });

        it("Verify CSV Import waits until First Name and Last Name are both mapped", () => {
            visitPeopleImport();
            cy.get("#csvFile").selectFile("cypress/fixtures/test_import.csv", { force: true });
            cy.get("#csv-import-form").submit();
            cy.get('#mapping-tbody .mapping-select[data-header="LastName"]').select("");
            cy.get("#execute-import").click();
            cy.contains('#crm-toasts .toast[data-type="danger"]', "Map a column to First Name and a column to Last Name. Rows without both names cannot be imported.").should("be.visible");
            cy.get("#summary-card").should("have.class", "d-none");
            cy.get("#mapping-card").should("be.visible");
        });

        it("Verify CSV Import keeps each row's email on its person and gives the family none", () => {
            visitPeopleImport();
            cy.fixture("test_import.csv", "utf8").then((csv) => {
                cy.get("#csvFile").selectFile({
                    contents: Cypress.Buffer.from(csv.replaceAll("ImportTest", "EmailImportCheck")),
                    fileName: "test_import.csv",
                    mimeType: "text/csv",
                }, { force: true });
            });
            cy.get("#csv-import-form").submit();
            cy.get("#mapping-card").should("be.visible");
            cy.get("#execute-import").click();
            cy.get("#summary-card").should("be.visible");

            cy.request("GET", "/api/search/EmailImportCheck").then((response) => {
                const personsGroup = response.body.find((g) => g.text.startsWith("Persons"));
                const hit = personsGroup.children.find((child) => child.text.startsWith("noBday "));
                const personId = hit.uri.match(/\/people\/view\/(\d+)/)[1];
                cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).then((resp) => {
                    expect(resp.body.Email).to.eq("noBday@example.com");
                    cy.makePrivateAdminAPICall("GET", `/api/family/${resp.body.FamId}`, null, 200).then((family) => {
                        expect(family.body).to.not.have.property("Email");
                    });
                });
            });
        });

        it("Verify CSV Import sets BirthDate correctly for mixed date formats", () => {
            visitPeopleImport();
            cy.fixture("test_import.csv", "utf8").then((csv) => {
                cy.get("#csvFile").selectFile({
                    contents: Cypress.Buffer.from(csv.replaceAll("ImportTest", "BirthDateImportCheck")),
                    fileName: "test_import.csv",
                    mimeType: "text/csv",
                }, { force: true });
            });
            cy.get("#csv-import-form").submit();
            cy.get("#mapping-card").should("be.visible");
            cy.get("#execute-import").click();
            cy.get("#summary-card").should("be.visible");

            cy.request("GET", "/api/search/BirthDateImportCheck").then((response) => {
                expect(response.status).to.eq(200);
                const personsGroup = response.body.find((g) =>
                    g.text.startsWith("Persons"),
                );
                expect(personsGroup).to.exist;

                // Build a map of first-name → personId from the search results
                const nameToId = {};
                personsGroup.children.forEach((child) => {
                    const match = child.uri.match(/\/people\/view\/(\d+)/);
                    if (match) {
                        // child.text is "FirstName LastName"
                        const firstName = child.text.split(" ")[0];
                        nameToId[firstName] = match[1];
                    }
                });

                // hasBday: YYYY-MM-DD format → year=2001, month=7, day=4
                const hasBdayId = nameToId["hasBday"];
                expect(hasBdayId, "Expected imported person hasBday to exist").to.exist;
                cy.makePrivateAdminAPICall("GET", `/api/person/${hasBdayId}`, null, 200).then((resp) => {
                    expect(resp.body.BirthMonth).to.eq(7);
                    expect(resp.body.BirthDay).to.eq(4);
                    expect(resp.body.BirthYear).to.eq(2001);
                });

                // noYrBday: 0000-MM-DD format → month=7, day=4, year should be 0 or null (no year stored)
                const noYrBdayId = nameToId["noYrBday"];
                expect(noYrBdayId, "Expected imported person noYrBday to exist").to.exist;
                cy.makePrivateAdminAPICall("GET", `/api/person/${noYrBdayId}`, null, 200).then((resp) => {
                    expect(resp.body.BirthMonth).to.eq(7);
                    expect(resp.body.BirthDay).to.eq(4);
                    expect(resp.body.BirthYear).to.be.oneOf([0, null]);
                });

                // slashBday: M/D/YYYY format → year=2001, month=7, day=4
                const slashBdayId = nameToId["slashBday"];
                expect(slashBdayId, "Expected imported person slashBday to exist").to.exist;
                cy.makePrivateAdminAPICall("GET", `/api/person/${slashBdayId}`, null, 200).then((resp) => {
                    expect(resp.body.BirthMonth).to.eq(7);
                    expect(resp.body.BirthDay).to.eq(4);
                    expect(resp.body.BirthYear).to.eq(2001);
                });

                // slashNoYrBday: M/D format (no year) → month=7, day=4, year should be 0 or null (no year stored)
                const slashNoYrBdayId = nameToId["slashNoYrBday"];
                expect(slashNoYrBdayId, "Expected imported person slashNoYrBday to exist").to.exist;
                cy.makePrivateAdminAPICall("GET", `/api/person/${slashNoYrBdayId}`, null, 200).then((resp) => {
                    expect(resp.body.BirthMonth).to.eq(7);
                    expect(resp.body.BirthDay).to.eq(4);
                    expect(resp.body.BirthYear).to.be.oneOf([0, null]);
                });
            });
        });

        it("Verify CSV Import sets custom fields and properties", () => {
            // Fixture headers: "Highest Degree Received" (person custom c3, seed.sql),
            // "Disabled" (person property pro_ID 1), "Single Parent" (family property pro_ID 2)
            visitPeopleImport();
            cy.get("#csvFile").selectFile("cypress/fixtures/test_extension_import.csv", { force: true });
            cy.get("#csv-import-form").submit();
            cy.get("#mapping-card").should("be.visible");

            // Extension fields should appear as <optgroup>s in the mapping selects
            cy.get("#mapping-tbody select.mapping-select")
                .first()
                .find("optgroup")
                .then(($optgroups) => {
                    const labels = $optgroups.map((_, el) => el.getAttribute("label")).get();
                    expect(labels).to.include("Person Custom");
                    expect(labels).to.include("Person Property");
                    expect(labels).to.include("Family Property");
                });

            // autoMapHeader() must match custom/property column labels case-insensitively —
            // verify the dropdown row for each extension header has the right option pre-selected.
            cy.get('#mapping-tbody select.mapping-select[data-header="Highest Degree Received"]').should(
                ($sel) => expect($sel.val()).to.match(/^pcustom_c\d+$/),
            );
            cy.get('#mapping-tbody select.mapping-select[data-header="Disabled"]').should(
                ($sel) => expect($sel.val()).to.equal("pprop_1"),
            );
            cy.get('#mapping-tbody select.mapping-select[data-header="Single Parent"]').should(
                ($sel) => expect($sel.val()).to.equal("fprop_2"),
            );

            cy.get("#execute-import").click();
            cy.get("#summary-card", { timeout: 20000 }).should("be.visible");
            cy.get("#summary-imported").should("not.have.text", "0");

            cy.request("GET", "/api/search/ExtTest").then((response) => {
                expect(response.status).to.eq(200);
                const personsGroup = response.body.find((g) => g.text.startsWith("Persons"));
                expect(personsGroup, "ExtTest persons found").to.exist;
                expect(personsGroup.children).to.have.length.at.least(2);

                const byFirstName = {};
                personsGroup.children.forEach((child) => {
                    const match = child.uri.match(/\/people\/view\/(\d+)/);
                    if (match) byFirstName[child.text.split(" ")[0]] = match[1];
                });

                const customAndPropId = byFirstName["customAndProp"];
                expect(customAndPropId, "customAndProp person imported").to.exist;

                // Person property "Disabled" (pro_ID 1) — /api/people/properties/person returns
                // objects shaped { id, name, value, allowEdit, allowDelete } (see getProperties()).
                cy.makePrivateAdminAPICall(
                    "GET",
                    `/api/people/properties/person/${customAndPropId}`,
                    null,
                    200,
                ).then((propResp) => {
                    const disabled = propResp.body.find((p) => Number(p.id) === 1);
                    expect(disabled, "Disabled property assigned to customAndProp").to.exist;
                });

                // Family property "Single Parent" (pro_ID 2) is attached to the shared FamilyID 200
                // row. Resolve family via /api/person → Person.FamId, then read family properties.
                cy.makePrivateAdminAPICall("GET", `/api/person/${customAndPropId}`, null, 200).then(
                    (personResp) => {
                        const familyId = personResp.body.FamId;
                        expect(familyId, "imported person attached to a family").to.be.greaterThan(0);
                        cy.makePrivateAdminAPICall(
                            "GET",
                            `/api/people/properties/family/${familyId}`,
                            null,
                            200,
                        ).then((famPropResp) => {
                            const singleParent = famPropResp.body.find((p) => Number(p.id) === 2);
                            expect(singleParent, "Single Parent family property assigned").to.exist;
                        });
                    },
                );
            });
        });

        it("Verify CSV Import auto-maps category-suffixed extension column headers", () => {
            // The /csv/families template writes extension columns as
            // "{name} ({category})" so custom-field/property sources are
            // visible in Excel and collisions across buckets can't happen.
            // The importer must still auto-map the suffixed form back to
            // the same key that the bare-name form resolves to.
            visitPeopleImport();
            cy.get("#csvFile").selectFile("cypress/fixtures/test_extension_suffixed_import.csv", { force: true });
            cy.get("#csv-import-form").submit();
            cy.get("#mapping-card").should("be.visible");

            cy.get(
                '#mapping-tbody select.mapping-select[data-header="Highest Degree Received (Person Custom)"]',
            ).should(($sel) => expect($sel.val()).to.match(/^pcustom_c\d+$/));
            cy.get(
                '#mapping-tbody select.mapping-select[data-header="Disabled (Person Property)"]',
            ).should(($sel) => expect($sel.val()).to.equal("pprop_1"));
            cy.get(
                '#mapping-tbody select.mapping-select[data-header="Single Parent (Family Property)"]',
            ).should(($sel) => expect($sel.val()).to.equal("fprop_2"));
        });

        it("Verify CSV Import matches spaced street headers without doubling a field", () => {
            visitPeopleImport();
            cy.get("#dropzone").selectFile("cypress/fixtures/test_spaced_address_import.csv", { action: "drag-drop" });
            cy.get("#csv-import-form").submit();
            cy.get("#mapping-card").should("be.visible");

            const matched = (header, field) =>
                cy.get(`#mapping-tbody select.mapping-select[data-header="${header}"]`).should("have.value", field);
            matched("Address1", "Address1");
            matched("Address 1", "");
            matched("Address 2", "Address2");

            visitPeopleImport();
            cy.get("#dropzone").selectFile("cypress/fixtures/test_street_address_import.csv", { action: "drag-drop" });
            cy.get("#csv-import-form").submit();
            cy.get("#mapping-card").should("be.visible");
            matched("Street Address 1", "Address1");
            matched("Address 1", "");
        });

        it("Verify CSV Import rejects duplicate column headers with a 400", () => {
            // A user-assembled CSV with two identically named columns would
            // otherwise produce a raw 500 from League\Csv\SyntaxError. The
            // route must surface it as a 400 with the server-provided message
            // — not Uppy's hardcoded "looks like a network error" fallback.
            // Uses a fixture file (not Cypress.Buffer.from inline) because
            // Uppy's allowedFileTypes check rejects in-memory Buffer uploads
            // before they reach the server.
            visitPeopleImport();
            cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");

            cy.get("#csvFile").selectFile("cypress/fixtures/test_duplicate_columns.csv", { force: true });
            cy.get("#csv-import-form").submit();

            cy.wait("@upload").its("response.body").should("not.have.property", "details");
            cy.get("#statusError", { timeout: 10000 }).should("be.visible");
            cy.get("#errorMessage")
                .should("contain.text", "duplicate")
                .and("contain.text", "Rename");
            // Must NOT advance past the upload step on a rejected file.
            cy.get("#mapping-card").should("have.class", "d-none");
            cy.get("#summary-card").should("have.class", "d-none");
        });

        it("Verify a failed CSV Import names the next step and keeps the database error in the log", () => {
            visitPeopleImport();
            cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");
            cy.get("#csvFile").selectFile("cypress/fixtures/test_import_long_name.csv", { force: true });
            cy.get("#csv-import-form").submit();
            cy.get("#mapping-card").should("be.visible");
            cy.get("#execute-import").click();

            cy.wait("@execute").then(({ response }) => {
                expect(response.statusCode).to.eq(500);
                expect(response.body.reference).to.match(/^[a-f0-9]{8}$/);
                expect(response.body.message).to.eq(
                    `Nothing was imported because of an unexpected error. Try again. If it keeps failing, find reference ${response.body.reference} in the ChurchCRM log, or quote it when you ask for help.`,
                );
                expect(JSON.stringify(response.body)).not.to.match(/INSERT|SQLSTATE|person_per/);
            });
            cy.get('#crm-toasts .toast[data-type="danger"]').should("contain.text", "Nothing was imported");
            cy.get("#summary-card").should("have.class", "d-none");
        });

        it("Verify CSV Import bare-year dates do not corrupt to today; year-only BirthDate sets BirthYear alone", () => {
            // Guards against the regression where strtotime("2020") returned
            // today's date because PHP interpreted bare 4-digit years as a time.
            visitPeopleImport();
            cy.get("#csvFile").selectFile("cypress/fixtures/test_import_bareyear.csv", { force: true });
            cy.get("#csv-import-form").submit();
            cy.get("#mapping-card").should("be.visible");
            cy.get("#execute-import").click();
            cy.get("#summary-card").should("be.visible");
            cy.get("#summary-imported").should("not.have.text", "0");

            cy.request("GET", "/api/search/BareYrTest").then((response) => {
                expect(response.status).to.eq(200);
                const personsGroup = response.body.find((g) =>
                    g.text.startsWith("Persons"),
                );
                expect(personsGroup, "BareYrTest persons found").to.exist;

                const byFirstName = {};
                personsGroup.children.forEach((child) => {
                    const match = child.uri.match(/\/people\/view\/(\d+)/);
                    if (match) byFirstName[child.text.split(" ")[0]] = match[1];
                });

                // bareYrBday: BirthDate="2020" (bare year) → BirthYear=2020, month/day not set
                const bareYrBdayId = byFirstName["bareYrBday"];
                expect(bareYrBdayId, "bareYrBday person exists").to.exist;
                cy.makePrivateAdminAPICall("GET", `/api/person/${bareYrBdayId}`, null, 200).then((resp) => {
                    expect(resp.body.BirthYear).to.eq(2020);
                    expect(resp.body.BirthMonth).to.be.oneOf([0, null]);
                    expect(resp.body.BirthDay).to.be.oneOf([0, null]);
                });

                // bareYrMember: MembershipDate="2019" (bare year) → must NOT become today's date
                const bareYrMemberId = byFirstName["bareYrMember"];
                expect(bareYrMemberId, "bareYrMember person exists").to.exist;
                cy.makePrivateAdminAPICall("GET", `/api/person/${bareYrMemberId}`, null, 200).then((resp) => {
                    const md = resp.body.MembershipDate;
                    // Bare year must be dropped entirely, not stored as any date value
                    // (including today, unix epoch, or any other corruption).
                    expect(md, "MembershipDate bare-year must not store any date").to.be.oneOf([null, "", undefined]);
                });

                // splitBirth: BirthYear=1995, BirthMonth=3, BirthDay=15 (separate columns)
                const splitBirthId = byFirstName["splitBirth"];
                expect(splitBirthId, "splitBirth person exists").to.exist;
                cy.makePrivateAdminAPICall("GET", `/api/person/${splitBirthId}`, null, 200).then((resp) => {
                    expect(resp.body.BirthYear).to.eq(1995);
                    expect(resp.body.BirthMonth).to.eq(3);
                    expect(resp.body.BirthDay).to.eq(15);
                });

                // bareYrWedding: WeddingDate="2018" (bare year) → family WeddingDate must be null,
                // not today's date or any other corruption.
                const bareYrWeddingId = byFirstName["bareYrWedding"];
                expect(bareYrWeddingId, "bareYrWedding person exists").to.exist;
                cy.makePrivateAdminAPICall("GET", `/api/person/${bareYrWeddingId}`, null, 200).then((personResp) => {
                    const famId = personResp.body.FamId;
                    expect(famId, "bareYrWedding attached to family").to.be.greaterThan(0);
                    cy.makePrivateAdminAPICall("GET", `/api/family/${famId}`, null, 200).then((famResp) => {
                        const wd = famResp.body.WeddingDate;
                        expect(wd, "WeddingDate bare-year must not store any date").to.be.oneOf([null, "", undefined]);
                    });
                });
            });
        });

        it("Verify CSV Import sets Classification and FamilyRole", () => {
            visitPeopleImport();
            // Attach the classification fixture (has Classification + FamilyRole columns)
            cy.get("#csvFile").selectFile("cypress/fixtures/test_classification_import.csv", { force: true });
            cy.get("#csv-import-form").submit();
            // Mapping step — Classification and FamilyRole are in CSV_FIELD_ALIASES and auto-map
            cy.get("#mapping-card").should("be.visible");
            cy.get("#execute-import").click();
            cy.get("#summary-card").should("be.visible");
            cy.get("#summary-imported").should("not.have.text", "0");

            // Find the most recently imported ClsRoleTest persons via search
            cy.request("GET", "/api/search/ClsRoleTest").then((response) => {
                expect(response.status).to.eq(200);
                const personsGroup = response.body.find((g) => g.text.startsWith("Persons"));
                expect(personsGroup).to.exist;
                expect(personsGroup.children).to.have.length.at.least(2);

                // Extract the last 2 person IDs (most recent import) from the uri field
                const recentChildren = personsGroup.children.slice(-2);
                recentChildren.forEach((child) => {
                    const match = child.uri.match(/\/people\/view\/(\d+)/);
                    expect(match, `Expected /people/view/{id} in uri: ${child.uri}`).to.exist;
                    const personId = match[1];

                    cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).then((personResp) => {
                        const person = personResp.body;
                        // Classification must be resolved (non-zero means "Member" was matched)
                        expect(person.ClsId, `ClsId for person ${personId}`).to.be.greaterThan(0);
                        // Family role must be resolved for family members (non-zero)
                        expect(person.FmrId, `FmrId for person ${personId}`).to.be.greaterThan(0);
                    });
                });
            });
        });

        it("Verify CSV Import maps a Grade column by grade name (#10189)", () => {
            visitPeopleImport();
            cy.get("#csvFile").selectFile("cypress/fixtures/test_import_grade.csv", { force: true });
            cy.get("#csv-import-form").submit();
            cy.get("#mapping-card").should("be.visible");
            cy.get('#mapping-tbody select.mapping-select[data-header="Grade"]').should("have.value", "Grade");
            cy.get("#execute-import").click();
            cy.get("#summary-card").should("be.visible");

            const grades = {};
            cy.makePrivateAdminAPICall("GET", "/api/persons/search/GradeImportTest", null, 200).then((resp) => {
                resp.body
                    .filter((hit) => hit.objid)
                    .forEach((hit) => {
                        cy.makePrivateAdminAPICall("GET", `/api/person/${hit.objid}`, null, 200).then(({ body }) => {
                            grades[body.FirstName] = body.GradeId;
                        });
                    });
            });
            cy.then(() => {
                expect(grades.Gary).to.eq(8);
                expect(grades.Gwen).to.be.null;
            });
        });

        it("Verify CSV Import applies sDefaultCountry when row Country is missing/blank (issue #4347)", () => {
            // seed.sql sets sDefaultCountry = 'United States'. Fixture mixes:
            //  - FamilyID 300 → both rows have blank Country (the Family falls back to default)
            //  - FamilyID 301 → first row explicit "Canada" (the Family keeps Canada);
            //                   second row blank (the Family stays Canada)
            //  - soloBlank → no FamilyID and a blank Country (its own family gets the default)
            // Every family row repeats its household's address, so the members keep no address
            // of their own and show the family's (#13421).
            visitPeopleImport();
            cy.get("#csvFile").selectFile("cypress/fixtures/test_import_country.csv", { force: true });
            cy.get("#csv-import-form").submit();
            cy.get("#mapping-card").should("be.visible");
            cy.get("#execute-import").click();
            cy.get("#summary-card").should("be.visible");
            cy.get("#summary-imported").should("not.have.text", "0");

            cy.request("GET", "/api/search/CountryTest").then((response) => {
                expect(response.status).to.eq(200);
                const personsGroup = response.body.find((g) => g.text.startsWith("Persons"));
                expect(personsGroup, "CountryTest persons found").to.exist;
                expect(personsGroup.children).to.have.length.at.least(4);

                const idByName = {};
                personsGroup.children.forEach((child) => {
                    const match = child.uri.match(/\/people\/view\/(\d+)/);
                    if (match) idByName[child.text.split(" ")[0]] = match[1];
                });

                // Read the configured default country from the admin API so the test
                // honors whichever value the seed or test env sets (issue #4347).
                cy.request('GET', '/admin/api/system/config/sDefaultCountry').then((cfgResp) => {
                    const defaultCountry = cfgResp.body.value || '';

                    ["blankFamHead", "blankFamChild", "explicitCanada", "blankOnCanadaFam"].forEach((firstName) => {
                        const personId = idByName[firstName];
                        expect(personId, `imported person ${firstName} exists`).to.exist;
                        cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).then((resp) => {
                            expect(resp.body.Country || "", `Person ${firstName} keeps no Country of their own`).to.eq("");
                        });
                    });
                    cy.makePrivateAdminAPICall("GET", `/api/person/${idByName.soloBlank}`, null, 200).then((resp) => {
                        expect(resp.body.Country || "", "soloBlank keeps no Country of their own").to.eq("");
                        expect(resp.body.FamId, "soloBlank attached to a family of their own").to.be.greaterThan(0);
                        cy.makePrivateAdminAPICall("GET", `/api/family/${resp.body.FamId}`, null, 200).then((famResp) => {
                            expect(famResp.body.Country, "soloBlank's family Country").to.eq(defaultCountry);
                        });
                    });

                    // Family-level: FamilyID 300 had no explicit Country on its creation row → default.
                    //               FamilyID 301's creation row had "Canada" → Canada preserved.
                    cy.makePrivateAdminAPICall("GET", `/api/person/${idByName.blankFamHead}`, null, 200).then((resp) => {
                        const famId = resp.body.FamId;
                        expect(famId, "blankFamHead attached to a family").to.be.greaterThan(0);
                        cy.makePrivateAdminAPICall("GET", `/api/family/${famId}`, null, 200).then((famResp) => {
                            expect(famResp.body.Country, "Family (blank-Country creation row) Country").to.eq(defaultCountry);
                        });
                    });
                    cy.makePrivateAdminAPICall("GET", `/api/person/${idByName.explicitCanada}`, null, 200).then((resp) => {
                        const famId = resp.body.FamId;
                        expect(famId, "explicitCanada attached to a family").to.be.greaterThan(0);
                        cy.makePrivateAdminAPICall("GET", `/api/family/${famId}`, null, 200).then((famResp) => {
                            expect(famResp.body.Country, "Family (explicit-Canada creation row) Country").to.eq("Canada");
                        });
                    });
                });
            });
        });

        it("Verify CSV Import keeps 4-byte characters in family and person fields (#10465)", () => {
            visitPeopleImport();
            cy.get("#csvFile").selectFile("cypress/fixtures/test_import_emoji.csv", { force: true });
            cy.get("#csv-import-form").submit();
            cy.get("#mapping-card").should("be.visible");
            cy.get("#execute-import").click();
            cy.get("#summary-card").should("be.visible");
            cy.get("#summary-imported").should("have.text", "2");

            cy.request("GET", "/api/search/EmojiTest").then((response) => {
                const personsGroup = response.body.find((g) => g.text.startsWith("Persons"));
                const hit = personsGroup.children.find((child) => child.text.startsWith("emojiHead "));
                const personId = hit.uri.match(/\/people\/view\/(\d+)/)[1];
                cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).then((resp) => {
                    expect(resp.body.LastName).to.eq("EmojiTest 🎂");
                    cy.makePrivateAdminAPICall("GET", `/api/family/${resp.body.FamId}`, null, 200).then((famResp) => {
                        expect(famResp.body.Name).to.eq("EmojiTest 🎂");
                        expect(famResp.body.Address1).to.eq("1 Joy St 🎉");
                        expect(famResp.body.City).to.eq("Gladtown 😀");
                        expect(famResp.body.Country).to.eq("Canada 🍁");
                    });
                });
            });
        });

        it("Verify Start Over and a new upload retire the earlier uploaded file", () => {
            const upload = () => {
                cy.get("#csvFile").selectFile("cypress/fixtures/test_import.csv", { force: true });
                cy.get("#csv-import-form").submit();
                return cy.wait("@upload").its("response.body.token");
            };
            const expectRetired = (token) => {
                cy.get("#csv-import-form").invoke("data", "csrf").then((csrf) => {
                    cy.request({
                        method: "POST",
                        url: "/admin/api/import/csv/preview-groups",
                        headers: { "X-CSRF-Token": csrf },
                        body: { token, mapping: { FirstName: "FirstName", Group: "Group" } },
                        failOnStatusCode: false,
                    }).then(({ status, body }) => {
                        expect(status).to.eq(400);
                        expect(body.message).to.eq("Upload session expired. Please upload the file again.");
                    });
                });
            };
            cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
            cy.intercept("POST", "**/admin/api/import/csv/discard").as("discard");

            visitPeopleImport();
            upload().then((first) => {
                cy.get("#restart-import").click();
                cy.wait("@discard").its("response.statusCode").should("eq", 200);
                expectRetired(first);
            });
            upload().then((second) => {
                visitPeopleImport();
                upload();
                expectRetired(second);
            });
        });

        it("Verify the mapping step shows up to three non-blank sample values per column", () => {
            cy.intercept("POST", "**/admin/api/import/csv/upload").as("sampleUpload");
            visitPeopleImport();
            const csv = [
                "FirstName,LastName,MobilePhone",
                "Ann,SampleValueTest,",
                "Bo,SampleValueTest,555-0101",
                "Cy,SampleValueTest,555-0102",
                "Di,SampleValueTest,555-0103",
                "Ed,SampleValueTest,555-0104",
            ].join("\n");
            cy.get("#csvFile").selectFile({ contents: Cypress.Buffer.from(csv), fileName: "samples.csv", mimeType: "text/csv" }, { force: true });
            cy.get("#csv-import-form").submit();
            cy.wait("@sampleUpload").then(({ response }) => {
                expect(response.body.samples.MobilePhone).to.deep.eq(["555-0101", "555-0102", "555-0103"]);
                expect(response.body.samples.FirstName).to.deep.eq(["Ann", "Bo", "Cy"]);
                expect(response.body.sample.FirstName).to.eq("Ann");
            });
            cy.get("#mapping-card").should("be.visible");
            cy.get('select[data-header="MobilePhone"]').closest("tr").find("small")
                .then(($values) => expect([...$values].map((el) => el.textContent)).to.deep.eq(["555-0101", "555-0102", "555-0103"]));
            cy.get("#restart-import").click();
        });
    },
);
