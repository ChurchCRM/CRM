/// <reference types="cypress" />

import { createPersonInEditor, savePersonEditor } from "../../../support/person-editor";

describe("Person editor labels inactive households in the family picker", () => {
    const suffix = `${Date.now()}`.slice(-6);
    const familyIds = [];
    let inactiveFamilyId;
    let activeFamilyId;
    let personId;
    const optionFor = (id) => cy.get(`#familyId option[value="${id}"]`);

    const createFamilies = (names) =>
        cy.request("/people/family/new").then(({ body: page }) => {
            const form = Cypress.$(new DOMParser().parseFromString(page, "text/html")).find("#familyEditor");
            const body = {};
            form.serializeArray().forEach(({ name, value }) => {
                body[name] = value;
            });
            body.FamilySubmit = "";
            names.forEach((name) => {
                cy.request({ method: "POST", url: "/people/family/new", form: true, body: { ...body, Name: name }, followRedirect: false }).then((response) => {
                    expect(response.status, `family ${name} saved`).to.eq(302);
                    familyIds.push(Number(String(response.headers.location).match(/\/people\/family\/(\d+)$/)[1]));
                });
            });
        });

    before(() => {
        cy.setupAdminSession();
        createFamilies([`Dormant${suffix}`, `Lively${suffix}`]).then(() => {
            [inactiveFamilyId, activeFamilyId] = familyIds;
        });
        cy.then(() => createPersonInEditor({ FirstName: `Quinn${suffix}`, LastName: `Dormant${suffix}`, Gender: 1, Classification: 1, Family: inactiveFamilyId, FamilyRole: 1 })).then((id) => {
            personId = id;
        });
        cy.then(() => cy.makePrivateAdminAPICall("POST", `/api/family/${inactiveFamilyId}/activate/false`, null, 200));
    });

    after(() => {
        cy.cleanupPeople([personId].filter(Boolean));
        cy.cleanupFamilies(familyIds);
    });

    beforeEach(() => cy.setupAdminSession());

    it("marks the inactive household and finds it by search", () => {
        cy.visit("/people/person/new");
        optionFor(inactiveFamilyId).should("contain.text", "(Inactive)");
        optionFor(activeFamilyId).should("not.contain.text", "Inactive");

        cy.get("#familyId").siblings(".ts-wrapper").find(".ts-control").click();
        cy.get("#familyId-ts-control").type(`Dormant${suffix}`);
        cy.get("#familyId-ts-dropdown .option").should("have.length", 1).and("contain.text", "(Inactive)");

        cy.get("#familyId-ts-control").clear().type(`Lively${suffix}`);
        cy.get("#familyId-ts-dropdown .option").should("have.length", 1).and("not.contain.text", "Inactive");
    });

    it("keeps a member's inactive household selected and saved", () => {
        cy.visit(`/people/person/${personId}/edit`);
        cy.get("#familyId").should("have.value", String(inactiveFamilyId));
        cy.get("#familyId option:selected").should("contain.text", "(Inactive)");

        savePersonEditor(personId, {});
        cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).its("body.FamId").then((famId) => {
            expect(Number(famId)).to.eq(inactiveFamilyId);
        });
    });
});
