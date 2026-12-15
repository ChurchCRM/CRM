/// <reference types="cypress" />

import { createPersonInEditor, savePersonEditor } from "../../../support/person-editor";

// Seed: person custom field c1 is a Person from Group field that lists group 11 (Clergy).
const PERSON_FIELD_GROUP = 11;

describe("Removing a group member clears the values that belong to them", () => {
    const suffix = `${Date.now()}`.slice(-6);
    const ids = {};
    let groupId;

    const addPerson = (group, personId) => cy.request("POST", `/api/groups/${group}/addperson/${personId}`, { RoleID: 1 });
    const removePerson = (group, personId) => cy.request("DELETE", `/api/groups/${group}/removeperson/${personId}`).its("status").should("eq", 200);
    const memberProperties = (personId) => `/groups/${groupId}/members/${personId}/properties`;
    const field = (label, selector) => cy.contains('form[name="GroupPropEditor"] tr', label).find(selector);

    function addGroupField(name, type) {
        cy.visit(`/groups/${groupId}/properties/form`);
        cy.get("#newFieldType").select(type);
        cy.get("#newFieldName").type(name);
        cy.get('button[name="AddField"]').click();
        return cy.get(`input[value="${name}"]`).closest("tr");
    }

    before(() => {
        cy.setupAdminSession();
        ["Leaving", "Staying"].forEach((firstName) => {
            createPersonInEditor({ FirstName: `${firstName}${suffix}`, LastName: "Rmcleanup", Gender: 1, Classification: 1, Family: 0 }).then((id) => {
                ids[firstName.toLowerCase()] = id;
            });
        });
    });

    after(() => {
        if (groupId) {
            cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, 200);
        }
        cy.makePrivateAdminAPICall("DELETE", `/api/groups/${PERSON_FIELD_GROUP}/removeperson/${ids.leaving}`, null, [200, 404]);
        cy.cleanupPeople([ids.leaving, ids.staying]);
    });

    it("clears their group-specific values and the group values that name them", () => {
        cy.freshAdminFormLogin();
        cy.request("POST", "/api/groups/", { groupName: `Rmcleanup ${suffix}` }).its("body.Id").then((id) => {
            groupId = id;
            cy.request("POST", `/api/groups/${id}/setGroupSpecificPropertyStatus`, { GroupSpecificPropertyStatus: true })
                .its("body.status")
                .should("eq", "group specific properties enabled");
            addPerson(id, ids.leaving);
            addPerson(id, ids.staying);
            addGroupField("Checked in", "1");
            addGroupField("Contact person", "9").find('select[name$="special"]').select(String(id));
            cy.get('button[name="SaveChanges"]').click();
        });

        cy.then(() => {
            cy.visit(memberProperties(ids.leaving));
            field("Checked in", 'input[value="true"]').check();
            cy.get('input[name="GroupPropSubmit"]').click();
            cy.visit(memberProperties(ids.staying));
            field("Contact person", "select").select(String(ids.leaving));
            cy.get('input[name="GroupPropSubmit"]').click();
            cy.visit(memberProperties(ids.staying));
            field("Contact person", "select").should("have.value", String(ids.leaving));

            removePerson(groupId, ids.leaving);
            // Rejoining shows whether the old values are still stored.
            addPerson(groupId, ids.leaving);
            cy.visit(memberProperties(ids.leaving));
            field("Checked in", 'input[value=""]').should("be.checked");
            cy.visit(memberProperties(ids.staying));
            field("Contact person", "select").should("have.value", "0");
        });
    });

    it("clears a person's Person from Group field that names them", () => {
        cy.makePrivateAdminAPICall("POST", `/api/groups/${PERSON_FIELD_GROUP}/addperson/${ids.leaving}`, { RoleID: 1 }, 200);
        savePersonEditor(ids.staying, { c1: ids.leaving }).its("status").should("eq", 302);
        cy.visit(`/people/person/${ids.staying}/edit`);
        cy.get('select[name="c1"]').should("have.value", String(ids.leaving));

        removePerson(PERSON_FIELD_GROUP, ids.leaving);
        addPerson(PERSON_FIELD_GROUP, ids.leaving);
        cy.visit(`/people/person/${ids.staying}/edit`);
        cy.get('select[name="c1"]').should("have.value", "0");
    });
});
