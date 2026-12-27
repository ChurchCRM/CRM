    /// <reference types="cypress" />

import { ACCOUNT_VIEWPORTS, captureAccountLayout } from "../../../support/account-layout";

describe("User 2FA", () => {
    beforeEach(() => cy.setupStandardSession());
    
    it("Ensure QR code displays", () => {
        cy.visit("/account/2fa");
        cy.get("#begin2faEnrollment")
            .should("exist")
            .should("be.visible")
            .should("be.enabled")
            .click();
        cy.get("#2faQrCodeDataUri")
            .should("exist")
            .should("be.visible")
            .should("have.attr", "src");
    });

});

describe("Standard User Password", () => {
    beforeEach(() => cy.setupStandardSession());
    
    it("Change with invalid password", () => {
        cy.visit("/account/password");
        cy.get("#OldPassword").type("ILikePancakes");
        cy.get("#NewPassword1").type("changeyou");
        cy.get("#NewPassword2").type("changeyou");
        cy.get("#passwordChangeForm").submit();
        cy.url().should("contain", "/account/password");
        cy.contains("The current password you entered is not correct");
    });

    it("Change with simple password", () => {
        cy.visit("/account/password");
        cy.get("#OldPassword").type("basicjoe");
        cy.get("#NewPassword1").type("password");
        cy.get("#NewPassword2").type("password");
        cy.get("#passwordChangeForm").submit();
        cy.url().should("contain", "/account/password");
        cy.contains(
            "Your password choice is too obvious. Please choose something else.",
        );
    });

    it("Change with old password", () => {
        cy.visit("/account/password");
        cy.get("#OldPassword").type("basicjoe");
        cy.get("#NewPassword1").type("basicjoe");
        cy.get("#NewPassword2").type("basicjoe");
        cy.get("#passwordChangeForm").submit();
        cy.url().should("contain", "/account/password");
        cy.contains("Your new password must not match your old one");
    });

    it("Change with like old password", () => {
        cy.visit("/account/password");
        cy.get("#OldPassword").type("basicjoe");
        cy.get("#NewPassword1").type("basicjoe2");
        cy.get("#NewPassword2").type("basicjoe2");
        cy.get("#passwordChangeForm").submit();
        cy.url().should("contain", "/account/password");
        cy.contains("Your new password is too similar to your old one");
    });

    it("States the password rules, and repeats the length rule when the new password is too short", () => {
        const lengthRule = "Passwords must be at least 8 characters long.";
        cy.visit("/account/password");
        cy.get("#PasswordRules").should(
            "have.text",
            `${lengthRule} Do not use your name or a common password. Choose one that is clearly different from your current password.`,
        );
        cy.get('label[for="OldPassword"]').should("contain", "Current Password");
        cy.get("#OldPassword").should("have.attr", "autocomplete", "current-password").type("basicjoe");
        cy.get("#NewPassword1").should("have.attr", "autocomplete", "new-password").type("Aa1!567");
        cy.get("#NewPassword2").should("have.attr", "autocomplete", "new-password").type("Aa1!567");
        cy.get("#passwordChangeForm").submit();
        cy.get("#NewPasswordError").should("have.text", lengthRule);
    });

    it("Change with a confirmation that does not match", () => {
        cy.visit("/account/password");
        cy.get("#OldPassword").type("ILikePancakes");
        cy.get("#NewPassword1").type("changeyou");
        cy.get("#NewPassword2").type("changeyou2");
        cy.get("#passwordChangeForm").submit();
        cy.get("#NewPasswordError").should("have.text", "You must enter the same password in both boxes");
        cy.get("#NewPassword1").should("have.value", "changeyou");
    });

    it("Shows a password strength meter while typing", () => {
        cy.visit("/account/password");
        cy.get("#PasswordStrengthContainer").should("not.be.visible");
        cy.get("#NewPassword1").type("abc");
        cy.get("#PasswordStrengthContainer").should("be.visible");
        cy.get("#PasswordStrengthLabel").should("have.text", "Weak");
        cy.get("#PasswordStrengthBar").should("have.attr", "aria-valuenow", "25");
        cy.get("#PasswordStrengthHint").should("not.be.empty");
        // 7 chars with all character classes: capped at Weak under default min length (8)
        cy.get("#NewPassword1").clear().type("Aa1!567");
        cy.get("#PasswordStrengthLabel").should("have.text", "Weak");
        cy.get("#PasswordStrengthBar").should("have.attr", "aria-valuenow", "25");
        // 6 characters, although JavaScript's .length says 9
        cy.get("#NewPassword1").clear().type("Aa1😀😀😀");
        cy.get("#PasswordStrengthLabel").should("have.text", "Weak");
        cy.get("#PasswordStrengthBar").should("have.attr", "aria-valuenow", "25");
        cy.get("#NewPassword1").clear().type("P@ssw0rd!2026");
        cy.get("#PasswordStrengthLabel").should("have.text", "Strong");
        cy.get("#PasswordStrengthBar").should("have.attr", "aria-valuenow", "100");
        cy.get("#NewPassword2").type("P@ssw0rd!2027");
        cy.get("#passwordChangeForm").submit();
        cy.get("#NewPasswordError").should("have.text", "You must enter the same password in both boxes");
        cy.get("#NewPassword1").clear();
        cy.get("#PasswordStrengthContainer").should("not.be.visible");
    });

    it("Server refuses a confirmation that does not match", () => {
        cy.visit("/account/password");
        cy.get("input[name=csrf_token]")
            .invoke("val")
            .then((csrfToken) =>
                cy.request({
                    method: "POST",
                    url: "/account/password",
                    form: true,
                    body: {
                        csrf_token: csrfToken,
                        OldPassword: "ILikePancakes",
                        NewPassword1: "changeyou",
                        NewPassword2: "changeyou2",
                    },
                }),
            )
            .its("body")
            .should("contain", "You must enter the same password in both boxes")
            .and("not.contain", "The current password you entered is not correct");
    });

    it("Server refuses a blank new password", () => {
        cy.visit("/account/password");
        cy.get("input[name=csrf_token]")
            .invoke("val")
            .then((csrfToken) =>
                cy.request({
                    method: "POST",
                    url: "/account/password",
                    form: true,
                    body: { csrf_token: csrfToken, OldPassword: "ILikePancakes", NewPassword1: " ", NewPassword2: " " },
                }),
            )
            .its("body")
            .should("contain", "Enter a new password")
            .and("not.contain", "The current password you entered is not correct");
    });

});

