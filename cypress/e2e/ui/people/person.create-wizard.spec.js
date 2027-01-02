/// <reference types="cypress" />

describe("Add Person wizard", () => {
    const createdPersonIds = [];
    const createdGroupIds = [];
    const createdFamilyIds = [];
    const suffix = Cypress._.random(1e5, 1e6);

    // The Groups step only appears when a group exists.
    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName: `PersonWizardGroup${suffix}` }, 200).then(({ body }) => {
            createdGroupIds.push(body.Id);
        });
    });

    after(() => {
        cy.cleanupPeople(createdPersonIds);
        cy.cleanupFamilies(createdFamilyIds);
        createdGroupIds.forEach((groupId) => cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, [200, 404]));
    });

    const skipCustomFieldsStep = () => {
        cy.get("body").then(($body) => {
            if ($body.find('[data-step="custom"]').length > 0) {
                cy.get('[data-step="custom"]').should("be.visible");
                cy.get("#wizard-next").click();
            }
        });
    };

    context("as a staff member who adds records", () => {
        beforeEach(() => {
            cy.setupAdminSession();
        });

        it("opens from the People menu and the family page's Add Member", () => {
            cy.visit("/people/dashboard");
            cy.get(`a[href$="/people/person/wizard"]`).should("exist");
            cy.visit("/people/family/1");
            cy.get(`a[href$="/people/person/wizard?familyId=1"]`).should("exist");
        });

        it("walks a secretary from name to the new person's page with a classification and a group", () => {
            const firstName = `Wizperson${suffix}`;
            const groupName = `PersonWizardGroup${suffix}`;
            cy.intercept("POST", "**/api/persons").as("createPerson");
            cy.visit("/people/person/wizard");
            cy.contains("a", "Use the full editor").should("have.attr", "href").and("match", /\/people\/person\/new$/);

            cy.get("#wizard-next").click();
            cy.get("#wizard-person-firstName").should("have.class", "is-invalid");
            cy.get("#wizard-person-firstName").type(firstName);
            cy.get("#wizard-person-email").type("not-an-email");
            cy.get("#wizard-next").click();
            cy.get("#wizard-person-email").should("have.class", "is-invalid");
            cy.get("#wizard-person-email").clear().type(`wizperson${suffix}@example.com`);
            cy.get("#wizard-person-cellPhone").type("555-0177");
            cy.get("#wizard-next").click();

            // No family and no last name: the wizard sends the secretary back for one.
            cy.get('[data-step="family"]').should("be.visible");
            cy.get("#wizard-person-roleId").should("be.disabled");
            cy.get("#wizard-next").click();
            cy.get("#wizard-person-lastName").should("have.class", "is-invalid");
            cy.get("#wizard-person-lastName").type("Visitor");
            cy.get("#wizard-next").click();
            cy.get("#wizard-next").click();

            cy.get('[data-step="classification"]').should("be.visible");
            cy.get("#wizard-person-classificationId").select("1");
            cy.get("#wizard-next").click();

            cy.get('[data-step="groups"]').should("be.visible");
            cy.get("#wizard-group-select").find("option").contains(groupName).then(($option) => {
                cy.get("#wizard-group-select").select($option.val());
            });
            cy.get("#wizard-group-add").click();
            cy.get(".wizard-group-badge").should("have.length", 1).and("contain.text", groupName);
            cy.get("#wizard-next").click();
            skipCustomFieldsStep();

            cy.get('[data-step="review"]').should("be.visible");
            cy.get("#wizard-review").should("contain.text", `${firstName} Visitor`).and("contain.text", groupName).and("contain.text", "555-0177");
            cy.get("#wizard-create").click();

            cy.wait("@createPerson").then(({ request, response }) => {
                expect(response.statusCode).to.eq(201);
                expect(request.body.person.familyId).to.eq(0);
                const personId = response.body.person.id;
                createdPersonIds.push(personId);
                cy.location("pathname").should("match", new RegExp(`/people/view/${personId}$`));
                cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).then(({ body: person }) => {
                    expect(person.LastName).to.eq("Visitor");
                    expect(Number(person.ClsId)).to.eq(1);
                });
                cy.makePrivateAdminAPICall("GET", `/api/groups/${createdGroupIds[0]}/members`, null, 200).then(({ body: members }) => {
                    expect(members.Person2group2roleP2g2rs.map((m) => Number(m.PersonId))).to.include(personId);
                });
            });
            cy.contains(firstName).should("exist");
        });

        it("adds a member to the family it was opened from, with the family's last name", () => {
            const firstName = `Wizchild${suffix}`;
            cy.intercept("POST", "**/api/persons").as("createMember");
            cy.makePrivateAdminAPICall("GET", "/api/family/1", null, 200).then(({ body: family }) => {
                cy.visit("/people/person/wizard?familyId=1");
                cy.contains("a", "Use the full editor").should("have.attr", "href").and("match", /\/people\/person\/new\?familyId=1$/);
                cy.get("#wizard-person-firstName").type(firstName);
                cy.get("#wizard-person-lastName-hint").should("be.visible");
                cy.get("#wizard-person-birthDate").type("2018-05-06");
                cy.get("#wizard-next").click();

                cy.get('[data-step="family"]').should("be.visible");
                cy.get("#wizard-person-familyId").should("have.value", "1");
                cy.get("#wizard-person-roleId").should("be.enabled").select("3");
                cy.get('[data-step-link="review"]').click();

                cy.get('[data-step="review"]').should("be.visible");
                cy.get("#wizard-review").should("contain.text", `${firstName} ${family.Name}`).and("contain.text", family.Name);
                cy.get("#wizard-create").click();

                cy.wait("@createMember").then(({ response }) => {
                    expect(response.statusCode).to.eq(201);
                    const personId = response.body.person.id;
                    createdPersonIds.push(personId);
                    cy.location("pathname").should("match", new RegExp(`/people/view/${personId}$`));
                    cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).then(({ body: person }) => {
                        expect(Number(person.FamId)).to.eq(1);
                        expect(Number(person.FmrId)).to.eq(3);
                        expect(person.LastName).to.eq(family.Name);
                    });
                });
            });
        });

        it("marks an inactive family in search, on the family step and in the review", () => {
            const familyName = `Wizinactive${suffix}`;
            const family = { family: { name: familyName, address1: "1 Quiet Lane" }, members: [{ firstName: "Quinn" }] };
            cy.makePrivateAdminAPICall("POST", "/api/families", family, 201).then(({ body }) => {
                const familyId = body.family.id;
                createdFamilyIds.push(familyId);
                cy.makePrivateAdminAPICall("POST", `/api/family/${familyId}/activate/false`, null, 200);
                cy.intercept("GET", "**/api/families/search/**").as("familySearch");

                cy.visit("/people/person/wizard");
                cy.get("#wizard-person-firstName").type("Returning");
                cy.get("#wizard-next").click();
                cy.get('[data-step="family"] .ts-control input').type(familyName);
                cy.wait("@familySearch");
                cy.contains(".ts-dropdown .option", familyName).should("contain.text", "(Inactive)").click();
                cy.get('[data-step-link="review"]').click();
                cy.get("#wizard-review").should("contain.text", "(Inactive)");

                cy.visit(`/people/person/wizard?familyId=${familyId}`);
                cy.get('[data-step-link="family"]').click();
                cy.get('[data-step="family"] .ts-control').should("contain.text", "(Inactive)");
            });
        });

        it("keeps Create off when the answer to the save is lost", () => {
            cy.intercept("POST", "**/api/persons", { forceNetworkError: true }).as("lostCreate");
            cy.visit("/people/person/wizard");
            cy.get("#wizard-person-firstName").type("Lost");
            cy.get("#wizard-person-lastName").type("Answer");
            cy.get('[data-step-link="review"]').click();
            cy.get("#wizard-create").click();
            cy.wait("@lostCreate");
            cy.get("#person-wizard-errors").should("contain.text", "did not confirm").find('a[href$="/people/list"]').should("exist");
            cy.get("#wizard-create").should("be.disabled");
        });

        it("refuses a session POST without the wizard's CSRF token", () => {
            cy.request({
                method: "POST",
                url: "/api/persons",
                body: { person: { firstName: "NoToken", lastName: "Wizard" } },
                failOnStatusCode: false,
            }).its("status").should("eq", 403);
        });
    });

    context("without the Add Records permission", () => {
        it("sends the user to the access-denied page", () => {
            cy.setupPersonaSession("zero-permission-staff");
            cy.visit("/people/person/wizard", { failOnStatusCode: false });
            cy.location("pathname").should("match", /\/system\/access-denied$/);
        });
    });
});
