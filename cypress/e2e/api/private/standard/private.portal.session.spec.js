/// <reference types="cypress" />
import { inOwnCookieJar } from "../../../../support/cookie-jar";
import { addPasskey, clearAwaitingReview, markAwaitingReview, markFamilyInactiveOnly, resetSignIn } from "../../../../support/member-sign-in-fixtures";
import { auditRowsSince, newestAuditId, signInStatus } from "../../../../support/sign-in-audit";

// private.portal.session.spec.js
{
/**
 * Member sign-in, row 1 (#10463): the portal principal, the shared step and
 * PortalSessionMiddleware (docs/member-sign-in-design.md §3, §5, §6.4, §11.2).
 *
 * A signed-in staff session that opens the portal becomes a STAFF portal
 * session for its own person. Once the staff session itself has
 * timed out (iSessionTimeout), only the portal session is left: that is the
 * "portal principal, no user" request the portal must accept and every staff
 * route must refuse. Disable sign-in also blocks the staff session (row 4).
 * Settings, Disable sign-in and Sign out everywhere go through the admin API; the
 * person's sign-in row and the stored audit rows are read with cy.dbQuery().
 */


const staffUser = { username: "tony.wade@example.com", password: "basicjoe", personId: 3 };
const touchedConfig = ["iSessionTimeout"];

const db = (sql, params = []) =>
    cy.dbQuery(sql, params).then((result) => {
        expect(result.error, sql).to.be.null;
        return result.rows;
    });

const admin = (url, body = null, expectedStatus = 200) =>
    inOwnCookieJar(() => cy.makePrivateAdminAPICall("POST", url, body, expectedStatus));

const setConfig = (name, value) => inOwnCookieJar(() => cy.setSystemConfig(name, value));

const signOutEverywhere = () => admin(`/admin/api/person/${staffUser.personId}/sign-in/sign-out-everywhere`);

const disableSignIn = () => admin(`/admin/api/person/${staffUser.personId}/sign-in/disable`, { reason: "Session spec" });

const signIn = ({ username, password }) => {
    cy.clearCookies();
    cy.request({ method: "POST", url: "/session/begin", form: true, body: { User: username, Password: password } });
};

const openPortal = () => cy.request("/portal/").its("status").should("eq", 200);

const endStaffSession = () => {
    setConfig("iSessionTimeout", "1");
    cy.wait(2100);
};

const auditRowsSince = (personId, afterId) =>
    db("SELECT * FROM portal_signin_audit_psa WHERE psa_per_ID = ? AND psa_ID > ? ORDER BY psa_ID", [personId, afterId]);

const lastAuditId = () =>
    db("SELECT COALESCE(MAX(psa_ID), 0) AS id FROM portal_signin_audit_psa").then((rows) => Number(rows[0].id));

describe("Member Portal session (portal principal)", () => {
    const savedConfig = {};

    before(() => {
        touchedConfig.forEach((name) => {
            cy.getSystemConfig(name).then((value) => {
                savedConfig[name] = value;
            });
        });
        db("DELETE FROM person_signin_psi WHERE psi_per_ID = ?", [staffUser.personId]);
    });

    afterEach(() => {
        cy.clearCookies();
        touchedConfig.forEach((name) => cy.restoreSystemConfig(name, savedConfig[name]));
        cy.makePrivateAdminAPICall("POST", `/admin/api/person/${staffUser.personId}/sign-in/enable`, null, [200, 409]);
        cy.clearCookies();
    });

    it("starts a STAFF portal session for a staff sign-in and audits it without secrets", () => {
        lastAuditId().then((startId) => {
            signIn(staffUser);
            openPortal();

            db("SELECT * FROM person_signin_psi WHERE psi_per_ID = ?", [staffUser.personId]).then((rows) => {
                expect(rows).to.have.length(1);
                expect(rows[0].psi_LastMethod).to.eq("staff");
                expect(rows[0].psi_FirstSignIn).to.not.be.null;
                expect(rows[0].psi_LastSignIn).to.not.be.null;
                expect(rows[0].psi_LastActivity).to.not.be.null;
                expect(rows[0].psi_ProvenEmail).to.be.null;
            });

            cy.getCookies().then((cookies) => {
                const sessionValues = cookies.filter((c) => c.name.startsWith("CRM-")).map((c) => c.value);
                expect(sessionValues).to.not.be.empty;
                auditRowsSince(staffUser.personId, startId).then((rows) => {
                    const signedIn = rows.filter((row) => row.psa_Event === "signed_in");
                    expect(signedIn).to.have.length(1);
                    expect(signedIn[0].psa_Method).to.eq("staff");
                    expect(signedIn[0].psa_Reason).to.be.null;
                    expect(signedIn[0].psa_Actor_usr_ID).to.be.null;
                    expect(signedIn[0].psa_Email).to.be.null;
                    expect(signedIn[0].psa_IP).to.be.a("string").and.not.be.empty;

                    const stored = JSON.stringify(rows);
                    expect(stored).to.not.include(staffUser.password);
                    sessionValues.forEach((value) => expect(stored).to.not.include(value));
                });
            });
        });
    });

    it("accepts a portal session without a staff session and refuses it on every staff route", () => {
        signIn(staffUser);
        openPortal();
        cy.request(`/api/person/${staffUser.personId}`).its("status").should("eq", 200);

        endStaffSession();

        cy.request("/api/portal/me").then((response) => {
            expect(response.status).to.eq(200);
            expect(response.body.profile.id).to.eq(staffUser.personId);
        });
        cy.request("/portal/profile").its("status").should("eq", 200);

        cy.request({ url: `/api/person/${staffUser.personId}`, failOnStatusCode: false })
            .its("status")
            .should("eq", 401);
        cy.request({ url: "/people/dashboard", followRedirect: false }).then((response) => {
            expect(response.status).to.eq(302);
            expect(response.redirectedToUrl).to.match(/\/session\/begin$/);
        });
        cy.request({ url: "/people/properties/p", followRedirect: false }).then((response) => {
            expect(response.status).to.eq(302);
            expect(response.redirectedToUrl).to.match(/\/session\/begin$/);
        });
    });

    it("ends a portal session on the next request after its session version changes", () => {
        lastAuditId().then((startId) => {
            signIn(staffUser);
            openPortal();
            endStaffSession();
            cy.request("/api/portal/me").its("status").should("eq", 200);

            signOutEverywhere();

            cy.request({ url: "/api/portal/me", failOnStatusCode: false }).its("status").should("eq", 401);
            cy.request({ url: "/portal/", followRedirect: false }).then((response) => {
                expect(response.status).to.eq(302);
                expect(response.redirectedToUrl).to.include("/portal/login");
            });

            auditRowsSince(staffUser.personId, startId).then((rows) => {
                const ended = rows.filter((row) => row.psa_Event === "session_ended");
                expect(ended.map((row) => row.psa_Reason)).to.deep.equal(["signed_out_everywhere", "session_version"]);
                expect(ended[1].psa_Method).to.eq("staff");
            });
        });
    });

    it("ends a portal session on the next request after Disable sign-in", () => {
        lastAuditId().then((startId) => {
            signIn(staffUser);
            openPortal();
            endStaffSession();

            disableSignIn();

            cy.request({ url: "/api/portal/me", failOnStatusCode: false }).its("status").should("eq", 401);
            auditRowsSince(staffUser.personId, startId).then((rows) => {
                const ended = rows.filter((row) => row.psa_Event === "session_ended");
                expect(ended).to.have.length(1);
                expect(ended[0].psa_Reason).to.eq("sign_in_disabled");
            });
        });
    });

    it("ends both the staff session and its portal session once Disable sign-in is on", () => {
        lastAuditId().then((startId) => {
            signIn(staffUser);
            openPortal();

            disableSignIn();

            cy.request({ url: "/portal/", followRedirect: false }).then((response) => {
                expect(response.status).to.eq(302);
                expect(response.redirectedToUrl).to.include("/portal/login");
            });
            cy.request({ url: "/api/portal/me", failOnStatusCode: false }).its("status").should("eq", 401);
            cy.request({ url: "/people/dashboard", followRedirect: false }).its("status").should("eq", 302);

            auditRowsSince(staffUser.personId, startId).then((rows) => {
                expect(rows.map((row) => row.psa_Event)).not.to.include("refused");
            });
        });
    });

    it("starts a new STAFF portal session when a live staff session outlasts a version change", () => {
        lastAuditId().then((startId) => {
            signIn(staffUser);
            openPortal();

            signOutEverywhere();

            cy.request("/api/portal/me").its("status").should("eq", 200);
            auditRowsSince(staffUser.personId, startId).then((rows) => {
                expect(rows.map((row) => `${row.psa_Event}:${row.psa_Reason ?? ""}`)).to.deep.equal([
                    "signed_in:",
                    "session_ended:signed_out_everywhere",
                    "session_ended:session_version",
                    "signed_in:",
                ]);
            });
        });
    });
});
}

