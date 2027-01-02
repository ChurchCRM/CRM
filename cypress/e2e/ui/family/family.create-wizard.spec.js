/// <reference types="cypress" />

describe("Add Family wizard", () => {
    const createdFamilyIds = [];
    const createdGroupIds = [];
    const createdMinistryIds = [];
    const createdCustomFieldIds = [];

    after(() => {
        cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: "en_US" }, [200, 401]);
        cy.cleanupFamilies(createdFamilyIds);
        createdMinistryIds.forEach((ministryId) => {
            cy.makePrivateAdminAPICall("POST", `/api/ministries/ministries/${ministryId}`, { active: false }, [200, 404]);
            cy.makePrivateAdminAPICall("DELETE", `/api/ministries/ministries/${ministryId}`, null, [200, 404]);
        });
        createdGroupIds.forEach((groupId) => cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, [200, 404]));
        createdCustomFieldIds.forEach((fieldId) => cy.makePrivateAdminAPICall("DELETE", `/admin/api/system/custom-fields/family/${fieldId}`, null, [200, 404]));
    });

    context("as a staff member who adds records", () => {
        beforeEach(() => {
            cy.setupAdminSession();
        });

        it("opens from the People menu's Add New Family", () => {
            cy.visit("/people/dashboard");
            cy.get(`a[href$="/people/family/wizard"]`).first().should("exist");
        });

        it("clears each old state when the destination country has no state list", () => {
            cy.intercept("GET", "**/api/public/data/countries", [
                { code: "US", name: "United States" },
                { code: "IS", name: "Iceland" },
            ]);
            cy.intercept("GET", "**/api/public/data/countries/us/states", { WA: "Washington" });
            cy.intercept("GET", "**/api/public/data/countries/is/states", {});
            cy.visit("/people/family/wizard");
            // The handoff to the full editor lands on the working MVC create form.
            cy.contains("a", "Use the full editor").should("have.attr", "href").and("match", /\/people\/family\/new$/);
            cy.get("#wizard-family-name").type("State picker household");
            cy.get("#wizard-next").click();
            cy.get("#wizard-second-toggle").check();

            for (const prefix of ["wizard-family", "wizard-second"]) {
                cy.get(`#${prefix}-country`).select("IS");
                cy.get(`#${prefix}-country`).select("US");
                cy.get(`select#${prefix}-state`).select("WA");
                cy.get(`#${prefix}-country`).select("IS");
                cy.get(`input#${prefix}-state`).should("have.value", "").and("be.enabled");
            }
        });

        it("walks a secretary from family name to the new family's page", () => {
            const familyName = `Wizard${Cypress._.random(0, 1e6)}`;
            // The Groups step only appears when a group exists, and a fresh install has none.
            cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName: `WizardGroup${Cypress._.random(0, 1e6)}` }, 200).then(({ body }) => {
                createdGroupIds.push(body.id ?? body.Id);
            });
            cy.intercept("POST", "**/api/families").as("createFamily");
            cy.visit("/people/family/wizard");

            cy.get("#wizard-next").click();
            cy.get("#wizard-family-name").should("have.class", "is-invalid");
            cy.get("#wizard-family-name").type(familyName);
            cy.get("#wizard-family-homePhone").type("555-0142");
            cy.get("#wizard-next").click();

            cy.get('[data-step="address"]').should("be.visible");
            cy.get("#wizard-family-address1").type("42 Wizard Lane");
            cy.get("#wizard-second-toggle").check();
            cy.get("#wizard-second-address1").type("7 Mailing Street");
            cy.get("#wizard-second-isMailing").check();
            cy.get("#wizard-next").click();

            cy.get('[data-step="members"]').should("be.visible");
            cy.get(".wizard-member").should("have.length", 2);
            cy.get(".wizard-member").eq(0).find("[data-member-field=firstName]").type("Morgan");
            cy.get(".wizard-member").eq(1).find("[data-member-field=firstName]").type("Riley");
            cy.get("#wizard-add-member").click();
            cy.get(".wizard-member").eq(2).find("[data-member-field=firstName]").type("Jordan");
            cy.get(".wizard-member").eq(2).find("[data-member-field=birthDate]").type("2015-04-09");
            cy.get(".wizard-member").eq(0).find(".wizard-member-title").should("contain.text", `Morgan ${familyName}`);
            cy.get("#wizard-next").click();

            cy.get('[data-step="groups"]').should("be.visible");
            cy.get("#wizard-member-groups [data-member-key]").should("have.length", 3);
            let selectedGroupId;
            let selectedGroupName;
            let selectedRoleId;
            let selectedRoleName;
            cy.get("#wizard-member-groups [data-member-key]")
                .eq(2)
                .within(() => {
                    cy.get(".wizard-group-select option").eq(1).then(($option) => {
                        selectedGroupId = $option.val();
                        selectedGroupName = $option.text().trim();
                        cy.get(".wizard-group-select").select(selectedGroupId);
                    });
                    cy.get(".wizard-group-role option:selected").then(($role) => {
                        selectedRoleId = $role.val();
                        selectedRoleName = $role.text().trim();
                    });
                    cy.get(".wizard-group-add").click();
                    cy.get(".wizard-group-badge").should("have.length", 1);
                });
            cy.get("#wizard-next").click();

            cy.get('[data-step="extras"]').should("be.visible");
            cy.get("#wizard-note-text").type("Visited on Easter Sunday");
            cy.get("#wizard-next").click();

            cy.get('[data-step="review"]').should("be.visible");
            cy.get("#wizard-review").should("contain.text", familyName).and("contain.text", "42 Wizard Lane").and("contain.text", "7 Mailing Street");
            cy.get("#wizard-review dd").contains("7 Mailing Street").find(".badge").should("contain.text", "Mailing");
            cy.then(() => {
                cy.get("#wizard-review-members li").eq(2).should("contain.text", `${selectedGroupName} · ${selectedRoleName}`);
            });
            cy.get("#wizard-review-members li").should("have.length", 3);
            cy.get("#wizard-create").click();

            cy.wait("@createFamily").then(({ response }) => {
                expect(response.statusCode).to.eq(201);
                const familyId = response.body.family.id;
                createdFamilyIds.push(familyId);
                cy.location("pathname").should("match", new RegExp(`/people/family/${familyId}$`));
                cy.makePrivateAdminAPICall("GET", `/api/family/${familyId}`, null, 200).then(({ body }) => {
                    expect(body.SecondAddress1).to.eq("7 Mailing Street");
                    expect(body.SecondIsMailing).to.eq(true);
                    expect(body.MailingAddress.Address1).to.eq("7 Mailing Street");
                });
                cy.makePrivateAdminAPICall("GET", `/api/groups/${selectedGroupId}/members`, null, 200).then(({ body }) => {
                    const membership = (body.Person2group2roleP2g2rs || []).find((m) => m.Person?.FirstName === "Jordan");
                    expect(membership, "Jordan's group membership").to.exist;
                    expect(Number(membership.RoleId)).to.eq(Number(selectedRoleId));
                });
            });
            cy.get("h2.page-title").should("contain.text", familyName);
            ["Morgan", "Riley", "Jordan"].forEach((name) => cy.contains(name).should("exist"));
            cy.contains("Visited on Easter Sunday").should("exist");
        });

        it("shows no second address on review when only a ZIP was entered for it", () => {
            const familyName = `WizardZipOnly${Cypress._.random(0, 1e6)}`;
            cy.intercept("POST", "**/api/families").as("createZipOnlyFamily");
            cy.visit("/people/family/wizard");
            cy.get("#wizard-family-name").type(familyName);
            cy.get("#wizard-next").click();

            cy.get('[data-step="address"]').should("be.visible");
            cy.get("#wizard-family-address1").type("42 Wizard Lane");
            cy.get("#wizard-second-toggle").check();
            cy.get("#wizard-second-zip").type("98101");
            cy.get("#wizard-next").click();

            cy.get('[data-step="members"]').should("be.visible");
            cy.get(".wizard-member").eq(0).find("[data-member-field=firstName]").type("Morgan");
            cy.get("#wizard-next").click();
            cy.get("body").then(($body) => {
                if ($body.find('[data-step="groups"]:not(.d-none)').length > 0) {
                    cy.get("#wizard-next").click();
                }
            });
            cy.get('[data-step="extras"]').should("be.visible");
            cy.get("#wizard-next").click();

            cy.get('[data-step="review"]').should("be.visible");
            cy.get("#wizard-review").should("contain.text", "42 Wizard Lane").and("not.contain.text", "Second Address");
            cy.get("#wizard-review dd").contains("42 Wizard Lane").find(".badge").should("contain.text", "Mailing");

            cy.get("#wizard-create").click();
            cy.wait("@createZipOnlyFamily").then(({ response }) => {
                expect(response.statusCode).to.eq(201);
                const familyId = response.body.family.id;
                createdFamilyIds.push(familyId);
                cy.makePrivateAdminAPICall("GET", `/api/family/${familyId}`, null, 200).then(({ body }) => {
                    expect(body.SecondAddress1 || "").to.eq("");
                    expect(body.SecondCity || "").to.eq("");
                });
            });
        });

        [
            ["the answer to the save is lost", { forceNetworkError: true }],
            ["the save ends in a server error", { statusCode: 500, body: {} }],
            ["a successful save names no family page", { statusCode: 200, body: {} }],
        ].forEach(([outcome, reply]) => {
            it(`keeps Create off when ${outcome}`, () => {
                cy.intercept("POST", "**/api/families", reply).as("unconfirmedCreate");
                cy.visit("/people/family/wizard");
                cy.get("#wizard-family-name").type("Unconfirmed");
                cy.get('[data-step-link="members"]').click();
                cy.get(".wizard-member").eq(0).find("[data-member-field=firstName]").type("Sam");
                cy.get('[data-step-link="review"]').click();
                cy.get("#wizard-create").click();
                cy.wait("@unconfirmedCreate");
                cy.get("#family-wizard-errors").should("contain.text", "did not confirm").find('a[href$="/people/family"]').should("exist");
                cy.get("#wizard-create").should("be.disabled");
            });
        });

        it("returns to Groups when a chosen group was removed, then saves the corrected family", () => {
            const familyName = `GroupGone${Cypress._.random(0, 1e6)}`;
            let groupId;
            cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName: familyName }, 200).then(({ body }) => {
                groupId = body.Id;
                createdGroupIds.push(groupId);
            });
            cy.intercept("POST", "**/api/families").as("createFamily");
            cy.visit("/people/family/wizard");
            cy.get("#wizard-family-name").type(familyName);
            cy.get('[data-step-link="members"]').click();
            cy.get(".wizard-member").eq(0).find("[data-member-field=firstName]").type("Sam");
            cy.get('[data-step-link="groups"]').click();
            cy.then(() => cy.get(".wizard-group-select").select(String(groupId)));
            cy.get("#wizard-member-groups").contains("button", "Add").click();
            cy.then(() => cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, 200));

            cy.get('[data-step-link="review"]').click();
            cy.get("#wizard-create").click();
            cy.wait("@createFamily").its("response.statusCode").should("eq", 400);
            cy.get('[data-step="groups"]').should("be.visible");
            cy.get("#family-wizard-errors").should("be.visible");
            cy.get("#wizard-family-name").should("have.value", familyName);

            cy.get("#wizard-member-groups .wizard-group-badge .btn-close").click();
            cy.get('[data-step-link="review"]').click();
            cy.get("#wizard-create").click();
            cy.wait("@createFamily").then(({ response }) => {
                expect(response.statusCode).to.be.within(200, 201);
                createdFamilyIds.push(response.body.family.id);
            });
            cy.location("pathname").should("match", /\/people\/family\/\d+$/);
        });

        it("refuses a session POST without the wizard's CSRF token", () => {
            cy.request({
                method: "POST",
                url: "/api/families",
                body: { family: { name: "NoToken" }, members: [{ firstName: "Lee" }] },
                failOnStatusCode: false,
            }).its("status").should("eq", 403);
        });

        context("reviewing dates in the church's format and language", () => {
            let originalFormat;
            let originalLanguage;

            beforeEach(() => {
                cy.getSystemConfig("sDatePickerFormat").then((value) => { originalFormat = value; });
                cy.getSystemConfig("sLanguage").then((value) => { originalLanguage = value; });
                cy.setSystemConfig("sLanguage", "de_DE");
                cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: "en_US" }, 200);
                cy.adminRequestLogin();
            });

            afterEach(() => {
                cy.restoreSystemConfig("sDatePickerFormat", originalFormat);
                cy.restoreSystemConfig("sLanguage", originalLanguage);
            });

            [
                { format: "d/m/Y", wedding: "07/03/2020", custom: "01/12/2021" },
                { format: "l, d F Y", wedding: "Samstag, 07 März 2020", custom: "Mittwoch, 01 Dezember 2021" },
                { format: "D, j M y", wedding: "Sa, 7 Mär 20", custom: "Mi, 1 Dez 21" },
            ].forEach(({ format, wedding, custom }) => {
                it(`reviews ${format} and saves the original calendar dates`, () => {
                    const suffix = Cypress._.random(0, 1e6);
                    const fieldName = `WizardDate${suffix}`;
                    let fieldId;

                    cy.visit("/admin/people/family-custom-fields");
                    cy.get("select#newFieldType").select("2");
                    cy.get("input#newFieldName").type(fieldName);
                    cy.get('button[name="addField"]').click();
                    cy.get(`input[value="${fieldName}"]`).closest("tr").find(".js-delete-field")
                        .invoke("attr", "data-field-id").then((id) => {
                            fieldId = id;
                            createdCustomFieldIds.push(id);
                        });

                    cy.setSystemConfig("sDatePickerFormat", format);
                    cy.adminRequestLogin();
                    cy.intercept("POST", "**/api/families").as("createDateFamily");
                    cy.visit("/people/family/wizard");
                    cy.get("#wizard-family-name").type(`WizardDates${suffix}`);
                    cy.get("#wizard-family-weddingDate").type("2020-03-07");
                    cy.get("#wizard-next").click();
                    cy.get("#wizard-next").click();
                    cy.get(".wizard-member").eq(0).find("[data-member-field=firstName]").type("Alex");
                    cy.get("#wizard-next").click();
                    cy.get("body").then(($body) => {
                        if ($body.find('[data-step="groups"]:not(.d-none)').length > 0) {
                            cy.get("#wizard-next").click();
                        }
                    });
                    cy.get('[data-step="extras"]').should("be.visible");
                    cy.then(() => cy.get(`#${fieldId}`).type("2021-12-01"));
                    cy.get("#wizard-next").click();
                    cy.get("#wizard-review dt").contains("Wedding Date").next("dd").should("have.text", wedding);
                    cy.get("#wizard-review dt").contains("Custom Fields").next("dd").should("contain.text", `${fieldName}: ${custom}`);

                    cy.get("#wizard-create").click();
                    cy.wait("@createDateFamily").then(({ request, response }) => {
                        expect(request.body.family.weddingDate).to.eq("2020-03-07");
                        expect(request.body.customFields[fieldId]).to.eq("2021-12-01");
                        expect(response.statusCode).to.eq(201);
                        const familyId = response.body.family.id;
                        createdFamilyIds.push(familyId);
                        cy.location("pathname").should("match", new RegExp(`/people/family/${familyId}$`));
                        cy.setSystemConfig("sDatePickerFormat", "Y-m-d");
                        cy.adminRequestLogin();
                        cy.visit(`/people/family/${familyId}/edit`);
                        cy.get("#WeddingDate").should("have.value", "2020-03-07");
                        cy.get(`#${fieldId}`).should("have.value", "2021-12-01");
                    });
                });
            });
        });

        it("shows custom-field option labels on review and stores normalized comma-decimal money amounts", () => {
            const suffix = Cypress._.random(0, 1e6);
            const yesNoName = `WizardYesNo${suffix}`;
            const smallMoneyName = `WizardMoneySmall${suffix}`;
            const largeMoneyName = `WizardMoneyLarge${suffix}`;
            const familyName = `WizardCustom${suffix}`;
            const fieldIds = {};

            const addFamilyCustomField = (name, typeId) => {
                cy.get("select#newFieldType").select(typeId);
                cy.get("input#newFieldName").type(name);
                cy.get('button[name="addField"]').click();
                return cy
                    .get(`input[value="${name}"]`)
                    .closest("tr")
                    .find(".js-delete-field")
                    .invoke("attr", "data-field-id")
                    .then((fieldId) => {
                        createdCustomFieldIds.push(fieldId);
                        fieldIds[name] = fieldId;
                    });
            };

            cy.visit("/admin/people/family-custom-fields");
            addFamilyCustomField(yesNoName, "1");
            addFamilyCustomField(smallMoneyName, "10");
            addFamilyCustomField(largeMoneyName, "10");

            let thousandsSeparator;
            let decimalSeparator;
            cy.getSystemConfig("sThousandsSeparator").then((value) => {
                thousandsSeparator = value;
            });
            cy.getSystemConfig("sDecimalSeparator").then((value) => {
                decimalSeparator = value;
            });
            // The review formats money with the configured currency separators,
            // which here match the German locale the amounts are typed in.
            cy.setSystemConfig("sThousandsSeparator", ".");
            cy.setSystemConfig("sDecimalSeparator", ",");

            cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: "de_DE" }, 200);
            cy.adminRequestLogin();

            cy.intercept("POST", "**/api/families").as("createCustomFamily");
            cy.visit("/people/family/wizard");

            cy.get("#wizard-family-name").type(familyName);
            cy.get("#wizard-next").click();
            // Address step
            cy.get("#wizard-next").click();
            // Members step
            cy.get(".wizard-member").eq(0).find("[data-member-field=firstName]").type("Alex");
            cy.get("#wizard-next").click();
            // Optional Groups step if groups exist
            cy.get("body").then(($body) => {
                if ($body.find('[data-step="groups"]:not(.d-none)').length > 0) {
                    cy.get("#wizard-next").click();
                }
            });

            cy.get('[data-step="extras"]').should("be.visible");
            cy.then(() => {
                cy.get(`#${fieldIds[yesNoName]}_yes`).check({ force: true });
                cy.get(`label[for="${fieldIds[yesNoName]}_yes"]`)
                    .invoke("text")
                    .then((text) => cy.wrap(text.trim()).as("yesLabel"));
                cy.get(`#${fieldIds[smallMoneyName]}`).type("1,23");
                cy.get(`#${fieldIds[largeMoneyName]}`).type("1.234,56");
            });
            cy.get("#wizard-next").click();

            cy.get('[data-step="review"]').should("be.visible");
            cy.get("@yesLabel").then((yesLabel) => {
                cy.get("#wizard-review")
                    .should("contain.text", `${yesNoName}: ${yesLabel}`)
                    .and("not.contain.text", `${yesNoName}: true`)
                    .and("contain.text", smallMoneyName)
                    .and("contain.text", "1,23")
                    .and("contain.text", largeMoneyName)
                    .and("contain.text", "1.234,56");
            });
            for (const theme of ["light", "dark"]) {
                for (const width of [1440, 820, 390]) {
                    cy.viewport(width, 1000);
                    cy.document().then((doc) => doc.documentElement.setAttribute("data-bs-theme", theme));
                    cy.get("#wizard-review").should("be.visible");
                    cy.document().then((doc) => expect(doc.documentElement.scrollWidth).to.be.at.most(width));
                }
            }

            cy.get("#wizard-create").click();
            cy.wait("@createCustomFamily").then(({ response }) => {
                expect(response.statusCode).to.eq(201);
                createdFamilyIds.push(response.body.family.id);
                cy.location("pathname").should("match", new RegExp(`/people/family/${response.body.family.id}$`));
            });

            cy.contains("1.23").should("exist");
            cy.contains("1234.56").should("exist");
            cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: "en_US" }, 200);
            cy.then(() => {
                cy.restoreSystemConfig("sThousandsSeparator", thousandsSeparator);
                cy.restoreSystemConfig("sDecimalSeparator", decimalSeparator);
            });
        });

        it("requires valid locale money before review and saves corrected amounts with configured display separators", () => {
            const suffix = Cypress._.random(0, 1e6);
            const smallMoneyName = `WizardMoneyEnSmall${suffix}`;
            const largeMoneyName = `WizardMoneyEnLarge${suffix}`;
            const fieldIds = {};
            let thousandsSeparator;
            let decimalSeparator;

            const addFamilyCustomField = (name, typeId) => {
                cy.get("select#newFieldType").select(typeId);
                cy.get("input#newFieldName").type(name);
                cy.get('button[name="addField"]').click();
                return cy
                    .get(`input[value="${name}"]`)
                    .closest("tr")
                    .find(".js-delete-field")
                    .invoke("attr", "data-field-id")
                    .then((fieldId) => {
                        createdCustomFieldIds.push(fieldId);
                        fieldIds[name] = fieldId;
                    });
            };

            cy.getSystemConfig("sThousandsSeparator").then((value) => {
                thousandsSeparator = value;
            });
            cy.getSystemConfig("sDecimalSeparator").then((value) => {
                decimalSeparator = value;
            });
            cy.setSystemConfig("sThousandsSeparator", ".");
            cy.setSystemConfig("sDecimalSeparator", ",");
            cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: "en_US" }, 200);

            cy.visit("/admin/people/family-custom-fields");
            addFamilyCustomField(smallMoneyName, "10");
            addFamilyCustomField(largeMoneyName, "10");

            cy.intercept("POST", "**/api/families").as("createCorrectedFamily");
            cy.visit("/people/family/wizard");
            cy.get("#wizard-family-name").type(`WizardCurrency${suffix}`);
            cy.get("#wizard-next").click();
            // Address step
            cy.get("#wizard-next").click();
            // Members step
            cy.get(".wizard-member").eq(0).find("[data-member-field=firstName]").type("Alex");
            cy.get("#wizard-next").click();
            // Optional Groups step if groups exist
            cy.get("body").then(($body) => {
                if ($body.find('[data-step="groups"]:not(.d-none)').length > 0) {
                    cy.get("#wizard-next").click();
                }
            });

            cy.get('[data-step="extras"]').should("be.visible");
            cy.then(() => {
                const smallMoney = `#${fieldIds[smallMoneyName]}`;
                const largeMoney = `#${fieldIds[largeMoneyName]}`;
                cy.get(smallMoney).type("1.23").should("not.have.class", "is-invalid");
                cy.get(largeMoney).type("100000000").should("have.class", "is-invalid");
                cy.get("#wizard-next").click();
                cy.get('[data-step="extras"]').should("be.visible");
                cy.get(`${largeMoney}-error`).should("be.visible");
                cy.get(smallMoney).clear().type("1,23").should("have.class", "is-invalid");
                cy.get(largeMoney).clear().type("1.234,56").should("have.class", "is-invalid");
                cy.get('[data-step-link="review"]').click();
                cy.get('[data-step="extras"]').should("be.visible");
                cy.get(`${smallMoney}-error`).should("be.visible").and("contain.text", "decimal separator");
                cy.get(smallMoney).should("be.focused").clear().type("1.23").should("not.have.class", "is-invalid");
                cy.get(largeMoney).clear().type("1234.56").should("not.have.class", "is-invalid");
                cy.get(`${smallMoney}-error`).should("not.be.visible");
                cy.get(`${largeMoney}-error`).should("not.be.visible");
            });
            cy.get("#wizard-next").click();

            cy.get('[data-step="review"]').should("be.visible");
            cy.get("#wizard-review")
                .should("contain.text", `${smallMoneyName}: $1,23`)
                .and("contain.text", `${largeMoneyName}: $1.234,56`);

            cy.get("#wizard-create").click();
            cy.wait("@createCorrectedFamily").then(({ request, response }) => {
                expect(request.body.customFields[fieldIds[smallMoneyName]]).to.eq("1.23");
                expect(request.body.customFields[fieldIds[largeMoneyName]]).to.eq("1234.56");
                expect(response.statusCode).to.eq(201);
                createdFamilyIds.push(response.body.family.id);
                cy.location("pathname").should("match", new RegExp(`/people/family/${response.body.family.id}$`));
            });
            cy.contains("1.23").should("exist");
            cy.contains("1234.56").should("exist");
            cy.then(() => {
                cy.restoreSystemConfig("sThousandsSeparator", thousandsSeparator);
                cy.restoreSystemConfig("sDecimalSeparator", decimalSeparator);
            });
        });
    });

    context("in French (France)", () => {
        beforeEach(() => {
            cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: "fr_FR" }, 200);
            cy.setupAdminSession({ forceLogin: true });
        });

        afterEach(() => {
            cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: "en_US" }, 200);
        });

        it("opens the wizard with French monetary formatting", () => {
            cy.visit("/people/family/wizard");
            cy.get("#wizard-family-name").should("be.visible");
            cy.window().its("CRM.familyWizard.formats.decimalPoint").should("eq", ",");
        });
    });

    context("in a locale that groups digits as 12,34,567", () => {
        beforeEach(() => {
            cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: "hi_IN" }, 200);
            cy.setupAdminSession({ forceLogin: true });
        });

        afterEach(() => {
            cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: "en_US" }, 200);
        });

        it("accepts and stores an amount with that grouping", () => {
            const suffix = Cypress._.random(0, 1e6);
            const moneyName = `WizardMoneyHi${suffix}`;

            cy.visit("/admin/people/family-custom-fields");
            cy.get("select#newFieldType").select("10");
            cy.get("input#newFieldName").type(moneyName);
            cy.get('button[name="addField"]').click();
            cy.get(`input[value="${moneyName}"]`)
                .closest("tr")
                .find(".js-delete-field")
                .invoke("attr", "data-field-id")
                .then((fieldId) => {
                    createdCustomFieldIds.push(fieldId);
                    const money = `#${fieldId}`;

                    cy.intercept("POST", "**/api/families").as("createHindiFamily");
                    cy.visit("/people/family/wizard");
                    cy.get("#wizard-family-name").type(`WizardHindi${suffix}`);
                    cy.get("#wizard-next").click();
                    // Address step
                    cy.get("#wizard-next").click();
                    cy.get(".wizard-member").eq(0).find("[data-member-field=firstName]").type("Asha");
                    cy.get("#wizard-next").click();
                    // Optional Groups step if groups exist
                    cy.get("body").then(($body) => {
                        if ($body.find('[data-step="groups"]:not(.d-none)').length > 0) {
                            cy.get("#wizard-next").click();
                        }
                    });

                    cy.get(money).type("12,34,56").should("have.class", "is-invalid");
                    cy.get(money).clear().type("12,34,567.89").should("not.have.class", "is-invalid");
                    cy.get("#wizard-next").click();
                    cy.get('[data-step="review"]').should("be.visible");
                    cy.get("#wizard-create").click();
                    cy.wait("@createHindiFamily").then(({ response }) => {
                        expect(response.statusCode).to.eq(201);
                        createdFamilyIds.push(response.body.family.id);
                    });
                    cy.contains("1234567.89").should("exist");
                });
        });
    });

    context("without the Add Records permission", () => {
        it("sends the user to the access-denied page", () => {
            cy.setupPersonaSession("zero-permission-staff");
            cy.visit("/people/family/wizard", { failOnStatusCode: false });
            cy.location("pathname").should("match", /\/system\/access-denied$/);
        });
    });

    context("when a Sunday School class is linked to a Ministries team", () => {
        it("hides the locked Teacher role in the wizard and returns 400 from POST /api/families", () => {
            const suffix = Cypress._.random(0, 1e6);
            const className = `WizardLockedClass${suffix}`;
            let ministryId;
            let groupId;

            cy.makePrivateAdminAPICall("POST", "/api/ministries/ministries", { name: `WizardMin${suffix}`, sundaySchool: true }, 201)
                .then(({ body }) => {
                    ministryId = body.ministry.id;
                    createdMinistryIds.push(ministryId);
                });
            cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName: className, isSundaySchool: true }, 200)
                .then(({ body }) => {
                    groupId = body.id ?? body.Id;
                    createdGroupIds.push(groupId);
                });
            cy.then(() => {
                cy.makePrivateAdminAPICall("POST", `/api/ministries/ministries/${ministryId}/teams`, {
                    name: `WizardTeam${suffix}`,
                    classGroupId: groupId,
                }, 201);
            });

            cy.setupAdminSession();
            cy.visit("/people/family/wizard");
            cy.get("#wizard-family-name").type(`WizardLocked${suffix}`);
            cy.get("#wizard-next").click();
            cy.get("#wizard-next").click();
            cy.get(".wizard-member").eq(0).find("[data-member-field=firstName]").type("Sam");
            cy.get("#wizard-next").click();

            cy.get('[data-step="groups"]').should("be.visible");
            cy.get("#wizard-member-groups [data-member-key]").eq(0).within(() => {
                cy.then(() => cy.get(".wizard-group-select").select(String(groupId)));
                cy.get(".wizard-group-role option").then(($opts) => {
                    const labels = [...$opts].map((o) => o.textContent.trim());
                    expect(labels).to.not.include("Teacher");
                });
            });

            // Submitting the locked Teacher role directly via API returns 400 with members.0.groups error
            cy.then(() => {
                cy.makePrivateAdminAPICall("POST", "/api/families", {
                    family: { name: `WizardLockedApi${suffix}` },
                    members: [{ firstName: "Sam", groups: [{ groupId, roleId: 1 }] }],
                }, 400).then(({ body }) => {
                    expect(body.errors).to.have.property("members.0.groups");
                });
            });
        });
    });
});
