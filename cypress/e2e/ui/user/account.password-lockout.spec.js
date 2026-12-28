/// <reference types="cypress" />

import { createPersonInEditor } from "../../../support/person-editor";

describe("Password change lockout", () => {
    const PASSWORD = "Harbor!Lantern-12766";
    const NEW_PASSWORD = "Quiver#Meadow-74x";
    const tag = `Lockout${Date.now()}`;

    let personId;
    let loginName;
    let maxFailedLogins;
    let lockoutMinutes;

    const signIn = (username = loginName, password = PASSWORD) => {
        cy.clearCookies();
        cy.visit("/session/begin");
        cy.get("input[name=User]").type(username);
        cy.get("input[name=Password]").type(`${password}{enter}`, { log: false });
    };

    const submitPasswordForm = (url, currentPassword) => {
        cy.visit(url);
        cy.get("#OldPassword").type(currentPassword);
        cy.get("#NewPassword1").type(NEW_PASSWORD);
        cy.get("#NewPassword2").type(NEW_PASSWORD);
        cy.get("#passwordChangeForm").submit();
        cy.wait("@passwordChange").its("response.statusCode").should("eq", 200);
    };

    const expectLockedAfterGuesses = (url) => {
        signIn();
        cy.expectStaffSignedIn();
        Cypress._.times(maxFailedLogins, () => {
            submitPasswordForm(url, "not-the-current-password");
            cy.contains("The current password you entered is not correct");
        });

        submitPasswordForm(url, PASSWORD);
        cy.contains("#passwordChangeForm", `Minutes until it unlocks by itself: ${lockoutMinutes}`).should("be.visible");

        signIn();
        cy.url().should("contain", "/session/begin");
        cy.contains("Invalid login or password");
    };

    const unlock = () => cy.makePrivateAdminAPICall("POST", `/admin/api/user/${personId}/login/reset`, null, 200);

    before(() => {
        cy.getSystemConfig("iMaxFailedLogins").then((value) => {
            maxFailedLogins = Number(value);
            expect(maxFailedLogins, "lockout is on").to.be.greaterThan(0);
        });
        cy.getSystemConfig("iLoginLockoutMinutes").then((value) => {
            lockoutMinutes = Math.max(1, Number(value));
        });
        createPersonInEditor({ FirstName: "Pat", LastName: tag, Gender: 1, Classification: 1 }).then((id) => {
            personId = id;
        });

        cy.setupAdminSession({ forceLogin: true });
        cy.then(() => cy.visit(`admin/system/users/new?personId=${personId}`));
        cy.get("#UserName")
            .invoke("val")
            .then((value) => {
                loginName = value;
            });
        cy.get("#SaveButton").click();
        cy.url().should("include", "admin/system/users").and("not.include", "/new");

        // A new user gets a random password and must change it; this sets one we know.
        cy.then(() => cy.visit(`admin/system/user/${personId}/changePassword`));
        cy.get("#NewPassword1").type(PASSWORD);
        cy.get("#NewPassword2").type(PASSWORD);
        cy.get("#NewPassword1").closest("form").submit();
        cy.contains("Password Change Successful");
    });

    beforeEach(() => {
        cy.intercept("POST", /\/(account|portal\/profile)\/password$/).as("passwordChange");
    });

    afterEach(() => {
        unlock();
    });

    after(() => {
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${personId}/`, null, [200, 404]);
        cy.cleanupPeople([personId]);
        cy.then(() => Cypress.session.clearAllSavedSessions());
    });

    it("locks the account after repeated wrong current passwords on the account form", () => {
        expectLockedAfterGuesses("/account/password");
    });

    it("locks the account after repeated wrong current passwords on the portal form", () => {
        expectLockedAfterGuesses("/portal/profile/password");
    });

    describe("Required password change", () => {
        after(() => {
            cy.makePrivateAdminAPICall("POST", "/admin/api/user/8/login/reset", null, 200);
        });

        it("allows another sign-in after current-password typos reach the account lockout threshold", () => {
            signIn("mustchange.user", "changeme");
            cy.location("pathname").should("match", /\/account\/password$/);
            Cypress._.times(maxFailedLogins, () => {
                submitPasswordForm("/account/password", "not-the-current-password");
                cy.contains("#passwordChangeForm", "The current password you entered is not correct").should("be.visible");
            });

            signIn("mustchange.user", "changeme");
            cy.location("pathname").should("match", /\/account\/password$/);
        });
    });

    // Last: it changes the password.
    it("still changes the password when the current one is right after a wrong guess", () => {
        signIn();
        cy.expectStaffSignedIn();
        submitPasswordForm("/account/password", "not-the-current-password");
        cy.contains("The current password you entered is not correct");
        submitPasswordForm("/account/password", PASSWORD);
        cy.contains("Password Change Successful");
    });
});