// private.portal.signin-blocks.spec.js
{
/**
 * Member sign-in row 4 (#10463): the sign-in blocks (docs/member-sign-in-design.md §4,
 * A13). Each ends an open member portal session on its next request. Disable sign-in also
 * refuses staff sign-in with the same answer as a wrong password; an inactive family and
 * awaiting review refuse member sign-in only, so staff sign-in, the API key and a staff
 * portal session go on. Seed staff account noperm.user (Alice Noperm, person 901, family 1),
 * password changeme; seed member Lena Black (person 100, family 20), who signs in with her email.
 *
 * The device comes from an email sign-in that stays signed in; a passkey, which only a
 * WebAuthn ceremony registers, and "awaiting review" are support fixtures. The audit and
 * the person's sign-in status are read through the admin API.
 */


const staff = { username: "noperm.user", password: "changeme", personId: 901, familyId: 1 };
const member = { personId: 100, familyId: 20 };
const GENERIC_MESSAGE = "Invalid login or password";

const adminPost = (url, body = null, expectedStatus = 200) =>
    inOwnCookieJar(() => cy.makePrivateAdminAPICall("POST", url, body, expectedStatus));

const signIn = () => {
    cy.clearCookies();
    return cy.request({
        method: "POST",
        url: "/session/begin",
        form: true,
        followRedirect: false,
        body: { User: staff.username, Password: staff.password },
    });
};

const portalSessionOnly = (options = {}) => {
    cy.signInAsMember(member.personId, options);
    cy.request("/api/portal/me").its("body.profile.id").should("eq", member.personId);
};

/** A member signed in on a remembered device, who also has a passkey. */
const portalSessionWithDeviceAndPasskey = () => {
    portalSessionOnly({ rememberDevice: true });
    addPasskey(member.personId);
    signInStatus(member.personId).then((status) => {
        expect(status.devices).to.eq(1);
        expect(status.passkeys).to.eq(1);
    });
};

const blocks = [
    {
        name: "an inactive family",
        reason: "family_inactive",
        blocksStaff: false,
        apply: (person) => markFamilyInactiveOnly(person.familyId),
    },
    {
        name: "awaiting review",
        reason: "needs_review",
        blocksStaff: false,
        apply: (person) => markAwaitingReview(person.personId),
    },
    {
        name: "Disable sign-in",
        reason: "sign_in_disabled",
        blocksStaff: true,
        apply: (person) => adminPost(`/admin/api/person/${person.personId}/sign-in/disable`, { reason: "Blocks spec" }),
    },
];

describe("Sign-in blocks for everyone", () => {
    afterEach(() => {
        cy.clearCookies();
        [staff.familyId, member.familyId].forEach((familyId) => cy.makePrivateAdminAPICall("POST", `/api/family/${familyId}/activate/true`));
        clearAwaitingReview([staff.personId, member.personId]);
        resetSignIn([staff.personId, member.personId, 27]);
    });

    blocks.forEach(({ name, reason, blocksStaff, apply }) => {
        describe(name, () => {
            if (!blocksStaff) {
                it("refuses member sign-in but leaves staff sign-in, the API key and a staff portal session open", () => {
                    signIn().its("status").should("eq", 302);
                    cy.request("/api/portal/me").its("body.profile.id").should("eq", staff.personId);
                    apply(staff);

                    cy.request("/api/portal/me").its("body.profile.id").should("eq", staff.personId);
                    cy.request({ url: "/people/dashboard", followRedirect: false }).its("status").should("eq", 200);
                    signIn().its("status").should("eq", 302);
                    cy.request({ url: "/people/dashboard", followRedirect: false }).its("status").should("eq", 200);
                    cy.makePrivateNoPermAPICall("GET", "/api/person/2", null, 200);
                    signInStatus(staff.personId).then((status) => {
                        expect(status.maySignIn).to.eq(false);
                        expect(status.reason).to.eq(reason);
                    });
                });
            } else {
                it("refuses staff sign-in with the same answer as a wrong password", () => {
                    signIn().its("status").should("eq", 302);
                    cy.clearCookies();
                    apply(staff);

                    signIn().then((response) => {
                        expect(response.status).to.eq(200);
                        expect(response.body).to.contain(GENERIC_MESSAGE);
                    });
                    cy.request({ url: "/people/dashboard", followRedirect: false }).its("status").should("eq", 302);
                });

                it("refuses the person's API key and the public login API", () => {
                    apply(staff);
                    cy.makePrivateNoPermAPICall("GET", "/api/person/2", null, 401);
                    cy.apiRequest({
                        method: "POST",
                        url: "/api/public/user/login",
                        body: { userName: staff.username, password: staff.password },
                    }).then((blocked) => {
                        cy.apiRequest({
                            method: "POST",
                            url: "/api/public/user/login",
                            body: { userName: staff.username, password: "not-the-password" },
                        }).then((wrong) => {
                            expect(blocked.status).to.eq(401);
                            expect(blocked.body).to.deep.eq(wrong.body);
                        });
                    });
                });
            }

            it("ends an open portal session on its next request", () => {
                newestAuditId().then((startId) => {
                    portalSessionOnly();
                    apply(member);
                    cy.request({ url: "/api/portal/me", failOnStatusCode: false }).its("status").should("eq", 401);
                    auditRowsSince(member.personId, startId).then((rows) => {
                        const ended = rows.filter((row) => row.event === "session_ended");
                        expect(ended).to.have.length(1);
                        expect(ended[0].reason).to.eq(reason);
                    });
                });
            });
        });
    });

    it("refuses the two-factor step once Disable sign-in is on", () => {
        cy.clearCookies();
        cy.request({ method: "POST", url: "/session/begin", form: true, body: { User: "twofa_user", Password: "changeme" } })
            .its("redirects")
            .should("satisfy", (redirects) => redirects.some((url) => url.includes("/session/two-factor")));
        adminPost("/admin/api/person/27/sign-in/disable", { reason: "Blocks spec" });

        cy.request({ method: "POST", url: "/session/two-factor", form: true, body: { TwoFACode: "000000" } }).then(
            (response) => {
                expect(response.redirects.some((url) => url.includes("/session/two-factor"))).to.eq(false);
                expect(response.redirects.some((url) => url.endsWith("/session/begin"))).to.eq(true);
            },
        );
        cy.request({ url: "/people/dashboard", followRedirect: false }).its("status").should("eq", 302);
    });

    it("Disable sign-in removes devices and passkeys and is audited with the administrator", () => {
        newestAuditId().then((startId) => {
            portalSessionWithDeviceAndPasskey();

            adminPost(`/admin/api/person/${member.personId}/sign-in/disable`, { reason: "Blocks spec" });

            cy.request({ url: "/api/portal/me", failOnStatusCode: false }).its("status").should("eq", 401);
            signInStatus(member.personId).then((status) => {
                expect(status.devices).to.eq(0);
                expect(status.passkeys).to.eq(0);
                expect(status.signInDisabled).to.eq(true);
                expect(status.disabledBy.id).to.eq(1);
                expect(status.disabledReason).to.eq("Blocks spec");
            });
            auditRowsSince(member.personId, startId).then((rows) => {
                const disabled = rows.find((row) => row.event === "sign_in_disabled");
                expect(disabled.actorId).to.eq(1);
                expect(disabled.detail).to.eq("devices=1 passkeys=1");
                expect(JSON.stringify(rows)).not.to.contain("Blocks spec");
            });

            adminPost(`/admin/api/person/${member.personId}/sign-in/enable`);
            auditRowsSince(member.personId, startId).then((rows) => {
                expect(rows.map((row) => row.event)).to.include("sign_in_enabled");
            });
            portalSessionOnly();
        });
    });

    it("Sign out everywhere ends portal sessions and revokes devices but keeps passkeys", () => {
        newestAuditId().then((startId) => {
            portalSessionWithDeviceAndPasskey();

            adminPost(`/admin/api/person/${member.personId}/sign-in/sign-out-everywhere`);

            cy.request({ url: "/api/portal/me", failOnStatusCode: false }).its("status").should("eq", 401);
            signInStatus(member.personId).then((status) => {
                expect(status.devices, "no device still signs in").to.eq(0);
                expect(status.passkeys).to.eq(1);
            });
            auditRowsSince(member.personId, startId).then((rows) => {
                const events = rows.map((row) => `${row.event}:${row.reason ?? ""}:${row.actorId ?? ""}`);
                expect(events).to.include("session_ended:signed_out_everywhere:1");
                expect(events).to.include("session_ended:session_version:");
                expect(rows.find((row) => row.reason === "signed_out_everywhere").detail).to.eq("devices=1");
            });
            portalSessionOnly();
        });
    });

    it("lets only administrators change Disable sign-in", () => {
        cy.makePrivateEditRecordsAPICall("POST", `/admin/api/person/${member.personId}/sign-in/disable`, { reason: "x" }, 403);
        cy.makePrivateUserAPICall("POST", `/admin/api/person/${member.personId}/sign-in/sign-out-everywhere`, null, 403);
        cy.makePrivateAdminAPICall("POST", "/admin/api/person/1/sign-in/disable", { reason: "x" }, 403);
        cy.makePrivateAdminAPICall("POST", `/admin/api/person/${member.personId}/sign-in/disable`, { reason: " " }, 400);
        cy.makePrivateAdminAPICall("POST", `/admin/api/person/${member.personId}/sign-in/enable`, null, 409);
        signInStatus(member.personId).its("signInDisabled").should("eq", false);
    });

    it("refuses a browser request without the CSRF token", () => {
        cy.clearCookies();
        cy.readEnv("admin.username").then((username) =>
            cy.readEnv("admin.password").then((password) =>
                cy.request({ method: "POST", url: "/session/begin", form: true, body: { User: username, Password: password } }),
            ),
        );
        cy.request({
            method: "POST",
            url: `/admin/api/person/${member.personId}/sign-in/disable`,
            body: { reason: "x" },
            failOnStatusCode: false,
        })
            .its("status")
            .should("eq", 403);
    });
});
}

