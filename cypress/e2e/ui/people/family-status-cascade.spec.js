/// <reference types="cypress" />

import { setConfig } from "../../../support/member-sign-in";

const INACTIVE_CLASSIFICATION = "5";

const familyIds = [];

const createFamily = (label) => {
    const name = `${label}${Date.now()}`;
    const family = { name };
    return cy
        .request({
            method: "POST",
            url: "/api/public/register/family",
            body: {
                Name: name,
                Address1: "1 Cascade Way",
                City: "Testville",
                State: "TS",
                Country: "US",
                Zip: "00000",
                people: [
                    { firstName: "Ada", lastName: name, gender: 1, role: 1, birthday: "01/15/1980" },
                    { firstName: "Bea", lastName: name, gender: 2, role: 2, birthday: "06/20/1982" },
                ],
            },
        })
        .then(({ body }) => {
            family.id = body.Id;
            familyIds.push(body.Id);
            cy.setupAdminSession();
            cy.request("POST", `/api/family/${family.id}/approve-review`);
            cy.request(`/api/persons/search/${name}`).then(({ body: matches }) => {
                const idOf = (first) => matches.find((person) => String(person.text).includes(first)).objid;
                family.ada = idOf("Ada");
                family.bea = idOf("Bea");
            });
            return cy.wrap(family);
        });
};

const familyIsActive = (family, active) =>
    cy.request(`/api/family/${family.id}`).its("body.DateDeactivated").should(active ? "not.be.ok" : "be.ok");

const personIsActive = (personId, active) =>
    cy.request(`/api/person/${personId}`).its("body.DateDeactivated").should(active ? "not.be.ok" : "be.ok");

const familyCount = () =>
    cy.request("/people/dashboard").then(({ body }) => Number(/id="familyCountDashboard">(\d+)</.exec(body)[1]));

const toggleOnPersonPage = (personId) => {
    cy.visit(`/people/view/${personId}`);
    cy.window().its("CRM.localesLoaded").should("eq", true);
    cy.get("#activateDeactivatePerson").click({ force: true });
    cy.get(".bootbox-accept").should("be.visible").click();
};

const toggleOnFamilyPage = (family) => {
    cy.visit(`/people/family/${family.id}`);
    cy.window().its("CRM.localesLoaded").should("eq", true);
    cy.get("#family-actions-dropdown").click();
    cy.get("#activateDeactivate").click();
    cy.get(".bootbox-accept").should("be.visible").click();
};

const readAlert = (text) => {
    // The confirm dialog may still be fading out behind the alert.
    cy.contains(".bootbox", text).should("be.visible").find(".bootbox-accept").click();
    cy.get(".bootbox").should("not.exist");
};

const editPerson = (personId, change) => {
    cy.visit(`/PersonEditor.php?PersonID=${personId}`);
    change();
    cy.get('button[name="PersonSubmit"]').click();
    cy.location("pathname").should("include", `/people/view/${personId}`);
};

const markDeceased = (personId) => editPerson(personId, () => cy.get("#IsDeceased").check());

describe("Secretary keeps a family's status in step with its people", () => {
    let savedInactive;

    before(() => {
        cy.getSystemConfig("sInactiveClassification").then((value) => {
            savedInactive = value;
        });
    });

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        cy.restoreSystemConfig("sInactiveClassification", savedInactive);
        cy.cleanupFamilies(familyIds);
    });

    it("deactivating the last active member deactivates the family, and reactivating brings it back", () => {
        createFamily("Cascadeperson").then((family) => {
            familyCount().then((count) => {
                toggleOnPersonPage(family.ada);
                cy.get("#person-deactivated").should("be.visible");
                cy.get(".bootbox").should("not.exist");
                familyIsActive(family, true);

                toggleOnPersonPage(family.bea);
                readAlert("has no active members left and was set inactive");
                familyIsActive(family, false);
                familyCount().should("eq", count - 1);
                cy.request("/people/family?mode=inactive").its("body").should("include", family.name);
                cy.request("/people/family").its("body").should("not.include", family.name);
                cy.visit(`/people/family/${family.id}`);
                cy.contains("Family set inactive automatically: no active members remain");

                toggleOnPersonPage(family.bea);
                readAlert("was inactive and has been reactivated");
                familyIsActive(family, true);
                personIsActive(family.ada, false);
                familyCount().should("eq", count);
            });
        });
    });

    it("deactivating and reactivating a family does the same to its people", () => {
        createFamily("Cascadefamily").then((family) => {
            toggleOnFamilyPage(family);
            readAlert("Deactivated with the family");
            cy.get("#family-deactivated").should("be.visible");
            familyIsActive(family, false);
            personIsActive(family.ada, false);
            personIsActive(family.bea, false);

            toggleOnFamilyPage(family);
            readAlert("Reactivated with the family");
            familyIsActive(family, true);
            personIsActive(family.ada, true);
            personIsActive(family.bea, true);
        });
    });

    it("marking the last living member deceased deactivates the family", () => {
        createFamily("Cascadedeceased").then((family) => {
            markDeceased(family.ada);
            familyIsActive(family, true);

            markDeceased(family.bea);
            cy.contains("#crm-toasts", "has no active members left and was set inactive");
            familyIsActive(family, false);
        });
    });

    it("moving members into and out of an Inactive classification moves the family with them", () => {
        setConfig("sInactiveClassification", INACTIVE_CLASSIFICATION);
        createFamily("Cascadeclass").then((family) => {
            const classify = (personId, id) => editPerson(personId, () => cy.get("#Classification").select(id, { force: true }));

            classify(family.ada, INACTIVE_CLASSIFICATION);
            familyIsActive(family, true);

            classify(family.bea, INACTIVE_CLASSIFICATION);
            cy.contains("#crm-toasts", "has no active members left and was set inactive");
            familyIsActive(family, false);

            classify(family.bea, "1");
            cy.contains("#crm-toasts", "was inactive and has been reactivated");
            familyIsActive(family, true);
        });
    });
});
