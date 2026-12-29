/// <reference types="cypress" />

describe("POST /api/persons (Add Person wizard)", () => {
    const createdPersonIds = [];
    const suffix = Cypress._.random(1e5, 1e6);
    let groupId;
    let notificationRecipients;

    before(() => {
        cy.getSystemConfig("sNewPersonNotificationRecipientIDs").then((value) => {
            notificationRecipients = value;
        });
        cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName: `Person wizard group ${suffix}` }, 200).then(({ body }) => {
            groupId = body.Id;
        });
    });

    after(() => {
        cy.restoreSystemConfig("sNewPersonNotificationRecipientIDs", notificationRecipients);
        cy.cleanupPeople(createdPersonIds);
        cy.then(() => groupId && cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, [200, 404]));
    });

    it("rejects a person without a first or last name", () => {
        cy.makePrivateAdminAPICall("POST", "/api/persons", { person: { firstName: "" } }, 400).then(({ body }) => {
            expect(body.errors).to.have.property("person.firstName");
        });
        cy.makePrivateAdminAPICall("POST", "/api/persons", { person: { firstName: "Solo" } }, 400).then(({ body }) => {
            expect(body.errors).to.have.property("person.lastName");
        });
    });

    it("rejects a bad email, an unknown family and an unknown group, and saves nothing", () => {
        const firstName = `Annrejected${suffix}`;
        const payload = {
            person: { firstName, lastName: "Wizard", email: "not-an-email", familyId: 999999, groups: [{ groupId: 999999 }] },
        };
        cy.makePrivateAdminAPICall("POST", "/api/persons", payload, 400).then(({ body }) => {
            expect(body.errors).to.have.property("person.email");
            expect(body.errors).to.have.property("person.familyId");
            expect(body.errors).to.have.property("person.groups");
        });
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${firstName}`, null, 200).its("body").should("be.empty");
    });

    it("refuses a create rather than dropping a value or changing a group role", () => {
        const firstName = `Annrefused${suffix}`;
        const person = { firstName, lastName: "Wizard" };
        const refused = (payload, path) =>
            cy.makePrivateAdminAPICall("POST", "/api/persons", payload, 400).its("body.errors").should("have.property", path);

        // A field that is not there to save, as after it is deleted with the wizard open.
        refused({ person, customFields: { c99999: "entered" } }, "customFields.c99999");
        refused({ person, customFields: { c1: 42 } }, "customFields.c1");
        refused({ person: { ...person, groups: [{ groupId, roleId: 1, roleName: "Replaced role" }] } }, "person.groups");
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${firstName}`, null, 200).its("body").should("be.empty");
    });

    it("creates a person in a family with the family's last name, a classification and a group role", () => {
        const firstName = `Wizkid${suffix}`;
        cy.makePrivateAdminAPICall("GET", "/api/family/1", null, 200).then(({ body: family }) => {
            cy.makePrivateAdminAPICall("GET", `/api/groups/${groupId}`, null, 200).then(({ body: group }) => {
                const payload = {
                    person: {
                        firstName,
                        familyId: 1,
                        roleId: 3,
                        classificationId: 1,
                        gender: 2,
                        birthDate: "2016-03-04",
                        cellPhone: "555-0199",
                        groups: [{ groupId }],
                    },
                };
                cy.makePrivateAdminAPICall("POST", "/api/persons", payload, 201).then(({ body }) => {
                    const personId = body.person.id;
                    createdPersonIds.push(personId);
                    expect(body.person.url).to.match(new RegExp(`/people/view/${personId}$`));

                    cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).then(({ body: person }) => {
                        expect(person.FirstName).to.eq(firstName);
                        expect(person.LastName).to.eq(family.Name);
                        expect(Number(person.FamId)).to.eq(1);
                        expect(Number(person.FmrId)).to.eq(3);
                        expect(Number(person.ClsId)).to.eq(1);
                        expect(Number(person.BirthYear)).to.eq(2016);
                        expect(person.CellPhone).to.eq("555-0199");
                    });
                    cy.makePrivateAdminAPICall("GET", `/api/groups/${groupId}/members`, null, 200).then(({ body: members }) => {
                        const membership = members.Person2group2roleP2g2rs.find((m) => Number(m.PersonId) === personId);
                        expect(membership, "group membership").to.exist;
                        expect(Number(membership.RoleId)).to.eq(Number(group.DefaultRole));
                    });
                });
            });
        });
    });

    it("emails the new-person recipients once the person is saved", () => {
        const lastName = `Notify${suffix}`;
        const recipient = `notify${suffix}@example.com`;
        const mailpit = (path) => cy.request(`${Cypress.mailpitUrl()}/api/v1/${path}`);
        const awaitNotification = (attempts = 20) =>
            mailpit("messages?limit=200").then(({ body }) => {
                if (body.messages.some((m) => m.To.some((to) => to.Address === recipient))) {
                    return;
                }
                expect(attempts, `a notification to ${recipient} arrived`).to.be.greaterThan(0);
                cy.wait(500);
                awaitNotification(attempts - 1);
            });

        cy.makePrivateAdminAPICall("POST", "/api/persons", { person: { firstName: "Rita", lastName, email: recipient } }, 201).then(({ body }) => {
            createdPersonIds.push(body.person.id);
            cy.setSystemConfig("sNewPersonNotificationRecipientIDs", String(body.person.id));
            cy.makePrivateAdminAPICall("POST", "/api/persons", { person: { firstName: "Newcomer", lastName } }, 201).then(({ body: created }) => {
                createdPersonIds.push(created.person.id);
                awaitNotification();
            });
        });
    });

    it("creates a person with no family", () => {
        const payload = { person: { firstName: `Solo${suffix}`, lastName: "Visitor", email: `solo${suffix}@example.com`, roleId: 1 } };
        cy.makePrivateAdminAPICall("POST", "/api/persons", payload, 201).then(({ body }) => {
            createdPersonIds.push(body.person.id);
            cy.makePrivateAdminAPICall("GET", `/api/person/${body.person.id}`, null, 200).then(({ body: person }) => {
                expect(Number(person.FamId)).to.eq(0);
                expect(Number(person.FmrId)).to.eq(0);
                expect(person.Email).to.eq(`solo${suffix}@example.com`);
            });
        });
    });
});
