/// <reference types="cypress" />

import { saveFamilyEditor } from "../../../support/family-editor";
import { createPersonInEditor } from "../../../support/person-editor";

// Seeded Person from Group fields: person c1 lists group 11 (Clergy), family c1 lists group 9 (Church Board).
const PERSON_FIELD_GROUP = 11;
const FAMILY_FIELD_GROUP = 9;

describe("Person from Group fields mark deceased people and inactive families", () => {
    const suffix = `${Date.now()}`.slice(-6);
    const ids = {};
    const families = [];
    const familyOf = (id) => cy.makePrivateAdminAPICall("GET", `/api/person/${id}`, null, 200).then(({ body }) => Number(body.FamId));
    const optionText = (id) => cy.get(`select[name="c1"] option[value="${id}"]`).invoke("text");

    before(() => {
        cy.setupAdminSession();
        createPersonInEditor({ FirstName: `Ash${suffix}`, LastName: "Pfgstatus", Gender: 1, Classification: 1, Family: -1, FamilyRole: 1, IsDeceased: true, DateDeceased: "2020-01-01" })
            .then((id) => {
                ids.deceased = id;
                return familyOf(id);
            })
            .then((famId) => families.push(famId))
            .then(() => createPersonInEditor({ FirstName: `Blair${suffix}`, LastName: "Pfgstatus", Gender: 2, Classification: 1, Family: -1, FamilyRole: 1 }))
            .then((id) => {
                ids.inactiveFamily = id;
                return familyOf(id);
            })
            .then((famId) => {
                families.push(famId);
                cy.makePrivateAdminAPICall("POST", `/api/family/${famId}/activate/false`, null, 200);
            })
            .then(() => createPersonInEditor({ FirstName: `Casey${suffix}`, LastName: "Pfgstatus", Gender: 1, Classification: 1, Family: -1, FamilyRole: 1 }))
            .then((id) => {
                ids.living = id;
                return familyOf(id);
            })
            .then((famId) => {
                families.push(famId);
                ids.ownerFamily = famId;
                [PERSON_FIELD_GROUP, FAMILY_FIELD_GROUP].forEach((groupId) => {
                    [ids.deceased, ids.inactiveFamily, ids.living].forEach((personId) => {
                        cy.makePrivateAdminAPICall("POST", `/api/groups/${groupId}/addperson/${personId}`, { RoleID: 1 }, 200);
                    });
                });
            })
            .then(() => createPersonInEditor({ FirstName: `Drew${suffix}`, LastName: "Pfgstatus", Gender: 1, Classification: 1, Family: ids.ownerFamily, FamilyRole: 2, c1: ids.deceased }))
            .then((id) => {
                ids.owner = id;
                saveFamilyEditor(ids.ownerFamily, { c1: ids.inactiveFamily });
            });
    });

    after(() => {
        cy.cleanupPeople([ids.owner, ids.deceased, ids.inactiveFamily, ids.living].filter(Boolean));
        cy.cleanupFamilies(families.filter(Boolean));
    });

    beforeEach(() => cy.setupAdminSession());

    it("labels group members in the person editor and keeps the stored choice", () => {
        cy.visit(`/people/person/${ids.owner}/edit`);
        cy.get('select[name="c1"]').should("have.value", String(ids.deceased));
        optionText(ids.deceased).should("match", /\(Deceased\)$/);
        optionText(ids.inactiveFamily).should("match", /\(Inactive\)$/);
        optionText(ids.living).should("not.match", /Deceased|Inactive/);
    });

    it("labels group members in the family editor and keeps the stored choice", () => {
        cy.visit(`/people/family/${ids.ownerFamily}/edit`);
        cy.get('select[name="c1"]').should("have.value", String(ids.inactiveFamily));
        optionText(ids.inactiveFamily).should("match", /\(Inactive\)$/);
        optionText(ids.deceased).should("match", /\(Deceased\)$/);
        optionText(ids.living).should("not.match", /Deceased|Inactive/);
    });
});
