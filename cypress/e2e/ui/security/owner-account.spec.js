/// <reference types="cypress" />

// Person 1 (Church Admin) is the Owner; person 913 is a second administrator.
describe("Owner account", () => {
    const ADMIN_ID = 1;
    const SECOND_ADMIN_ID = 913;

    it("names the Owner on the admin dashboard", () => {
        cy.setupAdminSession();
        cy.visit("/admin/");
        cy.get("[data-cy=owner-card]").should("contain", "Church Admin");
        cy.get("[data-cy=owner-last-login]").should("not.be.empty");
    });

    it("shows the Owner badge and no delete or 2FA reset on the Owner's page", () => {
        cy.setupPersonaSession("admin-finance-disabled");
        cy.visit(`/admin/system/users/${ADMIN_ID}`);
        cy.get("[data-cy=owner-badge]").should("exist");
        cy.get(".js-delete-user").should("not.exist");
        cy.get(".js-disable-2fa").should("not.exist");
        cy.get("[data-cy=transfer-ownership]").should("not.exist");
    });

    it("requires the administrator's password to change the Owner password", () => {
        cy.setupPersonaSession("admin-finance-disabled");
        cy.visit(`/admin/system/user/${ADMIN_ID}/changePassword`);
        cy.get("#NewPassword1").type("a-brand-new-Owner-pass-1");
        cy.get("#NewPassword2").type("a-brand-new-Owner-pass-1");
        cy.get("input[name=Submit]").click();
        cy.get("#CurrentPasswordError").should("contain", "Enter your current password");
    });

    it("refuses a transfer from an account that is not the Owner", () => {
        cy.setupPersonaSession("admin-finance-disabled");
        cy.visit(`/admin/system/users/${ADMIN_ID}/transfer-ownership`);
        cy.location("pathname").should("not.contain", "transfer-ownership");
    });

    it("transfers ownership with re-authentication and back again", () => {
        cy.setupAdminSession();
        cy.visit(`/admin/system/users/${SECOND_ADMIN_ID}`);
        cy.get("[data-cy=transfer-ownership]").click();

        cy.get("#CurrentPassword").type("not-my-password");
        cy.get("[data-cy=transfer-ownership-submit]").click();
        cy.get("[data-cy=transfer-ownership-error]").should("contain", "Enter your current password");

        cy.readEnv("admin.password").then((password) => {
            cy.get("#CurrentPassword").type(password, { log: false });
        });
        cy.get("[data-cy=transfer-ownership-submit]").click();
        cy.get("[data-cy=owner-badge]").should("exist");

        // The previous Owner can no longer transfer, and the new Owner hands it back.
        cy.visit(`/admin/system/users/${SECOND_ADMIN_ID}/transfer-ownership`);
        cy.location("pathname").should("not.contain", "transfer-ownership");

        cy.setupPersonaSession("admin-finance-disabled");
        cy.visit(`/admin/system/users/${ADMIN_ID}`);
        cy.get("[data-cy=transfer-ownership]").click();
        cy.readEnv("adminnofinance.password").then((password) => {
            cy.get("#CurrentPassword").type(password, { log: false });
        });
        cy.get("[data-cy=transfer-ownership-submit]").click();
        cy.get("[data-cy=owner-badge]").should("exist");
    });
});
