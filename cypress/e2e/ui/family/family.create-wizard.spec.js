/// <reference types="cypress" />

describe("Add Family wizard", () => {
    const createdFamilyIds = [];
    const createdGroupIds = [];

    after(() => {
        cy.cleanupFamilies(createdFamilyIds);
        createdGroupIds.forEach((groupId) => cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, [200, 404]));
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
                cy.makePrivateAdminAPICall("GET", `/api/groups/${selectedGroupId}/events`, null, 200).then(({ body }) => {
                    const membership = (body || []).find((m) => m.Person?.FirstName === "Jordan");
                    expect(membership, "Jordan's group membership").to.exist;
                    expect(Number(membership.RoleId)).to.eq(Number(selectedRoleId));
                });
            });
            cy.get("h2.page-title").should("contain.text", familyName);
            ["Morgan", "Riley", "Jordan"].forEach((name) => cy.contains(name).should("exist"));
            cy.contains("Visited on Easter Sunday").should("exist");
        });

        it("refuses a session POST without the wizard's CSRF token", () => {
            cy.request({
                method: "POST",
                url: "/api/families",
                body: { family: { name: "NoToken" }, members: [{ firstName: "Lee" }] },
                failOnStatusCode: false,
            }).its("status").should("eq", 403);
        });
    });

    context("without the Add Records permission", () => {
        it("sends the user to the access-denied page", () => {
            cy.setupPersonaSession("zero-permission-staff");
            cy.visit("/people/family/wizard", { failOnStatusCode: false });
            cy.location("pathname").should("match", /\/v2\/access-denied$/);
        });
    });
});
