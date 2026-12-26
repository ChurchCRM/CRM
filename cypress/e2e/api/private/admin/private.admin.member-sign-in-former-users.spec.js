/// <reference types="cypress" />

/**
 * Member sign-in (#10879): the offer to email the people whose self-service
 * account the 7.8.3 upgrade removed (docs/design/member-sign-in.md §12).
 *
 * Seed people under the rule used here (roles 1-3, classifications 1-2, age 13):
 * 34 Alvin and 57 Jon have their own email; 6 Constance and 7 Marion share one,
 * and 2 Mathew has none, so those three cannot be emailed. 92 Bruce has an
 * email but no removed account. The upgrade's notes are a support fixture.
 */

import { clearAccountRemovals, recordAccountRemovals } from "../../../../support/member-sign-in-fixtures";

const SETTINGS_URL = "/admin/api/member-portal/sign-in";
const OFFER_URL = "/admin/api/member-portal/former-users-email";
const RULE = { sMemberSignInFamilyRoles: [1, 2, 3], sMemberSignInClassifications: [1, 2], iMemberSignInMinAge: 13 };
const RULE_KEYS = Object.keys(RULE);
const FORMER = [34, 57, 6, 7, 2];
const REACHABLE = [34, 57];
const SUBJECT = "How to sign in to the Member Portal now";

const offer = () => cy.makePrivateAdminAPICall("GET", OFFER_URL, null, 200).its("body");
const send = (status = 200) => cy.makePrivateAdminAPICall("POST", `${OFFER_URL}/send`, {}, status);
const setMemberSignIn = (on) => cy.makePrivateAdminAPICall("POST", SETTINGS_URL, { bMemberSignIn: on }, 200);
const setClosed = (value) => cy.makePrivateAdminAPICall("POST", "admin/api/system/config/bMemberSignInFormerUsersEmailClosed", { value }, 200);
const audit = (personId) =>
    cy
        .makePrivateAdminAPICall("GET", `/admin/api/member-portal/audit?${new URLSearchParams({ event: "former_user_told", personId }).toString()}`, null, 200)
        .its("body.rows");
const recipients = () =>
    cy
        .request(`${Cypress.mailpitUrl()}/api/v1/search?query=${encodeURIComponent(`subject:"${SUBJECT}"`)}&limit=200`)
        .its("body.messages")
        .then((messages) => messages.flatMap((message) => message.To.map((to) => to.Address.toLowerCase())));
const emailOf = (personId) => cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).its("body.Email");

describe("Offer to tell former self-service users how to sign in", () => {
    const saved = {};
    let savedMemberSignIn;
    let savedClosed;

    before(() => {
        cy.request(`${Cypress.mailpitUrl()}/api/v1/search?query=${encodeURIComponent(`subject:"${SUBJECT}"`)}&limit=200`)
            .its("body.messages")
            .then((messages) => messages.length > 0 && cy.request({ method: "DELETE", url: `${Cypress.mailpitUrl()}/api/v1/messages`, body: { IDs: messages.map((message) => message.ID) } }));
        cy.getSystemConfig("bMemberSignIn").then((value) => {
            savedMemberSignIn = value;
        });
        cy.getSystemConfig("bMemberSignInFormerUsersEmailClosed").then((value) => {
            savedClosed = value;
        });
        cy.makePrivateAdminAPICall("GET", SETTINGS_URL, null, 200).then(({ body }) => {
            RULE_KEYS.forEach((key) => {
                saved[key] = body.values[key];
            });
        });
        cy.makePrivateAdminAPICall("POST", SETTINGS_URL, RULE, 200);
    });

    beforeEach(() => {
        clearAccountRemovals(FORMER);
        recordAccountRemovals(FORMER);
        setClosed("0");
        setMemberSignIn(false);
    });

    after(() => {
        clearAccountRemovals(FORMER);
        cy.restoreSystemConfig("bMemberSignInFormerUsersEmailClosed", savedClosed);
        cy.makePrivateAdminAPICall("POST", SETTINGS_URL, { ...saved, bMemberSignIn: savedMemberSignIn === "1" }, 200);
    });

    it("offers nothing and sends nothing while member sign-in is off", () => {
        offer().then((body) => expect(body.offered).to.eq(false));
        send(409);
        recipients().then((sent) => REACHABLE.forEach((id) => emailOf(id).then((email) => expect(sent).not.to.include(email.toLowerCase()))));
    });

    it("offers the email with the count and a preview when member sign-in is turned on, and sends nothing yet", () => {
        cy.makePrivateAdminAPICall("POST", SETTINGS_URL, { bMemberSignIn: true }, 200).its("body.formerUsers").then((former) => {
            expect(former.offered).to.eq(true);
            expect(former.pending).to.eq(REACHABLE.length);
            expect(former.subject).to.include(SUBJECT);
            expect(former.body).to.include("no longer work");
            expect(former.body).to.include("email address");
        });
        recipients().then((sent) => REACHABLE.forEach((id) => emailOf(id).then((email) => expect(sent).not.to.include(email.toLowerCase()))));
    });

    it("emails only the former users the member rule lets in with a usable email, once each", () => {
        setMemberSignIn(true);
        send().its("body").then((body) => {
            expect(body.sent).to.eq(REACHABLE.length);
            expect(body.failed).to.eq(0);
        });
        recipients().then((sent) => {
            REACHABLE.forEach((id) => emailOf(id).then((email) => expect(sent).to.include(email.toLowerCase())));
            [6, 7, 2, 92].forEach((id) => emailOf(id).then((email) => email && expect(sent).not.to.include(email.toLowerCase())));
        });
        REACHABLE.forEach((id) => audit(id).then((rows) => expect(rows).to.have.length(1)));
        offer().then((body) => expect(body.offered).to.eq(false));
        send(409);

        setClosed("0");
        send().its("body.sent").should("eq", 0);
        REACHABLE.forEach((id) => audit(id).then((rows) => expect(rows).to.have.length(1)));
    });

    it("lists the former users who cannot be emailed, before and after sending", () => {
        setMemberSignIn(true);
        const names = () => offer().its("unreachable").then((people) => people.map((person) => person.id).sort((a, b) => a - b));
        names().should("deep.equal", [2, 6, 7]);
        send();
        names().should("deep.equal", [2, 6, 7]);
    });

    it("sends nothing when the offer is declined, and keeps the list", () => {
        setMemberSignIn(true);
        cy.makePrivateAdminAPICall("POST", `${OFFER_URL}/close`, {}, 200);
        offer().then((body) => {
            expect(body.offered).to.eq(false);
            expect(body.unreachable).to.have.length(3);
        });
        send(409);
    });
});
