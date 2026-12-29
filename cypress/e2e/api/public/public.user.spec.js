/// <reference types="cypress" />

// public.user.spec.js
{
describe("API Public User", () => {
    // Basic authentication tests
    describe("Login - Basic Authentication", () => {
        it("Login with valid credentials returns an apiKey that authenticates", () => {
            // email.cleanup: no other spec relies on its key, and each login rotates it.
            const user = {
                userName: "email.cleanup@example.com",
                password: "changeme",
            };

            cy.apiRequest({
                method: "POST",
                url: "/api/public/user/login",
                headers: { "content-type": "application/json" },
                body: user,
            }).then((resp) => {
                expect(resp.status).to.eq(200);
                expect(resp.body.apiKey).to.be.a("string").and.not.be.empty;
                cy.apiRequest({
                    method: "GET",
                    url: "/api/person/1",
                    headers: { "x-api-key": resp.body.apiKey },
                }).its("status").should("eq", 200);
            });
        });

        it("Login with non-existent user returns 401 (not 404)", () => {
            cy.apiRequest({
                method: "POST",
                url: "/api/public/user/login",
                headers: { "content-type": "application/json" },
                body: { userName: "nonexistent_user_xyz", password: "anything" },
                failOnStatusCode: false,
            }).then((resp) => {
                // Should return 401 (same as wrong password) to prevent username enumeration
                expect(resp.status).to.eq(401);
            });
        });

        it("Login with wrong password returns 401", () => {
            cy.apiRequest({
                method: "POST",
                url: "/api/public/user/login",
                headers: { "content-type": "application/json" },
                body: { userName: "admin", password: "wrong_password" },
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status).to.eq(401);
            });
        });

        it("Login with empty userName returns 401", () => {
            cy.apiRequest({
                method: "POST",
                url: "/api/public/user/login",
                headers: { "content-type": "application/json" },
                body: { userName: "", password: "anything" },
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status).to.eq(401);
            });
        });

        it("Error message is generic to prevent user enumeration", () => {
            const GENERIC_ERROR = "Invalid login or password";
            const testCases = [
                { userName: "nonexistent", password: "wrong", label: "non-existent user" },
                { userName: "admin", password: "wrong", label: "wrong password" },
                { userName: "", password: "wrong", label: "empty username" },
            ];

            cy.wrap(testCases).each((testCase) => {
                cy.apiRequest({
                    method: "POST",
                    url: "/api/public/user/login",
                    headers: { "content-type": "application/json" },
                    body: { userName: testCase.userName, password: testCase.password },
                    failOnStatusCode: false,
                }).then((resp) => {
                    expect(resp.status, testCase.label).to.eq(401);
                    expect(resp.body.error, testCase.label).to.eq(GENERIC_ERROR);
                });
            });
        });
    });

    // 2FA Authentication tests
    // Uses the seeded `twofa_user` (password "changeme", usr_TwoFactorAuthSecret
    // is a Defuse-encrypted TOTP secret that decrypts to JBSWY3DPEBLW64TMMQ======).
    describe("2FA Authentication", () => {
        it("Login returns 202 requiresOTP when valid password supplied but OTP omitted", () => {
            cy.apiRequest({
                method: "POST",
                url: "/api/public/user/login",
                headers: { "content-type": "application/json" },
                body: { userName: "twofa_user", password: "changeme" },
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status).to.eq(202);
                expect(resp.body).to.have.property("requiresOTP", true);
            });
        });

        it("Login returns 401 on invalid OTP", () => {
            cy.apiRequest({
                method: "POST",
                url: "/api/public/user/login",
                headers: { "content-type": "application/json" },
                body: { userName: "twofa_user", password: "changeme", otp: "000000" },
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status).to.eq(401);
                expect(resp.body.error).to.eq("Invalid login or password");
            });
        });

        // Regression test for GHSA-f2fq-4rmp-9x8c: repeated wrong OTP codes
        // must count toward usr_FailedLogins and eventually lock the account.
        // Uses dedicated `twofa_lockout_user` (password "changeme", 2FA enrolled)
        // so the shared `twofa_user` fixture is not corrupted for other tests.
        describe("2FA OTP brute-force lockout (GHSA-f2fq-4rmp-9x8c)", () => {
            const LOCKOUT_USER = "twofa_lockout_user";
            const LOCKOUT_PASS = "changeme";
            const MAX_FAILURES = 5; // must match iMaxFailedLogins in SystemConfig

            before(() => {
                // Reset twofa_lockout_user's FailedLogins to 0 so re-runs against
                // the same DB don't silently pass via the top-level isLocked() gate
                // instead of exercising the OTP-failure counter code path.
                cy.makePrivateAdminAPICall(
                    "POST",
                    "/admin/api/user/903/login/reset",
                    null,
                    200,
                );
                // Guard: assert the server's iMaxFailedLogins matches MAX_FAILURES.
                // If this assertion fails, the loop below may trigger lockout at the
                // password gate before exhausting OTP failures, silently testing the
                // wrong code path.
                cy.makePrivateAdminAPICall(
                    "GET",
                    "/admin/api/system/config/iMaxFailedLogins",
                    null,
                    200,
                ).then((resp) => {
                    expect(
                        Number(resp.body.value),
                        "iMaxFailedLogins must equal MAX_FAILURES so the OTP-lockout code path is exercised",
                    ).to.eq(MAX_FAILURES);
                });
            });

            it("Account is locked after iMaxFailedLogins wrong OTP submissions", () => {
                // Submit MAX_FAILURES wrong OTP codes — each should increment usr_FailedLogins
                for (let i = 0; i < MAX_FAILURES; i++) {
                    cy.apiRequest({
                        method: "POST",
                        url: "/api/public/user/login",
                        headers: { "content-type": "application/json" },
                        body: { userName: LOCKOUT_USER, password: LOCKOUT_PASS, otp: String(i).padStart(6, "0") },
                        failOnStatusCode: false,
                    }).then((resp) => {
                        expect(resp.status).to.eq(401);
                    });
                }

                // After MAX_FAILURES wrong OTPs the account should be locked.
                // A fresh login with the correct password (which would normally return 202
                // requiresOTP) must now return 401 because isLocked() fires first.
                cy.apiRequest({
                    method: "POST",
                    url: "/api/public/user/login",
                    headers: { "content-type": "application/json" },
                    body: { userName: LOCKOUT_USER, password: LOCKOUT_PASS },
                    failOnStatusCode: false,
                }).then((resp) => {
                    expect(resp.status).to.eq(401);
                    expect(resp.body.error).to.eq("Invalid login or password");
                });
            });
        });
    });

    // Lockout tests
    // Uses the dedicated `login_lockout_user` (seeded, password "changeme"): this test locks it by
    // design, so no other spec may sign in as it. The DB is reset between Cypress runs.
    describe("Account Lockout", () => {
        const LOCKOUT_USER = "login_lockout_user";
        const LOCKOUT_PASS = "changeme";
        const MAX_FAILURES = 5; // matches iMaxFailedLogins default in SystemConfig

        it("Correct password still returns 401 after account is locked", () => {
            // Trigger lockout by exhausting failed login attempts
            for (let i = 0; i < MAX_FAILURES; i++) {
                cy.apiRequest({
                    method: "POST",
                    url: "/api/public/user/login",
                    headers: { "content-type": "application/json" },
                    body: { userName: LOCKOUT_USER, password: "wrong_password" },
                    failOnStatusCode: false,
                });
            }

            // Correct password should now be rejected (account locked)
            cy.apiRequest({
                method: "POST",
                url: "/api/public/user/login",
                headers: { "content-type": "application/json" },
                body: { userName: LOCKOUT_USER, password: LOCKOUT_PASS },
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status).to.eq(401);
                // Same generic message as wrong password — prevents confirming lockout state
                expect(resp.body.error).to.eq("Invalid login or password");
            });
        });

        it("Correct password returns 401 for a pre-locked seeded account", () => {
            // `locked.user` is seeded with usr_FailedLogins = 99 (well over
            // iMaxFailedLogins), so it is locked from the first request — no need
            // to exhaust attempts. Correct credentials must still return the
            // generic 401 so lockout state can't be probed.
            cy.apiRequest({
                method: "POST",
                url: "/api/public/user/login",
                headers: { "content-type": "application/json" },
                body: { userName: "locked.user", password: "changeme" },
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status).to.eq(401);
                expect(resp.body.error).to.eq("Invalid login or password");
            });
        });
    });

    // Password Reset tests
    describe("Password Reset", () => {
        it("Successful password reset request with valid user", () => {
            cy.apiRequest({
                method: "POST",
                url: "/api/public/user/password-reset",
                headers: { "content-type": "application/json" },
                body: { userName: "admin" },
            }).then((resp) => {
                expect(resp.status).to.eq(200);
                expect(resp.body).to.have.property('success');
                expect(resp.body.success).to.eq(true);
            });
        });

        it("Password reset request with non-existent user returns success (security)", () => {
            cy.apiRequest({
                method: "POST",
                url: "/api/public/user/password-reset",
                headers: { "content-type": "application/json" },
                body: { userName: "nonexistentuser123" },
            }).then((resp) => {
                expect(resp.status).to.eq(200);
                expect(resp.body).to.have.property('success');
                expect(resp.body.success).to.eq(true);
            });
        });

        it("Password reset request is case-insensitive", () => {
            cy.apiRequest({
                method: "POST",
                url: "/api/public/user/password-reset",
                headers: { "content-type": "application/json" },
                body: { userName: "ADMIN" },
            }).then((resp) => {
                expect(resp.status).to.eq(200);
                expect(resp.body.success).to.eq(true);
            });
        });
    });
});
}

