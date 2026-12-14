/// <reference types="cypress" />

/**
 * The welcome tour in the Member Portal, for a person with no family who signs
 * in for the first time.
 */
import { createPersonInEditor } from "../../../support/person-editor";

let personId;

const signIn = () => {
    cy.signInAsMember(personId, { tour: true });
    cy.visit("/portal/");
};

const currentStep = () => cy.get("#firstWalk [data-first-walk-step]:visible");

const next = () => {
    cy.get("#firstWalk [data-first-walk-next]").click();
    cy.wait("@saveTour").its("response.statusCode").should("eq", 200);
};

const walkToTheLastStep = () => {
    cy.get("#firstWalk [data-first-walk-next]").then(($next) => {
        if ($next.is(":visible")) {
            next();
            walkToTheLastStep();
        }
    });
};

describe("A new member is walked through the portal menu", () => {
    before(() => {
        cy.rememberTestEnv(["admin.api.key"]);
        createPersonInEditor({
            FirstName: "Tour",
            LastName: "Member",
            Gender: 1,
            Email: `tour.member.${Date.now()}@example.com`,
        }).then((id) => {
            personId = id;
        });
    });

    after(() => {
        cy.makePrivateAdminAPICall("DELETE", `/api/person/${personId}`, null, 200);
    });

    beforeEach(() => {
        cy.intercept("POST", "**/api/portal/walk").as("saveTour");
    });

    it("starts at first sign-in, resumes at the next one and stays away once finished", () => {
        signIn();
        currentStep().should("contain.text", "Home");
        // Without a family there is no My Family page to walk to.
        cy.get("#firstWalk h3").should("not.contain.text", "My Family");

        next();
        signIn();
        cy.get("#firstWalk").should("have.attr", "data-step", "1");

        walkToTheLastStep();
        cy.get("#firstWalk [data-first-walk-end='finished']").click();
        cy.wait("@saveTour");
        cy.get("#firstWalk").should("not.exist");

        signIn();
        cy.get("#portal-main").should("exist");
        cy.get("#firstWalk").should("not.exist");
    });

    it("is shown again from the profile and can be skipped at the first step", () => {
        signIn();
        cy.visit("/portal/profile");
        cy.get("#portal-profile-tour .js-first-walk-restart").click();
        cy.get("#firstWalk").should("have.attr", "data-step", "0");

        cy.get("#firstWalk [data-first-walk-end='skipped']").click();
        cy.wait("@saveTour");
        cy.get("#firstWalk").should("not.exist");

        cy.reload();
        cy.get("#portal-main").should("exist");
        cy.get("#firstWalk").should("not.exist");
    });
});
