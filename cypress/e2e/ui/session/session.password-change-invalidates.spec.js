/// <reference types="cypress" />

const NEW_PASSWORD = "Wh0lly-Different-Pw!";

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

describe("A password change ends the account's other sessions", () => {
    it("rejects the older session and keeps the one that changed the password", () => {
        cy.readEnv("standard.username").then((username) =>
            cy.readEnv("standard.password").then((password) => {
                signIn(username, password).then((sessionA) => {
                    signIn(username, password);
                    changePassword(password, NEW_PASSWORD);

                    cy.visit("/account/password");
                    cy.url().should("contain", "/account/password");
                    cy.expectStaffSignedIn();

                    // Put the fixture password back from the session that is still valid.
                    changePassword(NEW_PASSWORD, password);

                    cy.clearCookies();
                    sessionA.forEach(({ name, value, path, domain, httpOnly, secure, sameSite }) =>
                        cy.setCookie(name, value, { path, domain, httpOnly, secure, sameSite }),
                    );
                    cy.visit("/account/password");
                    cy.url().should("contain", "/session/begin");
                });
            }),
        );
    });
});
