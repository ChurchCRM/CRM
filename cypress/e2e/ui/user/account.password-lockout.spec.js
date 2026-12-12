/// <reference types="cypress" />

import { createPersonInEditor } from "../../../support/person-editor";

/**
 * A wrong current password on either password form counts as a failed sign-in,
 * so repeated guesses lock the account (#12766).
 *
 * The spec makes its own person and user, so no seeded account is locked.
 */
describe("Wrong current passwords on the password forms lock the account (#12766)", () => {
    const PASSWORD = "Harbor!Lantern-12766";
    const NEW_PASSWORD = "Quiver#Meadow-74x";
    const tag = `Lockout${Date.now()}`;

    let personId;
    let loginName;
    let maxFailedLogins;

    const signIn = () => {
        cy.clearCookies();
        cy.visit("/session/begin");
        cy.get("input[name=User]").type(loginName);
        cy.get("input[name=Password]").type(`${PASSWORD}{enter}`);
    };

    const submitPasswordForm = (url, currentPassword) => {
        cy.visit(url);
        cy.get("#OldPassword").type(currentPassword);
        cy.get("#NewPassword1").type(NEW_PASSWORD);
        cy.get("#NewPassword2").type(NEW_PASSWORD);
        cy.get("#passwordChangeForm").submit();
    };

    const expectLockedAfterGuesses = (url) => {
        signIn();
        cy.expectStaffSignedIn();
        Cypress._.times(maxFailedLogins, () => {
            submitPasswordForm(url, "not-the-current-password");
            cy.contains("Incorrect password supplied for current user");
        });

        submitPasswordForm(url, PASSWORD);
        cy.contains("This account is locked because of too many failed login attempts.");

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

    // Last: it changes the password.
    it("still changes the password when the current one is right after a wrong guess", () => {
        signIn();
        cy.expectStaffSignedIn();
        submitPasswordForm("/account/password", "not-the-current-password");
        cy.contains("Incorrect password supplied for current user");
        submitPasswordForm("/account/password", PASSWORD);
        cy.contains("Password Change Successful");
    });
});
