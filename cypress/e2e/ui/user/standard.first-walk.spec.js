/// <reference types="cypress" />

import { createPersonInEditor } from "../../../support/person-editor";

const SAVE = "**/api/user/*/setting/ui.first.walk";
const password = "Welcome-Tour-2026!";
const userName = `tour.staff.${Date.now()}`;
let personId;

const signIn = () => {
    cy.clearCookies();
    cy.visit("/session/begin");
    cy.get("input[name=User]").type(userName);
    cy.get("input[name=Password]").type(`${password}{enter}`);
    cy.expectStaffSignedIn();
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

describe("A new staff member is walked through the menu", () => {
    before(() => {
        createPersonInEditor({ FirstName: "Tour", LastName: "Staff", Gender: 1 }).then((id) => {
            personId = id;
            cy.sessionCsrfToken(`/admin/system/users/new?personId=${id}`).then((token) =>
                cy.request({
                    method: "POST",
                    url: "/admin/system/users/new",
                    form: true,
                    body: { csrf_token: token, PersonID: id, UserName: userName, save: "" },
                    followRedirect: false,
                }),
            );
            cy.sessionCsrfToken(`/admin/system/user/${id}/changePassword`).then((token) =>
                cy.request({
                    method: "POST",
                    url: `/admin/system/user/${id}/changePassword`,
                    form: true,
                    body: { csrf_token: token, NewPassword1: password, NewPassword2: password },
                }),
            );
        });
    });

    after(() => {
        // With the new account's session cookie, the server would act as that account.
        cy.clearCookies();
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${personId}/`, null, 200);
        cy.makePrivateAdminAPICall("DELETE", `/api/person/${personId}`, null, 200);
    });

    beforeEach(() => {
        cy.intercept("POST", SAVE).as("saveTour");
    });

    it("starts at first sign-in, resumes at the next one and stays away once finished", () => {
        signIn();
        cy.visit("/people/dashboard");
        currentStep().should("contain.text", "Dashboard");
        // Only the menu this account sees is walked.
        cy.get("#firstWalk h4").then(($names) => {
            const names = $names.toArray().map((el) => el.textContent.trim());
            expect(names).to.include("People").and.not.include("Admin").and.not.include("Finance");
        });

        next();
        cy.get("#firstWalk [data-first-walk-step='1'] [data-first-walk-show]").then(($show) => {
            const target = new URL($show.prop("href")).pathname;
            cy.wrap($show).click();
            cy.location("pathname").should("eq", target);
        });
        cy.get("#firstWalk").should("have.attr", "data-step", "1");

        signIn();
        cy.visit("/people/dashboard");
        cy.get("#firstWalk").should("have.attr", "data-step", "1");

        walkToTheLastStep();
        cy.get("#firstWalk [data-first-walk-end='finished']").click();
        cy.wait("@saveTour");
        cy.get("#firstWalk").should("not.exist");

        signIn();
        cy.visit("/people/dashboard");
        cy.get("#main-content").should("exist");
        cy.get("#firstWalk").should("not.exist");
    });

    it("is shown again from the account page and can be skipped at the first step", () => {
        signIn();
        cy.visit("/account");
        cy.get("#firstWalkRestart").click();
        cy.get("#firstWalk").should("have.attr", "data-step", "0");

        cy.get("#firstWalk [data-first-walk-end='skipped']").click();
        cy.wait("@saveTour");
        cy.get("#firstWalk").should("not.exist");

        cy.reload();
        cy.get("#main-content").should("exist");
        cy.get("#firstWalk").should("not.exist");
    });
});
