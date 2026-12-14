/// <reference types="cypress" />

/**
 * This spec runs against a throwaway user it creates and deletes, never a
 * seeded account. It used to sign in as the seeded `standard` user, and
 * changing that user's password rotated its API key
 * (User::updatePassword), which is the `user.api.key` fixture the other
 * specs in the shard authenticate with — so every later spec that used the
 * key failed with 401, and the 2FA specs that set up a standard session
 * broke with it (issue #12859). Restoring the password does not restore
 * the key, and no route sets a key to a chosen value, so the only fix is
 * to touch nothing seeded. Same approach as the successful-change test in
 * standard.user.password.spec.js.
 */
describe("A password change ends the account's other sessions", () => {
    // Person 26 (Paul Smith) is seeded, has no user account, and is not
    // referenced by any other spec. Persons 24 and 25 are taken by
    // standard.user.password.spec.js and admin.user.spec.js.
    const PERSON_ID = 26;
    const FIRST_PASSWORD = "Harbor!Lantern-26";
    const NEW_PASSWORD = "Quiver#Meadow-74x";

    let loginName;

    // The delete route is declared as $group->delete('/') inside the
    // /api/user/{userId} group, so the trailing slash is load-bearing.
    const deleteTestUser = () =>
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${PERSON_ID}/`, null, [200, 404]);

    const signIn = (username, password) => {
        cy.clearCookies();
        cy.visit("/session/begin");
        cy.get("input[name=User]").type(username);
        cy.get("input[name=Password]").type(password + "{enter}");
        cy.expectStaffSignedIn();
        return cy.getCookies();
    };

    const changePassword = (oldPassword, newPassword) => {
        cy.visit("/account/password");
        cy.get("#OldPassword").type(oldPassword);
        cy.get("#NewPassword1").type(newPassword);
        cy.get("#NewPassword2").type(newPassword);
        cy.get("#passwordChangeForm").submit();
        cy.contains("Password Change Successful");
    };

    before(() => {
        cy.setupAdminSession({ forceLogin: true });
        deleteTestUser();
        // makePrivateAdminAPICall replaces the browser session, so log in
        // again before driving the admin UI.
        cy.setupAdminSession({ forceLogin: true });

        cy.visit(`admin/system/users/new?personId=${PERSON_ID}`);
        cy.get("#UserName")
            .invoke("val")
            .then((value) => {
                expect(value, "auto-populated login name").to.not.be.empty;
                loginName = value;
            });
        cy.get("#SaveButton").click();
        cy.url().should("include", "admin/system/users").and("not.include", "/new");

        // createUser() assigns a random password and sets NeedPasswordChange.
        // Setting a known password here clears the must-change flag, so the
        // user can sign in normally.
        cy.visit(`admin/system/user/${PERSON_ID}/changePassword`);
        cy.get("#NewPassword1").type(FIRST_PASSWORD);
        cy.get("#NewPassword2").type(FIRST_PASSWORD);
        cy.get("#NewPassword1").closest("form").submit();
        cy.contains("Password Change Successful");
    });

    after(() => {
        cy.setupAdminSession({ forceLogin: true });
        deleteTestUser();
    });

    it("rejects the older session and keeps the one that changed the password", () => {
        signIn(loginName, FIRST_PASSWORD).then((sessionA) => {
            signIn(loginName, FIRST_PASSWORD);
            changePassword(FIRST_PASSWORD, NEW_PASSWORD);

            cy.visit("/account/password");
            cy.url().should("contain", "/account/password");
            cy.expectStaffSignedIn();

            cy.clearCookies();
            sessionA.forEach(({ name, value, path, domain, httpOnly, secure, sameSite }) =>
                cy.setCookie(name, value, { path, domain, httpOnly, secure, sameSite }),
            );
            cy.visit("/account/password");
            cy.url().should("contain", "/session/begin");
        });
    });
});