// public.user-blocked-signin.spec.js
{
/**
 * API credentials of deceased and inactive people are refused (#10193).
 * Seed users (cypress/data/seed.sql), password "changeme":
 *   - deceased.user (910), inactive.user (911)
 */
const JSON_HEADERS = { "content-type": "application/json" };

function publicPost(url, body) {
    return cy.apiRequest({ method: "POST", url, headers: JSON_HEADERS, body });
}

describe("API Public User - blocked sign-in for deceased and inactive people", () => {
    before(() => {
        cy.rememberTestEnv(["deceased.api.key", "inactive.api.key"]);
    });

    const blockedUsers = [
        { userName: "deceased.user", apiKeyEnv: "deceased.api.key" },
        { userName: "inactive.user", apiKeyEnv: "inactive.api.key" },
    ];

    blockedUsers.forEach(({ userName, apiKeyEnv }) => {
        describe(userName, () => {
            it("login with the correct password returns 401 and no apiKey", () => {
                publicPost("/api/public/user/login", { userName, password: "changeme" }).then((resp) => {
                    expect(resp.status).to.eq(401);
                    expect(JSON.stringify(resp.body)).not.to.contain(Cypress.testEnv(apiKeyEnv));
                });
            });

            it("login failure looks the same as a wrong password", () => {
                publicPost("/api/public/user/login", { userName, password: "changeme" }).then((blocked) => {
                    publicPost("/api/public/user/login", { userName: "admin", password: "wrong_password" }).then(
                        (wrong) => {
                            expect(blocked.status).to.eq(wrong.status);
                            expect(blocked.body).to.deep.eq(wrong.body);
                        },
                    );
                });
            });

            it("API key request returns 401", () => {
                cy.makePrivateAPICall(Cypress.testEnv(apiKeyEnv), "GET", "/api/person/2", null, 401);
            });

            it("password reset answers like it does for an unknown user", () => {
                publicPost("/api/public/user/password-reset", { userName }).then((blocked) => {
                    publicPost("/api/public/user/password-reset", { userName: "nonexistent_user_xyz" }).then(
                        (unknown) => {
                            expect(blocked.status).to.eq(200);
                            expect(blocked.status).to.eq(unknown.status);
                            expect(blocked.body).to.deep.eq(unknown.body);
                        },
                    );
                });
            });
        });
    });
});
}

