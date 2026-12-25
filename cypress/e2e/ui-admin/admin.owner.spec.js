/// <reference types="cypress" />

import { setOwner } from "../../support/owner-fixtures";

// Admin (1) and cory.coreadmin (917) are administrators; the seed has no Owner.
const ADMIN = 1;
const CORY = 917;
const clearOwner = () => setOwner(0);

describe("Owner", () => {
    beforeEach(clearOwner);
    after(clearOwner);

    it("makes an administrator the Owner from the user editor, then grays out their roles", () => {
        cy.setupAdminSession({ forceLogin: true });
        cy.visit("/admin/system/users");
        cy.get('[data-cy="owner-card"]').should("contain", "No Owner yet");
        cy.get("#notificationCenterMenu").click();
        cy.get('[data-notification-id="choose-owner"]').should("be.visible");

        cy.visit("/admin/system/users/901/edit");
        cy.get("#makeOwner").should("not.exist");
        cy.visit(`/admin/system/users/${ADMIN}/edit`);
        cy.get("#makeOwner").click();
        cy.get(".bootbox .btn-warning").click();
        cy.get('[data-cy="owner-card"]').should("contain", "Church Admin");
        cy.get('[data-notification-id="choose-owner"]').should("not.exist");

        cy.visit(`/admin/system/users/${ADMIN}/edit`);
        cy.get('[data-cy="is-owner"]').should("be.visible");
        cy.get('[data-cy="role-card"] input[type="checkbox"]').should("be.disabled").and("be.checked");
        cy.get('[data-role="legacy-administrator"], [data-cy="legacy-reason"]').should("not.exist");
        cy.get("#SaveButton").click();
        cy.get(".alert-danger").should("not.exist");
        cy.visit("/admin/system/users");
        cy.get('[data-cy="owner-badge"]').should("have.length", 1).closest("td").find(".badge").should("have.length", 1);
    });

    it("protects the Owner's login from other administrators, and hands over with a password", () => {
        setOwner(ADMIN);
        cy.setupPersonaSession("core-administrator");
        cy.visit("/admin/system/users");
        cy.get('[data-cy="choose-owner"]').should("not.exist");
        cy.visit(`/admin/system/user/${ADMIN}/changePassword`);
        cy.location("pathname").should("include", `/admin/system/users/${ADMIN}`);
        cy.request({ method: "DELETE", url: `/admin/api/user/${ADMIN}/`, failOnStatusCode: false }).its("status").should("eq", 403);
        cy.request({ method: "POST", url: `/admin/api/user/${ADMIN}/disableTwoFactor`, failOnStatusCode: false }).its("status").should("eq", 403);

        cy.setupAdminSession({ forceLogin: true });
        cy.visit("/admin/system/owner");
        cy.get(`#chooseOwnerForm input[name="owner"][value="${CORY}"]`).check();
        cy.get("#ownerPassword").type("not-the-password");
        cy.get("#saveOwner").click();
        cy.get(".alert-danger").should("contain", "That is not your password.");
        cy.get(`#chooseOwnerForm input[value="${CORY}"]`).should("be.checked");
        cy.request({ method: "POST", url: `/admin/api/user/${ADMIN}/login/reset`, failOnStatusCode: false });
    });
});
