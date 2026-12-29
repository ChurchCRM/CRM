// Shared steps for the member email sign-in specs (#10463, design §6.1).
// Settings go through the admin API, which checks them as the Sign-in tab does.
// The throttle windows, sign-in requests and stored audit rows have no HTTP
// surface, so they are ended and read in SQL.

import { inOwnCookieJar } from "./cookie-jar";

export const ANSWER = "If this address can be used to sign in";

const SETTINGS = [
    "bMemberSignIn",
    "sMemberSignInFamilyRoles",
    "sMemberSignInClassifications",
    "iMemberSignInMinAge",
    "sMemberSignInNotificationRecipientIDs",
    "iMemberSignInRequestsPerIP",
    "iRememberDeviceDays",
];

const BUCKETS = [
    "portal-signin.address",
    "portal-signin.ip",
    "portal-signin.person",
    "portal-signin.office-notice",
    "portal-signin.throttle-audit",
    "portal-device.reuse-notice",
];

const checked = (sql) => (result) => {
    expect(result.error, sql).to.be.null;
    return result.rows;
};

/** A spec's own SQL; cypress/db-access.json must list the spec. */
export const db = (sql, params = []) => cy.dbQuery(sql, params).then(checked(sql));

const fixtureDb = (sql, params = []) => cy.dbQuery(sql, params, { fixture: "cypress/support/member-sign-in.js" }).then(checked(sql));

/** Sets one setting through the admin API, keeping the browser's session. */
export const setConfig = (name, value) => inOwnCookieJar(() => cy.setSystemConfig(name, String(value)));

/** Saves the sign-in settings, then turns member sign-in on with the given rule. */
export const useMemberSignIn = (saved, overrides = {}) => {
    SETTINGS.forEach((name) => {
        cy.getSystemConfig(name).then((value) => {
            saved[name] = value;
        });
    });
    const settings = {
        bMemberSignIn: "1",
        sMemberSignInFamilyRoles: "1,2",
        sMemberSignInClassifications: "1,2",
        iMemberSignInMinAge: "13",
        sMemberSignInNotificationRecipientIDs: "",
        iMemberSignInRequestsPerIP: "1000",
        ...overrides,
    };
    Object.entries(settings).forEach(([name, value]) => setConfig(name, value));
};

export const restoreSettings = (saved) => {
    SETTINGS.forEach((name) => cy.restoreSystemConfig(name, saved[name]));
};

export const resetEmailSignIn = (personIds = []) => {
    BUCKETS.forEach((bucket) => cy.expireSignInThrottle(bucket));
    if (personIds.length > 0) {
        fixtureDb(`DELETE FROM person_signin_request_psr WHERE psr_per_ID IN (${personIds.map(() => "?").join(",")})`, personIds);
    }
    cy.task("mail:clear");
};

export const lastAuditId = () =>
    fixtureDb("SELECT COALESCE(MAX(psa_ID), 0) AS id FROM portal_signin_audit_psa").then((rows) => Number(rows[0].id));

export const auditSince = (afterId) =>
    fixtureDb("SELECT * FROM portal_signin_audit_psa WHERE psa_ID > ? ORDER BY psa_ID", [afterId]);

export const requestsFor = (personId) =>
    fixtureDb("SELECT * FROM person_signin_request_psr WHERE psr_per_ID = ? ORDER BY psr_ID", [personId]);

const csrfToken = (html) => {
    const match = html.match(/name="csrf_token" value="([^"]+)"/);
    expect(match, "CSRF token on the page").to.not.eq(null);
    return match[1];
};

/** Posts the email form the way the page does, in the current cookie jar. */
export const askForEmail = (email) =>
    cy.request("/portal/login").then(({ body }) =>
        cy.request({ method: "POST", url: "/portal/login", form: true, body: { csrf_token: csrfToken(body), email } }),
    );