// public.user-throttling.spec.js
{
/**
 * Login throttling, temporary lockout and uniform answers (#10197).
 * Seed users, password "changeme": login_lockout_user (907), which
 * public.user.spec.js also locks, so it is unlocked before and after each test;
 * locked.user (7), locked until 2100.
 */
const JSON_HEADERS = { "content-type": "application/json" };
const PASSWORD = "changeme";
const GENERIC_ERROR = "Invalid login or password";
const LOCKOUT_USER = "login_lockout_user";
const LOCKOUT_USER_ID = 907;
const LOCKOUT_EMAIL = "login.lockout@example.com";
// email-only-staff: a successful login rotates its key, which no config depends on.
const KEYLESS_STAFF = "email.cleanup@example.com";

const login = (userName, password) =>
    cy.apiRequest({ method: "POST", url: "/api/public/user/login", headers: JSON_HEADERS, body: { userName, password } });

const resetRequest = (userName) =>
    cy.apiRequest({ method: "POST", url: "/api/public/user/password-reset", headers: JSON_HEADERS, body: { userName } });

const unlock = (userId) => cy.makePrivateAdminAPICall("POST", `/admin/api/user/${userId}/login/reset`, null, 200);

const setConfig = (name, value) =>
    cy.makePrivateAdminAPICall("POST", `/admin/api/system/config/${name}`, { value: String(value) }, 200);

const expectRefused = (resp) => {
    expect(resp.status).to.eq(401);
    expect(resp.body.error).to.eq(GENERIC_ERROR);
};

const failTimes = (count, userName) => {
    Cypress._.times(count, () => login(userName, "wrong_password").then(expectRefused));
};

const resetMailTo = (address) =>
    cy.task("mail:list", { limit: 100 }).then((result) =>
        (result.body?.messages || []).filter(
            (message) =>
                (message.To || []).some((to) => (to.Address || "").toLowerCase() === address) &&
                (message.Subject || "").includes("Password Reset"),
        ),
    );

describe("API sign-in throttling (#10197)", () => {
    let savedMaxFailedLogins;
    let maxFailedLogins;

    before(() => {
        cy.getSystemConfig("iMaxFailedLogins").then((value) => {
            savedMaxFailedLogins = value;
            maxFailedLogins = Number(value);
            expect(maxFailedLogins, "iMaxFailedLogins").to.be.greaterThan(0);
        });
    });

    beforeEach(() => unlock(LOCKOUT_USER_ID));

    afterEach(() => {
        cy.restoreSystemConfig("iMaxFailedLogins", savedMaxFailedLogins);
        unlock(LOCKOUT_USER_ID);
    });

    describe("Account lockout", () => {
        it("locks the account at iMaxFailedLogins and refuses the right password", () => {
            login(LOCKOUT_USER, PASSWORD).its("status").should("eq", 200);
            failTimes(maxFailedLogins, LOCKOUT_USER);
            login(LOCKOUT_USER, PASSWORD).then(expectRefused);
        });

        it("unlocks by itself when the lockout period ends", () => {
            failTimes(maxFailedLogins, LOCKOUT_USER);
            login(LOCKOUT_USER, PASSWORD).then(expectRefused);

            cy.expireSignInThrottle("signin.lockout", LOCKOUT_USER_ID);
            login(LOCKOUT_USER, PASSWORD).then((resp) => {
                expect(resp.status).to.eq(200);
                expect(resp.body).to.have.property("apiKey");
            });
        });

        it("starts counting from zero after the lock expires", () => {
            failTimes(maxFailedLogins, LOCKOUT_USER);
            cy.expireSignInThrottle("signin.lockout", LOCKOUT_USER_ID);

            login(LOCKOUT_USER, "wrong_password").then(expectRefused);
            login(LOCKOUT_USER, PASSWORD).its("status").should("eq", 200);
        });

        it("an administrator can unlock it at once", () => {
            failTimes(maxFailedLogins, LOCKOUT_USER);
            login(LOCKOUT_USER, PASSWORD).then(expectRefused);

            unlock(LOCKOUT_USER_ID);
            login(LOCKOUT_USER, PASSWORD).its("status").should("eq", 200);
        });

        it("never locks when iMaxFailedLogins is 0", () => {
            setConfig("iMaxFailedLogins", 0);
            failTimes(maxFailedLogins + 1, LOCKOUT_USER);
            login(LOCKOUT_USER, PASSWORD).its("status").should("eq", 200);
        });
    });

    describe("Uniform answers", () => {
        it("an unknown user, a wrong password and a locked account get the same answer", () => {
            const answers = [];
            login("no_such_user_10197", "wrong_password").then((resp) => answers.push(resp));
            login(LOCKOUT_USER, "wrong_password").then((resp) => answers.push(resp));
            login("locked.user", PASSWORD).then((resp) => answers.push(resp));

            cy.then(() => {
                answers.forEach((resp) => {
                    expectRefused(resp);
                    expect(resp.body).to.deep.eq(answers[0].body);
                });
            });
        });

        it("an unknown user takes about as long as a wrong password", () => {
            cy.expireSignInThrottle("signin.ip");
            login(LOCKOUT_USER, "wrong_password").then((wrongPassword) => {
                login("no_such_user_10197", "wrong_password").then((unknownUser) => {
                    expectRefused(unknownUser);
                    expect(unknownUser.duration, "unknown user (ms)").to.be.at.least(0.5 * wrongPassword.duration);
                });
            });
        });
    });

    describe("Per-IP throttle", () => {
        const IP_LIMIT = 3;
        let savedIpLimit;

        before(() => {
            cy.getSystemConfig("iMaxFailedLoginsPerIP").then((value) => {
                savedIpLimit = value;
            });
        });

        beforeEach(() => {
            cy.expireSignInThrottle("signin.ip");
            setConfig("iMaxFailedLoginsPerIP", IP_LIMIT);
        });

        afterEach(() => {
            cy.expireSignInThrottle("signin.ip");
            cy.restoreSystemConfig("iMaxFailedLoginsPerIP", savedIpLimit);
        });

        it("refuses every sign-in from the address once the limit is reached", () => {
            Cypress._.times(IP_LIMIT, (n) => login(`ip_probe_${n}`, "wrong_password").then(expectRefused));
            login("admin", PASSWORD).then(expectRefused);

            cy.expireSignInThrottle("signin.ip");
            login(KEYLESS_STAFF, PASSWORD).its("status").should("eq", 200);
        });

        it("counts password reset requests and still answers success", () => {
            Cypress._.times(IP_LIMIT, () =>
                resetRequest("no_such_user_10197").then((resp) => {
                    expect(resp.status).to.eq(200);
                    expect(resp.body).to.deep.eq({ success: true });
                }),
            );
            resetRequest("admin").then((resp) => expect(resp.body).to.deep.eq({ success: true }));
            login("admin", PASSWORD).then(expectRefused);
        });

        it("stays on when iMaxFailedLogins is 0", () => {
            setConfig("iMaxFailedLogins", 0);
            Cypress._.times(IP_LIMIT, (n) => login(`ip_probe_${n}`, "wrong_password").then(expectRefused));
            login("admin", PASSWORD).then(expectRefused);
        });
    });

    describe("Password reset requests", () => {
        let mailpitAvailable = false;

        before(() => {
            cy.task("mail:available").then((result) => {
                mailpitAvailable = result.available;
            });
        });

        beforeEach(() => {
            cy.expireSignInThrottle("password-reset.account");
            cy.task("mail:clear");
        });

        afterEach(() => cy.expireSignInThrottle("password-reset.account"));

        it("emails one account at most three times an hour", function () {
            if (!mailpitAvailable) {
                this.skip();
            }
            Cypress._.times(4, () =>
                resetRequest(LOCKOUT_USER).then((resp) => expect(resp.body).to.deep.eq({ success: true })),
            );
            resetMailTo(LOCKOUT_EMAIL).should("have.length", 3);
        });

        it("a new request replaces the earlier link", function () {
            if (!mailpitAvailable) {
                this.skip();
            }
            resetRequest(LOCKOUT_USER);
            resetMailTo(LOCKOUT_EMAIL).then((messages) => {
                expect(messages).to.have.length(1);
                cy.task("mail:get", { id: messages[0].ID }).then(({ body }) => {
                    const link = `${body.HTML || ""} ${body.Text || ""}`.match(/\/session\/forgot-password\/set\/[0-9a-f]+/);
                    expect(link, "reset link in the first email").to.not.eq(null);
                    resetRequest(LOCKOUT_USER);
                    cy.request(link[0]).its("body").should("contain", "Password Reset Error");
                });
            });
        });

        it("keeps the earlier link when the new email cannot be sent", function () {
            if (!mailpitAvailable) {
                this.skip();
            }
            let savedSmtpHost;
            cy.getSystemConfig("sSMTPHost").then((value) => {
                savedSmtpHost = value;
            });
            resetRequest(LOCKOUT_USER);
            resetMailTo(LOCKOUT_EMAIL).then((messages) => {
                expect(messages).to.have.length(1);
                cy.task("mail:get", { id: messages[0].ID }).then(({ body }) => {
                    const link = `${body.HTML || ""} ${body.Text || ""}`.match(/\/session\/forgot-password\/set\/[0-9a-f]+/);
                    expect(link, "reset link in the first email").to.not.eq(null);
                    setConfig("sSMTPHost", "127.0.0.1:9");
                    resetRequest(LOCKOUT_USER).then((resp) => expect(resp.body).to.deep.eq({ success: true }));
                    cy.then(() => cy.restoreSystemConfig("sSMTPHost", savedSmtpHost));
                    resetMailTo(LOCKOUT_EMAIL).should("have.length", 1);
                    cy.request(link[0]).its("body").should("include", 'id="setPasswordForm"');
                });
            });
        });
    });
});
}
