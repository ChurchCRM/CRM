/// <reference types="cypress" />

describe("POST /api/families (Add Family wizard)", () => {
    const createdFamilyIds = [];
    const suffix = Cypress._.random(1e5, 1e6);
    let groupId;

    // Each run checks the group membership against a group of its own.
    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName: `Wizard group ${suffix}` }, 200).then(({ body }) => {
            groupId = body.Id;
        });
    });

    after(() => {
        cy.cleanupFamilies(createdFamilyIds);
        cy.then(() => groupId && cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, [200, 404]));
    });

    it("rejects a family without a name or members and saves nothing", () => {
        cy.makePrivateAdminAPICall("POST", "/api/families", { family: { name: "" }, members: [] }, 400).then(({ body }) => {
            expect(body.errors).to.have.property("family.name");
            expect(body.errors).to.have.property("members");
        });
    });

    it("rejects an invalid member email and an unknown group and saves neither the family nor the member", () => {
        const familyName = `WizardInvalid${suffix}`;
        const firstName = `Annrejected${suffix}`;
        const payload = {
            family: { name: familyName },
            members: [{ firstName, email: "not-an-email", groups: [{ groupId: 999999 }] }],
        };
        cy.makePrivateAdminAPICall("POST", "/api/families", payload, 400).then(({ body }) => {
            expect(body.errors).to.have.property("members.0.email");
            expect(body.errors).to.have.property("members.0.groups");
        });
        cy.makePrivateAdminAPICall("GET", `/api/families/search/${familyName}`, null, 200).its("body.Families").should("be.empty");
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${firstName}`, null, 200).its("body").should("be.empty");
    });

    it("creates the family, members, group membership, property and note together", () => {
        const familyName = `Wizard${Cypress._.random(0, 1e6)}`;
        cy.makePrivateAdminAPICall("GET", "/api/people/properties/family", null, 200).then(({ body: properties }) => {
            const property = properties[0];
            const payload = {
                family: { name: familyName, homePhone: "555-0100", weddingDate: "2001-06-02", city: "Springfield", country: "US" },
                members: [
                    { firstName: "Pat", roleId: 1, gender: 1, birthDate: "1980-01-15", email: "pat.wizard@example.com", groups: [{ groupId }] },
                    { firstName: "Sam", lastName: "Other", roleId: 2, gender: 2 },
                    { firstName: "" },
                ],
                properties: property ? [{ propertyId: property.ProId, value: "wizard" }] : [],
                note: { text: "Met at the welcome table" },
            };
            cy.makePrivateAdminAPICall("POST", "/api/families", payload, 201).then(({ body }) => {
                const familyId = body.family.id;
                createdFamilyIds.push(familyId);
                expect(body.family.url).to.match(new RegExp(`/people/family/${familyId}$`));

                cy.makePrivateAdminAPICall("GET", `/api/family/${familyId}`, null, 200).then(({ body: family }) => {
                    expect(family.Name).to.eq(familyName);
                    expect(family.City).to.eq("Springfield");
                });
                cy.makePrivateAdminAPICall("GET", `/api/family/${familyId}/notes`, null, 200).then(({ body: notes }) => {
                    expect(notes.notes.map((note) => note.text).join(" ")).to.contain("Met at the welcome table");
                });
                if (property) {
                    cy.makePrivateAdminAPICall("GET", `/api/people/properties/family/${familyId}`, null, 200).then(({ body: assigned }) => {
                        expect(assigned.map((p) => p.id)).to.include(property.ProId);
                    });
                }
                cy.makePrivateAdminAPICall("GET", `/api/groups/${groupId}/members`, null, 200).then(({ body: members }) => {
                    const familyMembers = members.Person2group2roleP2g2rs.filter((m) => m.Person.FamId === familyId);
                    expect(familyMembers.map((m) => m.Person.FirstName)).to.deep.eq(["Pat"]);
                });
            });
        });
    });
});
