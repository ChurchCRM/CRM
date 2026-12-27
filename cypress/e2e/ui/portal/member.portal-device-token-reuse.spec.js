/// <reference types="cypress" />

import {
    askForEmail,
    auditSince,
    lastAuditId,
    mailTo,
    postCode,
    resetEmailSignIn,
    restoreSettings,
    signInEmail,
    useMemberSignIn,
    waitForMail,
} from "../../../support/member-sign-in";
import { basePath } from "../../../support/urls";

/**
 * A remembered device whose replaced token is used again after its grace is
 * signed out for every holder of the cookie, and the member is emailed (#10878,
 * docs/design/member-sign-in.md §6.2, §11.2, §14).
 * Seed person 57, Jon Olson: head of household, Member, born 1981. Person 58,
 * Sandra Olson, is his spouse.
 */

const member = { personId: 57, firstName: "Jon", email: "jon.olson@example.com" };
const spouse = { personId: 58, email: "sandra.vasquez@example.com" };
const DEVICE_COOKIE = "CRM-portal-device";
const SUBJECT = "A device was signed out of your Member Portal";
const isSessionCookie = (cookie) => /^CRM-[0-9a-f]{32}$/.test(cookie.name);

const signInRemembered = () => {
    resetEmailSignIn([member.personId, spouse.personId]);
    cy.clearCookies();
    askForEmail(member.email);
    signInEmail(member.email).then(({ code }) => {
        cy.visit("/portal/login/code");
        cy.get("#portalRememberDevice").check();
        cy.get("#portalSignInCode").type(code);
        cy.get("#portalSignInCodeSubmit").click();
        cy.location("pathname").should("match", /\/portal\/$/);
    });
    return cy.getCookie(DEVICE_COOKIE).its("value");
};

/** A browser that holds only this device cookie, as after its session went idle or closed. */
const resumeWith = (token) => {
    cy.clearCookies();
    cy.setCookie(DEVICE_COOKIE, token, { path: `${basePath()}/portal`, httpOnly: true });
    return cy.request({ url: "/portal/", followRedirect: false });
};

/** Resumes with the token and returns the new one the response set. */
const rotate = (token) => resumeWith(token).then(() => cy.getCookie(DEVICE_COOKIE).its("value"));

const openPortal = () => cy.request({ url: "/portal/", followRedirect: false });

const expectSignedIn = (response) => {
    expect(response.status, "the portal opens").to.eq(200);
    expect(response.body).to.include(`Hello ${member.firstName}`);
};

const expectNewestDeviceRevoked = () =>
    cy.rememberedDevices(member.personId).then((devices) => {
        expect(devices.at(-1).pdv_RevokedAt, "the device is signed out").to.not.be.null;
    });

const expectSignedOut = (response) => {
    expect(response.status).to.eq(302);
    expect(response.redirectedToUrl).to.match(/\/portal\/login$/);
};

const useCookies = (cookies) => {
    cy.clearCookies();
    cookies.forEach((cookie) => cy.setCookie(cookie.name, cookie.value, { path: cookie.path, httpOnly: cookie.httpOnly }));
};

const events = (rows) => rows.map((row) => `${row.psa_Event}:${row.psa_Method ?? ""}:${row.psa_Reason ?? ""}`);

const noticeMails = () => mailTo(member.email).then((messages) => messages.filter((message) => String(message.Subject).includes(SUBJECT)));

const MAIL_WAIT_MS = 10000;
const waitForNotice = (waited = 0) =>
    noticeMails().then((messages) => {
        if (messages.length > 0 || waited >= MAIL_WAIT_MS) {
            return messages;
        }
        return cy.wait(200, { log: false }).then(() => waitForNotice(waited + 200));
    });

const noticeText = () =>
    waitForNotice().then((messages) => {
        expect(messages, "one email about the signed-out device").to.have.length(1);
        return cy.task("mail:get", { id: messages[0].ID }).then(({ body }) => `${body.Text || ""}`);
    });

const saveProfile = (body) =>
    cy.request("/portal/profile/edit").then(({ body: page }) =>
        cy.request({
            method: "POST",
            url: "/api/portal/me",
            headers: { "X-CSRF-Token": page.match(/name="csrf_token" value="([^"]+)"/)[1] },
            body,
        }),
    );

