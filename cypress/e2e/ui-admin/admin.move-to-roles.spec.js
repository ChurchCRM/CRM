/// <reference types="cypress" />

import { editorAccess, saveEditorRoles, setLegacySwitches } from "../../support/user-access";

const NOPERM = 901;
const PAGE = "/admin/system/access/migrate";

describe("Move old permissions to roles", () => {
    const reset = () => saveEditorRoles(NOPERM, [], []);

    beforeEach(() => {
        reset();
        setLegacySwitches(NOPERM, { notes: true, finance: true });
        cy.setupAdminSession({ forceLogin: true });
    });
    after(reset);

    it("tells an administrator, and moves the chosen person after a confirmation", () => {
        cy.visit("/admin/system/access");
        cy.get("#notificationCenterMenu").click();
        cy.get('[data-notification-id="legacy-permissions"]').should("contain", "old permissions").contains("a", "Move to roles").click();
        cy.location("pathname").should("include", PAGE);

        cy.get('#moveToRolesForm input[name="users[]"]:checked').should("not.exist");
        cy.get(`tr[data-user="${NOPERM}"]`).within(() => {
            cy.get('[data-cy="old-permissions"]').should("contain", "Notes").and("contain", "Finance");
            cy.get('[data-cy="suggested-roles"]').should("contain", "Pastor").and("contain", "Finance Manager");
            cy.get('[data-cy="gains"]').should("contain", "Add people");
            cy.get('[data-cy="losses"]').should("not.exist");
            cy.get('input[type="checkbox"]').check();
        });
        cy.get("#moveToRoles").click();
        cy.get(".bootbox").should("contain", "Alice Noperm").find(".btn-secondary").click();
        editorAccess(NOPERM).its("legacy").should("have.members", ["finance", "notes"]);

        cy.get("#moveToRoles").click();
        cy.get(".bootbox .btn-warning").click();
        cy.get('[data-cy="moved"]').should("contain", "1 person moved to roles.");
        cy.get(`tr[data-user="${NOPERM}"]`).should("not.exist");
        editorAccess(NOPERM).should((access) => {
            expect(access.roles).to.have.members(["pastor", "finance-manager"]);
            expect(access.legacy).to.deep.equal([]);
        });
    });

    it("opens for one person from the user editor, and refuses an empty choice", () => {
        cy.visit(`/admin/system/users/${NOPERM}/edit`);
        cy.get('[data-cy="move-to-roles"]').click();
        cy.get("#moveToRolesForm tbody tr").should("have.length", 1);
        cy.get("#moveToRoles").click();
        cy.get(".alert-danger").should("contain", "Choose at least one person.");
        cy.request({ method: "POST", url: PAGE, failOnStatusCode: false }).its("status").should("eq", 403);
    });
});
