import { makeAdmin, setOwner } from "../../../support/owner-fixtures";
import { totp } from "../../../support/totp";

describe("Owner account security emails", () => {
    const personId = 24;
    const email = "clyde.prescott@example.com";
    const oldPassword = "ChurchAccountOriginal!14684";
    const newPassword = "DifferentCredentials!14684";
    const subject = "ChurchCRM Owner Account Security Alert";
    let previousIds;

    const messages = () => cy.task("mail:list").then(({ ok, body }) => {
        expect(ok).to.equal(true);
        return body.messages;
    });

    const newMail = () => messages().then((mail) => mail.filter(({ ID }) => !previousIds.includes(ID)));
    const markMailbox = () => messages().then((mail) => { previousIds = mail.map(({ ID }) => ID); });

    const expectAlert = (message, ...secrets) => newMail().then((mail) => {
        expect(mail).to.have.length(1);
        expect(mail[0].Subject).to.equal(subject);
        expect(mail[0].To.map(({ Address }) => Address)).to.deep.equal([email]);
        cy.task("mail:get", { id: mail[0].ID }).then(({ ok, body }) => {
            expect(ok).to.equal(true);
            expect(body.Text).to.include(message);
            for (const secret of secrets) {
                expect(body.Text).not.to.include(secret);
                expect(body.HTML).not.to.include(secret);
            }
        });
    });

    const submitForm = (url, fields) => cy.request(url).then(({ body }) => {
        const formPage = new DOMParser().parseFromString(body, "text/html");
        const csrfToken = formPage.querySelector('input[name="csrf_token"]')?.value;
        expect(csrfToken, "form CSRF token").to.be.a("string").and.not.be.empty;
        return cy.request({ method: "POST", url, form: true, followRedirect: false, log: false,
            body: { ...fields, csrf_token: csrfToken },
        });
    });

    const login = () => {
        cy.clearCookies();
        cy.request("/session/begin");
        cy.request({ method: "POST", url: "/session/begin", form: true, followRedirect: false, log: false,
            body: { User: email, Password: oldPassword },
        }).its("status").should("eq", 302);
    };

    const changePassword = () => submitForm("/account/password", {
        OldPassword: oldPassword, NewPassword1: newPassword, NewPassword2: newPassword,
    }).its("body").should("include", "Password Change Successful");

    const twoFactor = (action, body = {}) => cy.request("POST", `/api/user/current/${action}`, body);
    const enroll = (secret) => cy.then(() => totp(secret))
        .then((enrollmentCode) => twoFactor("test2FAEnrollmentCode", { enrollmentCode }))
        .its("body.IsEnrollmentCodeValid").should("eq", true);

    beforeEach(() => {
        cy.adminRequestLogin();
        submitForm(`/admin/system/users/new?personId=${personId}`, { PersonID: personId, UserName: email })
            .its("headers.location").should("match", /\/admin\/system\/users$/);
        submitForm(`/admin/system/user/${personId}/changePassword`, { NewPassword1: oldPassword, NewPassword2: oldPassword })
            .its("body").should("include", "Password Change Successful");
        markMailbox();
    });

    afterEach(() => {
        setOwner(0);
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${personId}/`, null, [200, 404]);
    });

    it("emails the Owner after a password change", () => {
        setOwner(personId);
        login();
        changePassword();
        expectAlert("Your ChurchCRM password has been changed.", oldPassword, newPassword);
    });

    it("sends the Owner one email when they reset their own password by email", () => {
        makeAdmin(personId);
        setOwner(personId);
        login();
        cy.request("POST", `/admin/api/user/${personId}/password/reset`).its("status").should("eq", 200);
        newMail().then((mail) => {
            expect(mail).to.have.length(1);
            expect(mail[0].Subject).not.to.equal(subject);
            expect(mail[0].To.map(({ Address }) => Address)).to.deep.equal([email]);
        });
    });

    it("emails the Owner after a reset link is used", () => {
        setOwner(personId);
        cy.clearCookies();
        cy.request("POST", "/api/public/user/password-reset", { userName: email });
        newMail().then((mail) => {
            expect(mail).to.have.length(1);
            expect(mail[0].Subject).not.to.equal(subject);
            return cy.task("mail:get", { id: mail[0].ID });
        }).then(({ ok, body }) => {
            expect(ok).to.equal(true);
            const resetToken = body.HTML.match(/forgot-password\/set\/([a-f0-9]{64})/)?.[1];
            expect(resetToken, "password reset token").to.be.a("string");
            markMailbox();
            submitForm(`/session/forgot-password/set/${resetToken}`, { password: newPassword, passwordConfirmation: newPassword })
                .its("body").should("include", "Password Reset Successful");
            expectAlert("Your ChurchCRM password has been changed.", oldPassword, newPassword, resetToken);
        });
    });

    it("emails the Owner when 2FA is turned on, reset, or turned off", () => {
        let firstSecret;
        let replacementSecret;
        setOwner(personId);
        login();
        twoFactor("refresh2fasecret").then(({ body }) => { firstSecret = body.TwoFASecret; });
        twoFactor("test2FAEnrollmentCode", { enrollmentCode: "invalid" }).its("body.IsEnrollmentCodeValid").should("eq", false);
        newMail().should("be.empty");
        cy.then(() => enroll(firstSecret));
        cy.then(() => expectAlert("Two-factor authentication was turned on", firstSecret));
        markMailbox();

        twoFactor("refresh2fasecret").then(({ body }) => { replacementSecret = body.TwoFASecret; });
        newMail().should("be.empty");
        cy.then(() => enroll(replacementSecret));
        cy.then(() => expectAlert("Two-factor authentication was reset", firstSecret, replacementSecret));
        markMailbox();

        twoFactor("remove2fasecret");
        cy.then(() => expectAlert("Two-factor authentication was turned off", firstSecret, replacementSecret));
        markMailbox();
        twoFactor("remove2fasecret");
        newMail().should("be.empty");
    });

    it("sends no new email when another account changes its password and 2FA", () => {
        setOwner(1);
        login();
        changePassword();
        twoFactor("refresh2fasecret").then(({ body }) => enroll(body.TwoFASecret));
        twoFactor("remove2fasecret");
        newMail().should("be.empty");
    });
});