describe("Member Portal remembered device used twice", () => {
    const saved = {};

    before(() => {
        cy.task("mail:available").its("available").should("eq", true);
        useMemberSignIn(saved, { iRememberDeviceDays: "30" });
    });

    after(() => {
        resetEmailSignIn([member.personId]);
        cy.clearCookies();
        askForEmail(member.email);
        signInEmail(member.email).then(({ code }) => postCode(code));
        saveProfile({ language: "" });
        cy.makePrivateAdminAPICall("POST", `/admin/api/person/${member.personId}/sign-in/sign-out-everywhere`, {}, 200);
        restoreSettings(saved);
    });

    it("signs the device out when the copy replays a token the member already replaced, and emails the member once", () => {
        signInRemembered().then((t0) => {
            rotate(t0).then((t1) => {
                cy.endDeviceTokenGrace(member.personId);
                lastAuditId().then((startId) => {
                    resumeWith(t0).then(expectSignedOut);
                    cy.getCookie(DEVICE_COOKIE).should("be.null");
                    expectNewestDeviceRevoked();

                    resumeWith(t1).then(expectSignedOut);
                    cy.getCookie(DEVICE_COOKIE).should("be.null");

                    auditSince(startId).then((rows) => {
                        expect(events(rows)).to.deep.equal([
                            "device_token_reused:device:",
                            "device_removed::device_token_reused",
                            "refused:device:device_removed",
                        ]);
                        const reused = rows[0];
                        noticeText().then((text) => {
                            expect(text).to.include(`Dear ${member.firstName},`);
                            expect(text).to.include("because its saved sign-in was used twice");
                            expect(text).to.include(`The repeated sign-in came from IP address ${reused.psa_IP}.`);
                            expect(text).to.include("/portal/devices");
                            expect(text).to.not.include(t0);
                            expect(text).to.not.include(t1);
                        });
                    });

                    cy.replacedDeviceTokens(member.personId).then((tokens) => {
                        expect(tokens.length, "the replaced tokens are kept by hash").to.be.at.least(1);
                        expect(JSON.stringify(tokens)).to.not.include(t0);
                        expect(JSON.stringify(tokens)).to.not.include(t1);
                    });

                    resumeWith(t0).then(expectSignedOut);
                    noticeMails().should("have.length", 1);
                });
            });
        });
    });

    it("ends the session the copy started when the member's browser replays the token after the copy used it", () => {
        signInRemembered().then((t0) => {
            resumeWith(t0).then(expectSignedIn);
            cy.getCookies().then((copy) => {
                expect(copy.some(isSessionCookie), "the copy has a portal session").to.eq(true);
                cy.endDeviceTokenGrace(member.personId);
                resumeWith(t0).then(expectSignedOut);

                lastAuditId().then((startId) => {
                    useCookies(copy);
                    openPortal().then(expectSignedOut);
                    cy.getCookie(DEVICE_COOKIE).should("be.null");
                    auditSince(startId).then((rows) => {
                        expect(events(rows)).to.deep.equal(["session_ended:device:device_removed", "refused:device:device_removed"]);
                    });
                });
                waitForNotice().should("have.length", 1);
            });
        });
    });

    it("keeps the member's other sessions, which the device did not start", () => {
        resetEmailSignIn([member.personId]);
        cy.clearCookies();
        askForEmail(member.email);
        signInEmail(member.email).then(({ code }) => postCode(code));
        cy.getCookies().then((emailSession) => {
            signInRemembered().then((t0) => {
                rotate(t0);
                cy.endDeviceTokenGrace(member.personId);
                resumeWith(t0).then(expectSignedOut);

                useCookies(emailSession);
                openPortal().then(expectSignedIn);
            });
        });
    });

    it("signs the device out when a new sign-in here finds a token the device replaced long ago", () => {
        signInRemembered().then((t0) => {
            cy.getCookies().then((memberBrowser) => {
                rotate(t0);
                cy.endDeviceTokenGrace(member.personId);

                cy.clearCookies();
                askForEmail(spouse.email);
                signInEmail(spouse.email).then(({ link }) => {
                    lastAuditId().then((startId) => {
                        useCookies(memberBrowser.filter((cookie) => !isSessionCookie(cookie)));
                        cy.visit(link);
                        cy.get("#portalSignInConfirmSubmit").click();
                        cy.location("pathname").should("match", /\/portal\/$/);

                        expectNewestDeviceRevoked();
                        auditSince(startId).then((rows) => {
                            expect(events(rows)).to.include("device_token_reused:device:");
                            expect(events(rows)).to.include("device_removed::device_token_reused");
                            expect(events(rows)).to.not.include("device_removed::replaced");
                        });
                        waitForNotice().should("have.length", 1);
                    });
                });
            });
        });
    });

    it("writes the email in the member's portal language", () => {
        resetEmailSignIn([member.personId]);
        cy.clearCookies();
        askForEmail(member.email);
        signInEmail(member.email).then(({ code }) => postCode(code));
        saveProfile({ language: "fr_FR" }).its("body.profile.language").should("eq", "fr_FR");

        signInRemembered().then((t0) => {
            rotate(t0);
            cy.endDeviceTokenGrace(member.personId);
            cy.task("mail:clear");
            resumeWith(t0).then(expectSignedOut);
            waitForMail(member.email).then((messages) => {
                expect(messages, "the only email is the notice, whose subject is translated").to.have.length(1);
                cy.task("mail:get", { id: messages[0].ID }).then(({ body }) => {
                    expect(`${body.Text || ""}`).to.include("Connexion et appareils");
                    expect(`${body.Text || ""}`).to.include("Si cela ne fonctionne pas");
                });
            });
        });
    });
});
