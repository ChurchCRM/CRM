/// <reference types="cypress" />

import { createPersonInEditor } from "../../../support/person-editor";

/**
 * Person profile: Address card above the tabs and the Add / Edit Property popup.
 */
describe("Person profile address and properties", () => {
    let personId;
    let familyId;
    const valuedPropertyId = 1; // person property with a value prompt ("Disabled")

    const unassign = () =>
        cy.makePrivateAdminAPICall("DELETE", `/api/people/properties/person/${personId}/${valuedPropertyId}`, null, [200, 404]);

    before(() => {
        cy.setupAdminSession();
        // Explicit coordinates keep the map independent of shared seed edits and live geocoding.
        cy.request("/people/family/new").then(({ body: page }) => {
            const form = Cypress.$(new DOMParser().parseFromString(page, "text/html")).find("#familyEditor");
            const body = Object.fromEntries(form.serializeArray().map(({ name, value }) => [name, value]));
            return cy.request({
                method: "POST",
                url: "/people/family/new",
                form: true,
                followRedirect: false,
                body: { ...body, Name: "Profile Map Family", Address1: "3259 Daisy Dr", Latitude: "33.174318", Longitude: "-97.0673599", FamilySubmit: "" },
            });
        }).then((response) => {
            expect(response.status).to.eq(302);
            familyId = Number(String(response.headers.location).match(/\/people\/family\/(\d+)$/)[1]);
            return createPersonInEditor({ FirstName: "Profile", LastName: "Map", Gender: 1, Classification: 1, Family: familyId, FamilyRole: 1 });
        }).then((id) => {
            personId = id;
        });
    });

    after(() => {
        cy.cleanupPeople([personId].filter(Boolean));
        cy.cleanupFamilies([familyId].filter(Boolean));
    });

    beforeEach(() => {
        cy.setupAdminSession();
    });

    afterEach(() => {
        unassign();
    });

    it("shows the Address card above the tabs with a map", () => {
        cy.visit(`/people/view/${personId}`);
        cy.get("#person-address-card").should("contain.text", "Daisy Dr");
        cy.get("#person-map").should("exist");
        cy.get("#person-address-card")
            .invoke("offset")
            .its("top")
            .then((addressTop) => {
                cy.get("#nav-item-overview").invoke("offset").its("top").should("be.gt", addressTop);
            });
    });

    it("adds a valued property in the popup, then edits its value", () => {
        unassign();
        cy.visit(`/people/view/${personId}`);
        cy.get("#add-person-property-btn").click();
        cy.get("#add-person-property-modal").should("be.visible");
        cy.focused().should("have.id", "add-person-property-modal"); // the fade-in has finished
        cy.get("#input-person-properties").select(String(valuedPropertyId));
        cy.get("#prompt-box textarea").type("first note");
        cy.get("#assign-property-btn").click();
        cy.contains(".list-group-item", "Disabled", { timeout: 15000 }).should("contain.text", "first note");

        cy.get(".edit-property-btn").first().click();
        cy.get("#add-person-property-modal").should("be.visible").and("contain.text", "Edit Property");
        cy.focused().should("have.id", "add-person-property-modal");
        cy.get("#prompt-box textarea").should("have.value", "first note").clear().type("second note");
        cy.get("#assign-property-btn").click();
        cy.contains(".list-group-item", "Disabled", { timeout: 15000 }).should("contain.text", "second note");

        cy.get("#add-person-property-btn").click();
        cy.get(`#input-person-properties option[value="${valuedPropertyId}"]`).should("not.exist");
    });

    it("stacks the profile on a phone without sideways scrolling", () => {
        cy.viewport(390, 844);
        cy.visit(`/people/view/${personId}`);
        cy.document().then((doc) => {
            expect(doc.documentElement.scrollWidth).to.be.at.most(390);
        });
        cy.get("#person-address-card").scrollIntoView().should("be.visible");
    });
});
