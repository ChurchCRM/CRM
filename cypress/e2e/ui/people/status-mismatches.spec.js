/// <reference types="cypress" />

import { deactivateFamilyOnly, deactivatePersonOnly } from "../../../support/people-status-fixtures";

const stamp = Date.now();
const emptiedName = `Emptied${stamp}`;
const closedName = `Closed${stamp}`;

const familyIds = [];
const personIds = {};

const createFamily = (name, firstName) =>
    cy
        .request("POST", "/api/public/register/family", {
            Name: name,
            Address1: "1 Mismatch Way",
            City: "Testville",
            State: "TS",
            Country: "US",
            Zip: "00000",
            people: [{ firstName, lastName: name, gender: 1, role: 1, birthday: "01/15/1980" }],
        })
        .then(({ body }) => {
            familyIds.push(body.Id);
            cy.setupAdminSession();
            cy.request("POST", `/api/family/${body.Id}/approve-review`);
            cy.request(`/api/persons/search/${name}`).then((response) => {
                personIds[name] = response.body[0].objid;
            });
            return cy.wrap(body.Id);
        });

const count = (selector) => cy.get(selector).invoke("text").then(Number);
const expectCount = (selector, expected) => cy.get(selector).should(($badge) => expect(Number($badge.text())).to.eq(expected));

const search = (table, text) => cy.get(`#${table}_wrapper .dt-search input`).clear().type(text);

const confirmFromMenu = (toggle) => {
    cy.get(toggle).click({ force: true });
    cy.get(".bootbox .bootbox-accept").click();
};

describe("Secretary cleans up active statuses that disagree", () => {
    const baseline = {};

    before(() => {
        cy.setupAdminSession();
        cy.visit("/people/reports/status-mismatches");
        count("#familyMismatchCount").then((value) => {
            baseline.families = value;
        });
        count("#personMismatchCount").then((value) => {
            baseline.people = value;
        });

        createFamily(emptiedName, "Ada").then(() => deactivatePersonOnly(personIds[emptiedName]));
        createFamily(closedName, "Bea").then((familyId) => deactivateFamilyOnly(familyId));
    });

    after(() => {
        cy.setupAdminSession();
        cy.cleanupFamilies(familyIds);
    });

    it("finds both mismatches from People Reports and clears each from its record", () => {
        const [emptiedId] = familyIds;
        cy.setupAdminSession();
        cy.visit("/people/dashboard");
        cy.get('a[href$="/status-mismatches"]').should("not.exist");
        cy.get('.page-header a[href$="/people/reports"]').click();
        cy.get("#peopleReports").contains("a", "Status Mismatches").click();
        cy.location("pathname").should("match", /\/people\/reports\/status-mismatches$/);

        expectCount("#familyMismatchCount", baseline.families + 1);
        expectCount("#personMismatchCount", baseline.people + 1);

        search("familyMismatches", emptiedName);
        cy.get("#familyMismatches tbody tr")
            .should("have.length", 1)
            .and("contain", "everyone in it is deceased or deactivated")
            .contains("a", emptiedName)
            .click();
        cy.location("pathname").should("include", `/people/family/${emptiedId}`);
        confirmFromMenu("#activateDeactivate");
        cy.get("#family-deactivated").should("be.visible");

        cy.visit("/people/reports/status-mismatches");
        expectCount("#familyMismatchCount", baseline.families);
        search("familyMismatches", emptiedName);
        cy.get("#familyMismatches tbody").contains("a", emptiedName).should("not.exist");

        search("personMismatches", closedName);
        cy.get("#personMismatches tbody tr")
            .should("have.length", 1)
            .and("contain", "their family is deactivated")
            .contains("a", `Bea ${closedName}`)
            .click();
        cy.location("pathname").should("include", `/people/view/${personIds[closedName]}`);
        confirmFromMenu("#activateDeactivatePerson");
        cy.get("#person-deactivated").should("be.visible");

        cy.visit("/people/reports/status-mismatches");
        expectCount("#personMismatchCount", baseline.people);
        search("personMismatches", closedName);
        cy.get("#personMismatches tbody").contains("a", `Bea ${closedName}`).should("not.exist");
    });
});