// private.portal.signin-schema.spec.js
{
/**
 * Member sign-in (#10463, docs/member-sign-in-design.md §13): the person-keyed
 * tables every later row builds on, how the application reads rows it never
 * writes, and the new settings with their defaults.
 */

const TABLES = {
    person_signin_psi: [
        "psi_per_ID",
        "psi_SessionVersion",
        "psi_SignInDisabled",
        "psi_DisabledBy_usr_ID",
        "psi_DisabledAt",
        "psi_DisabledReason",
        "psi_ProvenEmail",
        "psi_ProvenAt",
        "psi_UnconfirmedEmail",
        "psi_UnconfirmedSource",
        "psi_UnconfirmedAt",
        "psi_FirstSignIn",
        "psi_LastSignIn",
        "psi_LastMethod",
        "psi_LastActivity",
        "psi_CalendarToken",
        "psi_CalendarSelection",
        "psi_Language",
        "psi_FirstWalk",
    ],
    person_signin_request_psr: [
        "psr_ID",
        "psr_per_ID",
        "psr_Email",
        "psr_TokenHash",
        "psr_CodeHash",
        "psr_BrowserHash",
        "psr_Attempts",
        "psr_CreatedAt",
        "psr_ExpiresAt",
        "psr_UsedAt",
        "psr_CancelledAt",
    ],
    person_email_change_pec: [
        "pec_ID",
        "pec_per_ID",
        "pec_Kind",
        "pec_Email",
        "pec_TokenHash",
        "pec_CreatedAt",
        "pec_ExpiresAt",
        "pec_UsedAt",
        "pec_CancelledAt",
    ],
    person_device_pdv: [
        "pdv_ID",
        "pdv_per_ID",
        "pdv_TokenHash",
        "pdv_Kind",
        "pdv_Label",
        "pdv_CreatedAt",
        "pdv_LastUsedAt",
        "pdv_ExpiresAt",
        "pdv_RevokedAt",
    ],
    person_passkey_ppk: [
        "ppk_ID",
        "ppk_per_ID",
        "ppk_CredentialId",
        "ppk_CredentialHash",
        "ppk_PublicKey",
        "ppk_SignCount",
        "ppk_UserHandle",
        "ppk_Transports",
        "ppk_Label",
        "ppk_CreatedAt",
        "ppk_LastUsedAt",
    ],
    portal_grant_pgr: [
        "pgr_ID",
        "pgr_per_ID",
        "pgr_Capability",
        "pgr_ScopeType",
        "pgr_ScopeId",
        "pgr_EndsAt",
        "pgr_Reason",
        "pgr_GrantedBy_usr_ID",
        "pgr_GrantedAt",
    ],
    portal_signin_audit_psa: [
        "psa_ID",
        "psa_Time",
        "psa_per_ID",
        "psa_Event",
        "psa_Method",
        "psa_Reason",
        "psa_Actor_usr_ID",
        "psa_Email",
        "psa_IP",
        "psa_Detail",
    ],
};

const SETTINGS = {
    bMemberSignIn: "0",
    sMemberSignInFamilyRoles: "1,2",
    sMemberSignInClassifications: "",
    iMemberSignInMinAge: "13",
    iSignInLinkMinutes: "120",
    iPortalIdleMinutes: "30",
    iRememberDeviceDays: "14",
    bPortalPasskeys: "1",
    sMemberSignInNotificationRecipientIDs: "",
    bAllowLoginAsPerson: "0",
    bLoginAsPersonCanWrite: "0",
};

const HASH = (c) => c.repeat(64);

const db = (sql, params = []) =>
    cy.dbQuery(sql, params).then((result) => {
        expect(result.error, sql).to.be.null;
        return result.rows;
    });

describe("Member sign-in schema", () => {
    // By fixed value, so a failed assertion leaves no row behind to break a retry or a later run.
    afterEach(() => {
        db("DELETE FROM person_per WHERE per_FirstName = 'Cypress' AND per_LastName = 'Sign-in Cascade'");
        db("DELETE FROM person_device_pdv WHERE pdv_TokenHash IN (?, ?)", [HASH("f"), HASH("i")]);
        db("DELETE FROM person_email_change_pec WHERE pec_TokenHash = ?", [HASH("h")]);
        db("DELETE FROM portal_grant_pgr WHERE pgr_Reason = 'Schema spec'");
    });

    Object.entries(TABLES).forEach(([table, columns]) => {
        it(`${table} has its columns`, () => {
            db("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?", [
                table,
            ]).then((rows) => {
                expect(rows.map((row) => row.COLUMN_NAME)).to.have.members(columns);
            });
        });
    });

    it("keys every table to person_per with ON DELETE CASCADE", () => {
        db(
            `SELECT rc.TABLE_NAME AS tbl, rc.REFERENCED_TABLE_NAME AS parent, rc.DELETE_RULE AS rule
               FROM information_schema.REFERENTIAL_CONSTRAINTS rc
              WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND rc.TABLE_NAME IN (${Object.keys(TABLES).map(() => "?").join(", ")})`,
            Object.keys(TABLES),
        ).then((rows) => {
            expect(rows.map((row) => row.tbl)).to.have.members(Object.keys(TABLES));
            rows.forEach((row) => {
                expect(row.parent, row.tbl).to.eq("person_per");
                expect(row.rule, row.tbl).to.eq("CASCADE");
            });
        });
    });

    it("removes a person's sign-in rows when the person is deleted", () => {
        db(
            "INSERT INTO person_per (per_FirstName, per_LastName, per_DateEntered) VALUES ('Cypress', 'Sign-in Cascade', NOW())",
        ).then((result) => {
            const personId = result.insertId;
            db("INSERT INTO person_signin_psi (psi_per_ID) VALUES (?)", [personId]);
            db(
                `INSERT INTO person_signin_request_psr
                    (psr_per_ID, psr_Email, psr_TokenHash, psr_CodeHash, psr_BrowserHash, psr_CreatedAt, psr_ExpiresAt)
                 VALUES (?, 'cascade@example.com', ?, ?, ?, NOW(), NOW())`,
                [personId, HASH("a"), HASH("b"), HASH("c")],
            );
            db(
                "INSERT INTO person_email_change_pec (pec_per_ID, pec_Kind, pec_Email, pec_TokenHash, pec_CreatedAt, pec_ExpiresAt) VALUES (?, 'change', 'cascade@example.com', ?, NOW(), NOW())",
                [personId, HASH("g")],
            );
            db(
                "INSERT INTO person_device_pdv (pdv_per_ID, pdv_TokenHash, pdv_CreatedAt, pdv_ExpiresAt) VALUES (?, ?, NOW(), NOW())",
                [personId, HASH("d")],
            );
            db(
                `INSERT INTO person_passkey_ppk (ppk_per_ID, ppk_CredentialId, ppk_CredentialHash, ppk_PublicKey, ppk_CreatedAt)
                 VALUES (?, 'Y3JlZA', ?, 'key', NOW())`,
                [personId, HASH("e")],
            );
            db(
                "INSERT INTO portal_grant_pgr (pgr_per_ID, pgr_Capability, pgr_GrantedAt) VALUES (?, 'portal.family.edit', NOW())",
                [personId],
            );
            db(
                "INSERT INTO portal_signin_audit_psa (psa_Time, psa_per_ID, psa_Event) VALUES (NOW(), ?, 'signed_in')",
                [personId],
            );

            db("DELETE FROM person_per WHERE per_ID = ?", [personId]);

            Object.keys(TABLES).forEach((table) => {
                const prefix = TABLES[table][0].split("_")[0];
                db(`SELECT COUNT(*) AS c FROM \`${table}\` WHERE ${prefix}_per_ID = ?`, [personId]).then((rows) => {
                    expect(Number(rows[0].c), table).to.eq(0);
                });
            });
        });
    });

    it("refuses a second row with the same token hash", () => {
        db(
            "INSERT INTO person_device_pdv (pdv_per_ID, pdv_TokenHash, pdv_CreatedAt, pdv_ExpiresAt) VALUES (1, ?, NOW(), NOW())",
            [HASH("f")],
        ).then(() => {
            cy.dbQuery(
                "INSERT INTO person_device_pdv (pdv_per_ID, pdv_TokenHash, pdv_CreatedAt, pdv_ExpiresAt) VALUES (1, ?, NOW(), NOW())",
                [HASH("f")],
            ).then((second) => {
                expect(second.error.code).to.eq("ER_DUP_ENTRY");
            });
        });
        const link = "INSERT INTO person_email_change_pec (pec_per_ID, pec_Kind, pec_Email, pec_TokenHash, pec_CreatedAt, pec_ExpiresAt) VALUES (1, 'confirm', 'x@example.com', ?, NOW(), NOW())";
        db(link, [HASH("h")]).then(() => {
            cy.dbQuery(link, [HASH("h")]).its("error.code").should("eq", "ER_DUP_ENTRY");
        });
    });

    it("keeps a device's replaced tokens by hash, one row per hash, removed with the device", () => {
        db("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person_device_token_pdt'").then(
            (rows) => {
                expect(rows.map((row) => row.COLUMN_NAME)).to.have.members(["pdt_TokenHash", "pdt_pdv_ID", "pdt_ReplacedAt"]);
            },
        );
        db(
            `SELECT rc.REFERENCED_TABLE_NAME AS parent, rc.DELETE_RULE AS rule
               FROM information_schema.REFERENTIAL_CONSTRAINTS rc
              WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND rc.TABLE_NAME = 'person_device_token_pdt'`,
        ).then((rows) => {
            expect(rows).to.deep.equal([{ parent: "person_device_pdv", rule: "CASCADE" }]);
        });
        db(
            "INSERT INTO person_device_pdv (pdv_per_ID, pdv_TokenHash, pdv_CreatedAt, pdv_ExpiresAt) VALUES (1, ?, NOW(), NOW())",
            [HASH("i")],
        ).then(({ insertId }) => {
            const replaced = "INSERT INTO person_device_token_pdt (pdt_TokenHash, pdt_pdv_ID, pdt_ReplacedAt) VALUES (?, ?, UTC_TIMESTAMP())";
            db(replaced, [HASH("j"), insertId]);
            cy.dbQuery(replaced, [HASH("j"), insertId]).its("error.code").should("eq", "ER_DUP_ENTRY");
            db("DELETE FROM person_device_pdv WHERE pdv_ID = ?", [insertId]);
            db("SELECT COUNT(*) AS c FROM person_device_token_pdt WHERE pdt_pdv_ID = ?", [insertId]).its("0.c").then(Number).should("eq", 0);
        });
    });

    it("drops the device row's single previous-token slot", () => {
        db(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person_device_pdv' AND COLUMN_NAME IN ('pdv_PreviousTokenHash', 'pdv_PreviousValidUntil')",
        ).should("have.length", 0);
    });

    it("declares the member sign-in settings with the design's defaults", () => {
        // cy.signInAsMember opens the member rule until the root after() hook.
        db("DELETE FROM config_cfg WHERE cfg_name IN ('bMemberSignIn', 'sMemberSignInFamilyRoles', 'sMemberSignInClassifications', 'iMemberSignInMinAge')");
        Object.entries(SETTINGS).forEach(([name, value]) => {
            cy.getSystemConfig(name).should("eq", value);
        });
    });

    it("ignores a stored grant whose scope type does not match its capability", () => {
        db(
            `INSERT INTO portal_grant_pgr (pgr_per_ID, pgr_Capability, pgr_ScopeType, pgr_ScopeId, pgr_Reason, pgr_GrantedBy_usr_ID, pgr_GrantedAt)
             VALUES (4, 'portal.family.contacts.view', 'team', 1, 'Schema spec', 1, NOW())`,
        ).then(() => {
            cy.signInAsMember(4);
            cy.request("/api/portal/family").its("body.canSeeContacts").should("eq", false);
        });
    });
});
}