/** Posts a code from whatever page the current cookie jar can open; `fields` adds e.g. `{ rememberDevice: "1" }`. */
export const postCode = (code, fields = {}, headers = {}) =>
    cy.request("/portal/login").then(({ body }) =>
        cy.request({
            method: "POST",
            url: "/portal/login/code",
            form: true,
            headers,
            body: { csrf_token: csrfToken(body), code, ...fields },
        }),
    );

export const expectAnswerScreen = (response) => {
    expect(response.status).to.eq(200);
    expect(response.redirects.some((url) => url.includes("/portal/login/code")), "answered with the code page").to.eq(true);
    expect(response.body).to.include(ANSWER);
};

export const mailTo = (address) =>
    cy.task("mail:list", { limit: 200 }).then(({ ok, body }) => {
        expect(ok, "Mailpit is reachable").to.eq(true);
        const wanted = address.toLowerCase();
        return (body?.messages || []).filter((message) =>
            (message.To || []).some((to) => String(to.Address).toLowerCase() === wanted),
        );
    });

const MAIL_WAIT_MS = 10000;
const MAIL_POLL_MS = 200;

/** Sign-in mail goes out after the answer page: waits until `count` messages to the address have arrived. */
export const waitForMail = (address, count = 1, waited = 0) =>
    mailTo(address).then((messages) => {
        if (messages.length >= count || waited >= MAIL_WAIT_MS) {
            return messages;
        }
        return cy.wait(MAIL_POLL_MS, { log: false }).then(() => waitForMail(address, count, waited + MAIL_POLL_MS));
    });

/** The six-digit code, read from the large code block so the church's language does not matter. */
export const codeInEmail = (html) => html.match(/font-size: 32px[^>]*>\s*(\d{6})\s*</);

const readSignInEmail = (id) =>
    cy.task("mail:get", { id }).then(({ body }) => {
        const text = `${body.Text || ""}`;
        const html = `${body.HTML || ""}`;
        const code = codeInEmail(html);
        const link = `${html} ${text}`.match(/\/portal\/login\/confirm\/([0-9a-f]{64})/);
        return { code: code?.[1] ?? null, link: link?.[0] ?? null, token: link?.[1] ?? "", text, html };
    });

/** Whether the token belongs to the address's newest sign-in request, which cancelled every earlier one. */
const isNewestRequest = (address, token) =>
    fixtureDb(
        "SELECT psr_TokenHash = SHA2(?, 256) AS newest FROM person_signin_request_psr WHERE LOWER(psr_Email) = LOWER(?) ORDER BY psr_ID DESC LIMIT 1",
        [token, address],
    ).then((rows) => rows.length === 0 || Number(rows[0].newest) === 1);

const newestRequestEmail = (address, messages) => {
    if (messages.length === 0) {
        return cy.wrap(null, { log: false });
    }
    return readSignInEmail(messages[0].ID).then((email) =>
        isNewestRequest(address, email.token).then((newest) => (newest ? email : newestRequestEmail(address, messages.slice(1)))),
    );
};

/**
 * The code and link in the email for the address's newest sign-in request.
 * Cypress repeats a request whose connection dropped, so the email of the
 * request it replaced can arrive too, and that code no longer works.
 */
export const signInEmail = (address, waited = 0) =>
    waitForMail(address).then((messages) => {
        expect(messages, `sign-in email to ${address}`).to.not.be.empty;
        return newestRequestEmail(address, messages).then((email) => {
            if (email === null && waited < MAIL_WAIT_MS) {
                return cy.wait(MAIL_POLL_MS, { log: false }).then(() => signInEmail(address, waited + MAIL_POLL_MS));
            }
            expect(email, `email for the newest sign-in request to ${address}`).to.not.eq(null);
            expect(email.code, "code in the email").to.not.eq(null);
            expect(email.link, "link in the email").to.not.eq(null);
            const { code, link, text, html } = email;
            return { code, link, text, html };
        });
    });
