/// <reference types="cypress" />

import {
    addVirtualAuthenticator,
    authenticatorCredentials,
    clearVirtualCredentials,
    removeVirtualAuthenticator,
    signedAssertion,
} from "../../../support/passkeys";
import { totp } from "../../../support/totp";

/**
 * Staff passkeys on /session/begin and /account/2fa. A verified passkey signs
 * in without the authenticator-app step. The app stays enrolled, and a
 * Member Portal passkey cannot open the staff side.
 *
 * Person 48 (Kurt Diaz) has no seeded login. Person 78 (Norman Cooper) is the
 * member used by the portal passkey spec.
 */

const PERSON = 48;
const PASSWORD = "Harbor!Passkey-48";
let loginName;
let authenticatorId;

const siteOrigin = () => new URL(Cypress.config("baseUrl")).origin;

const clearPasskeys = () =>
    cy.makePrivateAdminAPICall("GET", `/admin/api/user/${PERSON}/passkeys`, null, 200).then(({ body }) => {
        body.passkeys.forEach((passkey) => {
            cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${PERSON}/passkeys/${passkey.id}`, null, 200);
        });
    });

const signInWithPassword = () => {
    cy.then(() => {
        if (authenticatorId) {
            return clearVirtualCredentials(authenticatorId);
        }
    });
    cy.clearCookies();
    cy.visit("/session/begin?manual=1");
    cy.get("#UserBox").should("be.visible").type(loginName);
    cy.get("#PasswordBox").type(`${PASSWORD}{enter}`, { log: false });
    cy.expectStaffSignedIn();
};

const enrollPasskey = () => {
    signInWithPassword();
    cy.visit("/account/2fa");
    cy.get("#staff-passkeys").should("have.attr", "data-passkey-bound", "1");
    cy.get("[data-staff-passkey-row]").should("have.length", 0);
    cy.get("#staff-passkey-add").click();
    cy.get("[data-staff-passkey-row]", { timeout: 20000 }).should("have.length", 1);
};

const signInWithPasskeyButton = () => {
    cy.clearCookies();
    cy.visit("/session/begin?manual=1");
    cy.get("#staffPasskeySignInButton").should("be.visible").click();
};

const assertionFor = (credential, signCount) =>
    cy.request({ method: "POST", url: "/session/passkey/options" }).then(({ body }) =>
        signedAssertion(credential, {
            challenge: body.publicKey.challenge,
            origin: siteOrigin(),
            rpId: new URL(siteOrigin()).hostname,
            signCount,
        }),
    );

describe("Staff passkeys", () => {
    const saved = {};

    before(function () {
        if (new URL(Cypress.config("baseUrl")).hostname !== "localhost") {
            this.skip();
        }
    });

    before(() => {
        cy.setupAdminSession({ forceLogin: true });
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${PERSON}/`, null, [200, 404]);
        cy.makePrivateAdminAPICall("POST", `/admin/api/person/${PERSON}/sign-in/enable`, {}, [200, 409]);
        cy.getSystemConfig("bStaffPasskeys").then((value) => {
            saved.bStaffPasskeys = value;
        });
        cy.getSystemConfig("bRequire2FA").then((value) => {
            saved.bRequire2FA = value;
        });
        cy.getSystemConfig("i2FAGracePeriodDays").then((value) => {
            saved.i2FAGracePeriodDays = value;
        });
        cy.getSystemConfig("iMaxFailedLogins").then((value) => {
            saved.iMaxFailedLogins = value;
        });
        cy.setSystemConfig("bStaffPasskeys", "1");
        cy.setupAdminSession({ forceLogin: true });
        cy.visit(`/admin/system/users/new?personId=${PERSON}`);
        cy.get("#UserName")
            .invoke("val")
            .then((value) => {
                expect(value, "login name").to.not.be.empty;
                loginName = value;
            });
        cy.get('input[name="accessMode"][value="admin"]').closest("label").click();
        cy.get('input[name="accessMode"][value="admin"]').should("be.checked");
        cy.get("#SaveButton").click();
        cy.url().should("include", "/admin/system/users").and("not.include", "/new");
        cy.visit(`/admin/system/users/${PERSON}/edit`);
        cy.get('input[name="accessMode"][value="admin"]').closest("label").click();
        cy.get('input[name="accessMode"][value="admin"]').should("be.checked");
        cy.get("#SaveButton").click();
        cy.visit(`/admin/system/users/${PERSON}/edit`);
        cy.get('input[name="accessMode"][value="admin"]').should("be.checked");
        cy.visit(`/admin/system/user/${PERSON}/changePassword`);
        cy.get("#NewPassword1").type(PASSWORD, { log: false });
        cy.get("#NewPassword2").type(PASSWORD, { log: false });
        cy.get("#NewPassword1").closest("form").submit();
        cy.contains("Password Change Successful");
        addVirtualAuthenticator().then((id) => {
            authenticatorId = id;
        });
    });

    beforeEach(() => {
        cy.setSystemConfig("bRequire2FA", saved.bRequire2FA ?? "0");
        cy.setSystemConfig("i2FAGracePeriodDays", saved.i2FAGracePeriodDays ?? "7");
        cy.makePrivateAdminAPICall("POST", "/admin/api/user/1/disableTwoFactor", null, 200);
        cy.makePrivateAdminAPICall("POST", `/admin/api/user/${PERSON}/disableTwoFactor`, null, 200);
        cy.makePrivateAdminAPICall("POST", `/admin/api/user/${PERSON}/login/reset`, null, 200);
        cy.expireSignInThrottle("staff-passkey.ip");
        cy.expireSignInThrottle("signin.ip");
        cy.expireSignInThrottle("signin.lockout");
        cy.makePrivateAdminAPICall("POST", `/admin/api/person/${PERSON}/sign-in/enable`, {}, [200, 409]);
        cy.then(() => {
            if (authenticatorId) {
                return clearVirtualCredentials(authenticatorId);
            }
        });
    });

    afterEach(() => {
        clearPasskeys();
    });

    after(() => {
        if (typeof saved.bStaffPasskeys === "string") {
            cy.setSystemConfig("bStaffPasskeys", saved.bStaffPasskeys);
        }
        if (typeof saved.bRequire2FA === "string") {
            cy.restoreSystemConfig("bRequire2FA", saved.bRequire2FA);
        }
        if (typeof saved.i2FAGracePeriodDays === "string") {
            cy.restoreSystemConfig("i2FAGracePeriodDays", saved.i2FAGracePeriodDays);
        }
        if (typeof saved.iMaxFailedLogins === "string") {
            cy.restoreSystemConfig("iMaxFailedLogins", saved.iMaxFailedLogins);
        }
        cy.makePrivateAdminAPICall("POST", "/admin/api/user/1/disableTwoFactor", null, 200);
        cy.then(() => {
            if (authenticatorId) {
                removeVirtualAuthenticator(authenticatorId);
                authenticatorId = undefined;
            }
        });
        cy.makePrivateAdminAPICall("POST", `/admin/api/person/${PERSON}/sign-in/enable`, {}, [200, 409]);
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${PERSON}/`, null, [200, 404]);
        cy.clearCookies();
        cy.request({
            method: "POST",
            url: "/session/begin?manual=1",
            form: true,
            body: { User: "admin", Password: "changeme" },
            followRedirect: false,
        });
        cy.request("/api/user/current/passkeys").then(({ body }) => {
            body.passkeys.forEach((passkey) => {
                cy.request("/account/2fa").then(({ body: page }) => {
                    const csrf = String(page).match(/data-csrf-token="([^"]+)"/);
                    cy.request({
                        method: "DELETE",
                        url: `/api/user/current/passkeys/${passkey.id}`,
                        headers: { "X-CSRF-Token": csrf ? csrf[1] : "" },
                        failOnStatusCode: false,
                    });
                });
            });
        });
    });

    it("hides the passkey button until staff passkeys are turned on", () => {
        cy.setSystemConfig("bStaffPasskeys", "0");
        cy.clearCookies();
        cy.visit("/session/begin");
        cy.get("#UserBox").should("be.visible");
        cy.get("#staffPasskeySignIn").should("not.exist");
        cy.get("#UserBox").should("not.have.attr", "autocomplete", "username webauthn");
        cy.setSystemConfig("bStaffPasskeys", "1");
        cy.clearCookies();
        cy.visit("/session/begin");
        cy.get("#staffPasskeySignInButton").should("be.visible");
        cy.get("#UserBox").should("have.attr", "autocomplete", "username webauthn");
    });

    it("adds a passkey and signs in with it, including a return to /admin", () => {
        enrollPasskey();
        cy.request("/api/user/current/2fa-status").its("body.IsEnabled").should("eq", false);
        cy.clearCookies();
        cy.request({ url: "/admin/", followRedirect: false }).its("status").should("eq", 302);
        cy.visit("/session/begin?manual=1");
        cy.get("#staffPasskeySignInButton").should("be.visible").click();
        cy.location("pathname", { timeout: 20000 }).should("match", /\/admin\/?$/);
        cy.expectStaffSignedIn();
    });

    it("skips the authenticator prompt and still requires it for a password", () => {
        enrollPasskey();
        cy.request({ method: "POST", url: "/api/user/current/refresh2fasecret", headers: { "content-type": "application/json" } }).then(
            ({ body }) => {
                totp(body.TwoFASecret).then((code) => {
                    cy.request({
                        method: "POST",
                        url: "/api/user/current/test2FAEnrollmentCode",
                        body: { enrollmentCode: code },
                        headers: { "content-type": "application/json" },
                    })
                        .its("body.IsEnrollmentCodeValid")
                        .should("eq", true);
                });
            },
        );

        signInWithPasskeyButton();
        cy.expectStaffSignedIn();
        cy.location("pathname").should("not.include", "two-factor");
        cy.request("/api/user/current/2fa-status").its("body.IsEnabled").should("eq", true);

        cy.then(() => clearVirtualCredentials(authenticatorId));
        cy.clearCookies();
        cy.visit("/session/begin?manual=1");
        cy.get("#UserBox").should("be.visible").type(loginName);
        cy.get("#PasswordBox").type(`${PASSWORD}{enter}`, { log: false });
        cy.location("pathname").should("include", "/session/two-factor");
        cy.get("#TwoFACode").should("be.visible");
    });

    it("does not satisfy a required authenticator app", () => {
        // The seeded administrator enrolls an authenticator first, so the API key
        // keeps working when the mandate becomes immediate for everyone else.
        cy.clearCookies();
        cy.visit("/session/begin");
        cy.get("#UserBox").type("admin");
        cy.get("#PasswordBox").type("changeme{enter}", { log: false });
        cy.expectStaffSignedIn();
        cy.request({ method: "POST", url: "/api/user/current/refresh2fasecret", headers: { "content-type": "application/json" } }).then(
            ({ body }) => totp(body.TwoFASecret).then((code) => {
                cy.request({
                    method: "POST",
                    url: "/api/user/current/test2FAEnrollmentCode",
                    body: { enrollmentCode: code },
                    headers: { "content-type": "application/json" },
                }).its("body.IsEnrollmentCodeValid").should("eq", true);
            }),
        );
        cy.setSystemConfig("bRequire2FA", "1");
        cy.setSystemConfig("i2FAGracePeriodDays", "0");

        enrollPasskey();
        cy.clearCookies();
        signInWithPasskeyButton();
        cy.location("pathname", { timeout: 20000 }).should("include", "/account/2fa");
        cy.request("/api/user/current/2fa-status").its("body.IsEnabled").should("eq", false);

        cy.setSystemConfig("bRequire2FA", saved.bRequire2FA);
        cy.setSystemConfig("i2FAGracePeriodDays", saved.i2FAGracePeriodDays);
        cy.makePrivateAdminAPICall("POST", "/admin/api/user/1/disableTwoFactor", null, 200);
    });

    it("refuses a replayed or rewound sign count", () => {
        enrollPasskey();
        const postCount = (credential, signCount) => {
            cy.clearCookies();
            cy.request("/session/begin");
            return assertionFor(credential, signCount).then((answer) =>
                cy.request({ method: "POST", url: "/session/passkey", form: true, body: answer, followRedirect: false }),
            );
        };
        cy.then(() => authenticatorCredentials(authenticatorId)).then(([credential]) => {
            // The virtual authenticator's create ceremony may store a counter above 0.
            postCount(credential, 5000).its("status").should("eq", 302);
            postCount(credential, 5000).then((response) => {
                expect(response.status).to.eq(200);
                expect(response.body).to.include("could not be used");
            });
            postCount(credential, 3).then((response) => {
                expect(response.status).to.eq(200);
                expect(response.body).to.include("could not be used");
            });
            postCount(credential, 0).then((response) => {
                expect(response.status).to.eq(200);
                expect(response.body).to.include("could not be used");
            });
            postCount(credential, 5001).its("status").should("eq", 302);
        });
    });

    it("refuses the passkey when the account is locked or sign-in is disabled", () => {
        enrollPasskey();
        cy.setSystemConfig("iMaxFailedLogins", "2");
        cy.clearCookies();
        cy.request({ method: "POST", url: "/session/begin", form: true, body: { User: loginName, Password: "wrong-password" }, followRedirect: false });
        cy.request({ method: "POST", url: "/session/begin", form: true, body: { User: loginName, Password: "wrong-password" }, followRedirect: false });
        cy.clearCookies();
        cy.visit("/session/begin?manual=1");
        cy.get("#staffPasskeySignInButton").should("be.visible").click();
        cy.contains("could not be used", { timeout: 15000 }).should("be.visible");
        cy.setSystemConfig("iMaxFailedLogins", saved.iMaxFailedLogins);
        cy.makePrivateAdminAPICall("POST", `/admin/api/user/${PERSON}/login/reset`, null, 200);
        cy.expireSignInThrottle("signin.ip");
        cy.expireSignInThrottle("signin.lockout");
        cy.expireSignInThrottle("staff-passkey.ip");

        cy.makePrivateAdminAPICall("POST", `/admin/api/person/${PERSON}/sign-in/disable`, { reason: "Staff passkey spec" }, 200).then(({ body }) => {
            expect(body.passkeysRemoved).to.be.greaterThan(0);
        });
        cy.clearCookies();
        cy.visit("/session/begin?manual=1");
        cy.get("#staffPasskeySignInButton").should("be.visible").click();
        cy.contains("could not be used", { timeout: 15000 }).should("be.visible");
        cy.makePrivateAdminAPICall("POST", `/admin/api/person/${PERSON}/sign-in/enable`, {}, 200);
    });

    it("lets the user remove a passkey and an administrator revoke one", () => {
        enrollPasskey();
        cy.visit("/account/2fa");
        cy.get("[data-passkey-remove]").click();
        cy.get("[data-staff-passkey-row]").should("have.length", 0);
        cy.get("#staff-passkeys-empty").should("be.visible");

        enrollPasskey();
        cy.clearCookies();
        cy.request({
            method: "POST",
            url: "/session/begin?manual=1",
            form: true,
            body: { User: "admin", Password: "changeme" },
            followRedirect: false,
        });
        cy.visit(`/admin/system/users/${PERSON}`);
        cy.get("[data-cy=admin-staff-passkey-remove]").click();
        cy.get(".bootbox-accept").click();
        cy.get("[data-cy=admin-staff-passkeys]").should("contain", "No passkeys yet.");
        cy.clearCookies();
        cy.visit("/session/begin?manual=1");
        cy.get("#staffPasskeySignInButton").should("be.visible").click();
        cy.contains("could not be used", { timeout: 15000 }).should("be.visible");
    });

    it("requires a recent sign-in before an administrator removes their own passkey", () => {
        cy.then(() => clearVirtualCredentials(authenticatorId));
        cy.clearCookies();
        cy.request({
            method: "POST",
            url: "/session/begin?manual=1",
            form: true,
            body: { User: "admin", Password: "changeme" },
            followRedirect: false,
        });
        cy.request("/api/user/current/passkeys").then(({ body }) => {
            body.passkeys.forEach((passkey) => {
                cy.request("/account/2fa").then(({ body: page }) => {
                    const csrf = String(page).match(/data-csrf-token="([^"]+)"/);
                    cy.request({
                        method: "DELETE",
                        url: `/api/user/current/passkeys/${passkey.id}`,
                        headers: { "X-CSRF-Token": csrf ? csrf[1] : "" },
                    });
                });
            });
        });
        cy.visit("/account/2fa");
        cy.get("#staff-passkeys").should("have.attr", "data-passkey-bound", "1");
        cy.get("#staff-passkey-add").click();
        cy.get("[data-staff-passkey-row]", { timeout: 20000 }).should("have.length", 1);
        cy.makePrivateAdminAPICall("GET", "/admin/api/user/1/passkeys", null, 200).then(({ body }) => {
            expect(body.passkeys).to.have.length(1);
            const id = body.passkeys[0].id;
            cy.clearCookies();
            cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/1/passkeys/${id}`, null, 403).then(({ body: refused }) => {
                expect(refused.message).to.eq("Enter your password to add or remove a passkey.");
            });
            cy.makePrivateAdminAPICall("GET", "/admin/api/user/1/passkeys", null, 200).its("body.passkeys").should("have.length", 1);
        });
        cy.clearCookies();
        cy.request({
            method: "POST",
            url: "/session/begin?manual=1",
            form: true,
            body: { User: "admin", Password: "changeme" },
            followRedirect: false,
        });
        cy.visit("/account/2fa");
        cy.get("[data-passkey-remove]").click();
        cy.get("[data-staff-passkey-row]").should("have.length", 0);
    });

    it("does not open the Member Portal with a staff passkey", () => {
        cy.getSystemConfig("bMemberSignIn").as("memberSignIn");
        cy.getSystemConfig("bPortalPasskeys").as("portalPasskeys");
        cy.setSystemConfig("bMemberSignIn", "1");
        cy.setSystemConfig("bPortalPasskeys", "1");
        enrollPasskey();
        cy.then(() => authenticatorCredentials(authenticatorId)).then(([credential]) => {
            cy.clearCookies();
            cy.request("/portal/login").then(({ body }) => {
                const csrf = body.match(/name="csrf_token" value="([^"]+)"/)[1];
                cy.request({
                    method: "POST",
                    url: "/portal/login/passkey/options",
                    headers: { "X-CSRF-Token": csrf },
                    body: {},
                }).then(({ body: options }) =>
                    signedAssertion(credential, {
                        challenge: options.publicKey.challenge,
                        origin: siteOrigin(),
                        rpId: new URL(siteOrigin()).hostname,
                        signCount: 0,
                    }).then((answer) => {
                        cy.request({
                            method: "POST",
                            url: "/portal/login/passkey",
                            form: true,
                            body: { csrf_token: csrf, ...answer },
                            followRedirect: false,
                        }).then((response) => {
                            expect(response.status).to.be.oneOf([200, 302, 303]);
                            if (response.status === 200) {
                                expect(response.body).to.include("sign in with your email");
                            }
                        });
                        cy.request({ url: "/api/portal/me", failOnStatusCode: false }).its("status").should("not.eq", 200);
                    }),
                );
            });
        });
        cy.get("@portalPasskeys").then((value) => cy.restoreSystemConfig("bPortalPasskeys", value));
        cy.get("@memberSignIn").then((value) => cy.restoreSystemConfig("bMemberSignIn", value));
    });
});
