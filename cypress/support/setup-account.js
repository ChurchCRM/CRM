// The first account a test install creates in the setup wizard. Later specs sign in
// with this username, so it stays the one they already use.
export const SETUP_ACCOUNT = {
    firstName: "Grace",
    lastName: "Owner",
    email: "grace.owner@example.org",
    username: "admin",
};

export function fillSetupAccount(password, account = SETUP_ACCOUNT) {
    cy.get("#OWNER_FIRST_NAME").clear().type(account.firstName);
    cy.get("#OWNER_LAST_NAME").clear().type(account.lastName);
    cy.get("#OWNER_EMAIL").clear().type(account.email);
    cy.get("#OWNER_USERNAME").clear().type(account.username);
    fillSetupPasswords(password);
}

export function fillSetupPasswords(password) {
    cy.get("#OWNER_PASSWORD").clear().type(password, { log: false });
    cy.get("#OWNER_PASSWORD_CONFIRM").clear().type(password, { log: false });
}