/**
 * The only test here that actually succeeds in changing a password, and so the
 * only one with a side effect.
 *
 * User::updatePassword() rotates usr_apiKey (GHSA-f2fq-4rmp-9x8c). This test
 * used to run against tony.wade (user 3), whose seeded key is the
 * `user.api.key` fixture that cypress/configs/*.ts hand to
 * cy.makePrivateUserAPICall — so a single run destroyed it and every later run
 * against the same database failed with 401 until the database was reseeded
 * (issue #9778). Restoring the seeded value afterwards is not possible from a
 * spec: no route sets an API key to a chosen value, /user/{id}/apikey/regen
 * only generates a random one and the field on the user settings page is
 * readonly.
 *
 * So the test creates its own user, does the round trip against that, and
 * deletes it again. Nothing seeded is touched.
 */
describe("Standard User Password - successful change", () => {
    // Person 24 (Clyde Ray) is seeded, has no user account, and is not
    // referenced by any other spec. Person 25 is deliberately avoided:
    // ui-admin/admin.user.spec.js creates and deletes a user for it.
    const PERSON_ID = 24;
    const FIRST_PASSWORD = "TheFirstPasswordForTheThrowawayUser";
    const SECOND_PASSWORD = "SomeThingsAreBetterLeftUnChangedJustKidding";

    let loginName;

    // The delete route is declared as $group->delete('/') inside the
    // /api/user/{userId} group, so the trailing slash is load-bearing:
    // /admin/api/user/24 is a 404, /admin/api/user/24/ is the route.
    const deleteTestUser = () =>
        cy.makePrivateAdminAPICall(
            "DELETE",
            `/admin/api/user/${PERSON_ID}/`,
            null,
            // 404 when a previous run already cleaned up.
            [200, 404],
        );

    before(() => {
        cy.setupAdminSession({ forceLogin: true });
        deleteTestUser();
        // makePrivateAdminAPICall replaces the browser session, so log in again
        // before driving the admin UI.
        cy.setupAdminSession({ forceLogin: true });

        cy.visit(`admin/system/users/new?personId=${PERSON_ID}`);
        cy.get("#UserName")
            .invoke("val")
            .then((value) => {
                expect(value, "auto-populated login name").to.not.be.empty;
                loginName = value;
            });
        cy.get("#SaveButton").click();
        // createUser() failures re-render the editor rather than redirecting, and
        // the editor URL also contains "admin/system/users" — so assert we left
        // the /new form, not merely that the path looks right.
        cy.url().should("include", "admin/system/users").and("not.include", "/new");

        // createUser() assigns a random password and sets NeedPasswordChange.
        // adminSetUserPassword() gives us a password we know and clears the
        // must-change flag, so the user can log in normally.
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

    it("Change then back", () => {
        cy.visit("/session/end");
        cy.loginWithCredentials(loginName, FIRST_PASSWORD, "pw-round-trip-1");
        cy.visit("/account/password");
        cy.get("#OldPassword").type(FIRST_PASSWORD);
        cy.get("#NewPassword1").type(SECOND_PASSWORD);
        cy.get("#NewPassword2").type(SECOND_PASSWORD);
        cy.get("#passwordChangeForm").submit();
        cy.url().should("contain", "/account/password");
        cy.contains("Password Change Successful");

        cy.visit("/session/end");
        cy.loginWithCredentials(loginName, SECOND_PASSWORD, "pw-round-trip-2");
        cy.visit("/account/password");
        cy.get("#OldPassword").type(SECOND_PASSWORD);
        cy.get("#NewPassword1").type(FIRST_PASSWORD);
        cy.get("#NewPassword2").type(FIRST_PASSWORD);
        cy.get("#passwordChangeForm").submit();
        cy.url().should("contain", "/account/password");
        cy.contains("Password Change Successful");
        ACCOUNT_VIEWPORTS.forEach(({ width, height }) => {
            cy.viewport(width, height);
            ["default", "dark"].forEach((mode) => captureAccountLayout("password-changed", mode));
        });
    });
});

/**
 * Forced password-change presentation of the strength meter (#11601).
 *
 * mustchange.user is seeded with usr_NeedPasswordChange = 1 and password
 * "changeme" (cypress/data/seed.sql). Logging in through /session/begin is
 * the real auth flow: LocalAuthentication redirects the login to
 * /account/password, which renders the forced form. The test never submits
 * a matching change, so the seeded user's password and flag are untouched
 * and the spec is repeatable without cleanup.
 */
describe("Forced Password Change Strength Meter", () => {
    it("Shows a password strength meter on the forced-change form", () => {
        cy.clearCookies();
        cy.visit("/session/begin");
        cy.get("input[name=User]").type("mustchange.user");
        cy.get("input[name=Password]").type("changeme{enter}");
        cy.url({ timeout: 10000 }).should("include", "/account/password");
        cy.contains("Password Change Required").should("be.visible");
        cy.get("#OldPasswordHelp").should("be.visible").and("have.text", "This is the password you used to sign in.");
        cy.get("#PasswordRules").should("be.visible").and("contain", "Passwords must be at least 8 characters long.");

        cy.get("#PasswordStrengthContainer").should("not.be.visible");
        cy.get("#NewPassword1").type("abc");
        cy.get("#PasswordStrengthContainer").should("be.visible");
        cy.get("#PasswordStrengthLabel").should("have.text", "Weak");
        cy.get("#PasswordStrengthBar").should("have.attr", "aria-valuenow", "25");
        cy.get("#PasswordStrengthHint").should("not.be.empty");
        // 7 chars with all character classes: capped at Weak under default min length (8)
        cy.get("#NewPassword1").clear().type("Aa1!567");
        cy.get("#PasswordStrengthLabel").should("have.text", "Weak");
        cy.get("#PasswordStrengthBar").should("have.attr", "aria-valuenow", "25");
        cy.get("#NewPassword1").clear().type("P@ssw0rd!2026");
        cy.get("#PasswordStrengthLabel").should("have.text", "Strong");
        cy.get("#PasswordStrengthBar").should("have.attr", "aria-valuenow", "100");
        cy.get("#PasswordStrengthHint").should("not.be.empty");
        cy.get("#NewPassword2").type("P@ssw0rd!2027");
        cy.get("#passwordChangeForm").submit();
        cy.get("#NewPasswordError").should("have.text", "You must enter the same password in both boxes");
        cy.get("#NewPassword1").should("have.value", "P@ssw0rd!2026");
        cy.get("#NewPassword1").clear();
        cy.get("#PasswordStrengthContainer").should("not.be.visible");
    });
});

describe("Password Strength Meter - configured minimum length", () => {
    let originalMinPasswordLength;

    before(() => {
        cy.getSystemConfig("iMinPasswordLength").then((value) => {
            originalMinPasswordLength = value;
        });
    });

    after(() => {
        cy.restoreSystemConfig("iMinPasswordLength", originalMinPasswordLength);
    });

    it("Respects a raised iMinPasswordLength on the standard password form", () => {
        cy.setSystemConfig("iMinPasswordLength", 12);
        cy.setupStandardSession();
        cy.visit("/account/password");

        cy.get("#PasswordStrengthContainer").should("have.attr", "data-min-length", "12");

        // 10 chars with all character classes: >= 8, but shorter than configured min (12) -> capped at Weak
        cy.get("#NewPassword1").type("P@ssw0rd!2");
        cy.get("#PasswordStrengthContainer").should("be.visible");
        cy.get("#PasswordStrengthLabel").should("have.text", "Weak");
        cy.get("#PasswordStrengthBar").should("have.attr", "aria-valuenow", "25");

        // 12 chars (mixed case + digit, no symbol): hits first length point (12) but not second (16) -> Good
        cy.get("#NewPassword1").clear().type("Abcdefghijk1");
        cy.get("#PasswordStrengthLabel").should("have.text", "Good");
        cy.get("#PasswordStrengthBar").should("have.attr", "aria-valuenow", "75");

        // 16 chars (12 + 4, mixed case + digit, no symbol): hits both length points -> Strong
        cy.get("#NewPassword1").clear().type("Abcdefghijk12345");
        cy.get("#PasswordStrengthLabel").should("have.text", "Strong");
        cy.get("#PasswordStrengthBar").should("have.attr", "aria-valuenow", "100");
    });

    it("Respects a raised iMinPasswordLength on the forced-change form", () => {
        cy.setSystemConfig("iMinPasswordLength", 12);
        cy.clearCookies();
        cy.visit("/session/begin");
        cy.get("input[name=User]").type("mustchange.user");
        cy.get("input[name=Password]").type("changeme{enter}");
        cy.url({ timeout: 10000 }).should("include", "/account/password");
        cy.contains("Password Change Required").should("be.visible");

        cy.get("#PasswordStrengthContainer").should("have.attr", "data-min-length", "12");

        cy.get("#NewPassword1").type("P@ssw0rd!2");
        cy.get("#PasswordStrengthLabel").should("have.text", "Weak");
        cy.get("#PasswordStrengthBar").should("have.attr", "aria-valuenow", "25");

        cy.get("#NewPassword1").clear().type("Abcdefghijk1");
        cy.get("#PasswordStrengthLabel").should("have.text", "Good");
        cy.get("#PasswordStrengthBar").should("have.attr", "aria-valuenow", "75");

        cy.get("#NewPassword1").clear().type("Abcdefghijk12345");
        cy.get("#PasswordStrengthLabel").should("have.text", "Strong");
        cy.get("#PasswordStrengthBar").should("have.attr", "aria-valuenow", "100");
    });
});
