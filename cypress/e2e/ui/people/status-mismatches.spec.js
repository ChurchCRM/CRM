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

const search = (table, text) => cy.get(`#${table}_wrapper .dt-search input`).clear().type(text);

const confirmFromMenu = (toggle) => {
    cy.get(toggle).click({ force: true });
    cy.get(".bootbox .bootbox-accept").click();
};

describe("Secretary cleans up active statuses that disagree", () => {
    const baseline = {};

    before(() => {
        cy.setupAdminSession();
        cy.visit("/people/status-mismatches");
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

    it("finds both mismatches from the People dashboard and clears each from its record", () => {
        const [emptiedId, closedId] = familyIds;
        cy.setupAdminSession();
        cy.visit("/people/dashboard");
        cy.get("#statusMismatchesLink").click();

        cy.then(() => {
            count("#familyMismatchCount").should((value) => expect(value).to.eq(baseline.families + 1));
            count("#personMismatchCount").should((value) => expect(value).to.eq(baseline.people + 1));
        });

        search("personMismatches", closedName);
        cy.get("#personMismatches tbody tr")
            .should("have.length", 1)
            .and("contain", `Bea ${closedName}`)
            .and("contain", "their family is deactivated");

        search("familyMismatches", emptiedName);
        cy.get("#familyMismatches tbody tr")
            .should("have.length", 1)
            .and("contain", "everyone in it is deceased or deactivated")
            .contains("a", emptiedName)
            .click();
        cy.location("pathname").should("include", `/people/family/${emptiedId}`);
        confirmFromMenu("#activateDeactivate");
        cy.get("#family-deactivated").should("be.visible");

        cy.visit("/people/status-mismatches");
        count("#familyMismatchCount").should((value) => expect(value).to.eq(baseline.families));
        cy.get(`#familyMismatches tr[data-family-id="${emptiedId}"]`).should("not.exist");

        search("personMismatches", closedName);
        cy.get("#personMismatches tbody tr").contains("a", `Bea ${closedName}`).click();
        cy.then(() => cy.location("pathname").should("include", `/people/view/${personIds[closedName]}`));
        confirmFromMenu("#activateDeactivatePerson");
        cy.get("#person-deactivated").should("be.visible");

        cy.visit("/people/status-mismatches");
        count("#personMismatchCount").should((value) => expect(value).to.eq(baseline.people));
        cy.get(`#personMismatches tr[data-person-id="${personIds[closedName]}"]`).should("not.exist");
        cy.get(`#personMismatches a[href$="/people/family/${closedId}"]`).should("not.exist");
    });
});
