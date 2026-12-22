/// <reference types="cypress" />

const SAVE = "**/api/user/*/setting/ui.first.walk";
const password = "Welcome-Tour-2026!";
const userName = `tour.staff.${Date.now()}`;
// Dave Simmons, a seeded person with no account. Only the login is deleted:
// a person who has signed in has history, so could not be.
const personId = 71;

const signIn = () => {
    cy.clearCookies();
    cy.visit("/session/begin");
    cy.get("input[name=User]").type(userName);
    cy.get("input[name=Password]").type(`${password}{enter}`);
    cy.expectStaffSignedIn();
};

const currentStep = () => cy.get("#firstWalk [data-first-walk-step]:visible");

const openFromPeek = () => {
    cy.get("#firstWalkPeek").should("be.visible").click();
    cy.get("#firstWalk").should("have.class", "show");
};

const move = (button, offset) => {
    cy.get("#firstWalk").then(($panel) => {
        const step = Number($panel.attr("data-step")) + offset;
        const url = $panel.find(`[data-first-walk-step='${step}']`).attr("data-url");
        cy.get(`#firstWalk [${button}]`).click();
        cy.wait("@saveTour").its("response.statusCode").should("eq", 200);
        if (url) cy.location("pathname").should("eq", new URL(url, window.location.origin).pathname);
        cy.get("#firstWalk").should("have.attr", "data-step", String(step));
        if (url) openFromPeek();
    });
};

const next = () => move("data-first-walk-next", 1);
const back = () => move("data-first-walk-back", -1);

const walkToTheLastStep = () => {
    cy.get("#firstWalk [data-first-walk-next]").then(($next) => {
        if ($next.is(":visible")) {
            next();
            walkToTheLastStep();
        }
    });
};

describe("A new staff member is walked through the menu", () => {
    const postAsAdmin = (url, tokenPage, body) =>
        cy.sessionCsrfToken(tokenPage).then((token) =>
            cy.request({ method: "POST", url, form: true, body: { csrf_token: token, ...body }, followRedirect: false }),
        );

    before(() => {
        cy.setupAdminSession({ forceLogin: true });
        postAsAdmin("/admin/system/users/new", `/admin/system/users/new?personId=${personId}`, {
            PersonID: personId,
            UserName: userName,
            save: "",
        });
        const passwordPage = `/admin/system/user/${personId}/changePassword`;
        postAsAdmin(passwordPage, passwordPage, { NewPassword1: password, NewPassword2: password });
    });

    after(() => {
        cy.clearCookies();
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${personId}/`, null, 200);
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

        cy.get("#firstWalk [data-first-walk-back]").should("not.be.visible");
        next();
        next();
        back();
        cy.get("#firstWalk").should("have.attr", "data-step", "1").and("have.class", "show");
        cy.get("#firstWalkPeek [data-first-walk-count]").should("contain.text", "2/");

        cy.get("#firstWalk .btn-close").click();
        cy.get("#firstWalk").should("not.have.class", "show");
        signIn();
        cy.visit("/people/dashboard");
        cy.get("#firstWalk").should("not.have.class", "show");
        cy.get("[data-first-walk-open]").click({ force: true });
        cy.get("#firstWalk").should("have.class", "show").and("have.attr", "data-step", "1");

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
