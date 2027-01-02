describe("Password changed notifications for non-Owner accounts (#2238)", () => {
    const personId = 24;
    const email = "clyde.prescott@example.com";
    const oldPassword = "ChurchAccountOriginal!2238";
    const newPassword = "DifferentCredentials!2238";
    const subject = "Your ChurchCRM password has been changed";
    let previousIds;

    const messages = () => cy.task("mail:list").then(({ ok, body }) => {
        expect(ok).to.equal(true);
        return body.messages;
    });

    const newMail = () => messages().then((mail) => mail.filter(({ ID }) => !previousIds.includes(ID)));
    const markMailbox = () => messages().then((mail) => { previousIds = mail.map(({ ID }) => ID); });

    const expectPasswordChangedEmail = (...secrets) => newMail().then((mail) => {
        expect(mail).to.have.length(1);
        expect(mail[0].Subject).to.equal(subject);
        expect(mail[0].To.map(({ Address }) => Address)).to.deep.equal([email]);
        cy.task("mail:get", { id: mail[0].ID }).then(({ ok, body }) => {
            expect(ok).to.equal(true);
            expect(body.Text).to.include("Your ChurchCRM password has been changed.");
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

    beforeEach(() => {
        cy.adminRequestLogin();
        submitForm(`/admin/system/users/new?personId=${personId}`, { PersonID: personId, UserName: email })
            .its("headers.location").should("match", /\/admin\/system\/users$/);
        submitForm(`/admin/system/user/${personId}/changePassword`, { NewPassword1: oldPassword, NewPassword2: oldPassword })
            .its("body").should("include", "Password Change Successful");
        markMailbox();
    });

    afterEach(() => {
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${personId}/`, null, [200, 404]);
    });

    it("emails a non-Owner after a self-service password change", () => {
        login();
        submitForm("/account/password", {
            OldPassword: oldPassword, NewPassword1: newPassword, NewPassword2: newPassword,
        }).its("body").should("include", "Password Change Successful");
        expectPasswordChangedEmail(oldPassword, newPassword);
    });

    it("emails a non-Owner after a reset link is used", () => {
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
            expectPasswordChangedEmail(oldPassword, newPassword, resetToken);
        });
    });

    it("emails a non-Owner after an admin sets their password", () => {
        submitForm(`/admin/system/user/${personId}/changePassword`, { NewPassword1: newPassword, NewPassword2: newPassword })
            .its("body").should("include", "Password Change Successful");
        expectPasswordChangedEmail(oldPassword, newPassword);
    });
});
