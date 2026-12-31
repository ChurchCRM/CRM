/// <reference types="cypress" />

import { PERSONAS } from "../../support/personas-data";

// email-only-staff (user 915): isolated from other specs' API keys.
const { username, password } = PERSONAS["email-only-staff"].login;
const TARGET_USER_ID = 915;

describe("Admin inspects API key last-used time and revokes a key", () => {
    let userKey;

    beforeEach(() => {
        cy.request({ method: "POST", url: "/api/public/user/login", body: { userName: username, password }, withCredentials: false }).then(({ body }) => {
            userKey = body.apiKey;
        });
        cy.setupPersonaSession("church-admin");
    });

    it("shows last-used time to admins and revokes the key without changing the user password", () => {
        cy.request({ method: "GET", url: `/api/person/${TARGET_USER_ID}`, headers: { "x-api-key": userKey }, withCredentials: false })
            .its("status")
            .should("eq", 200);

        cy.visit(`/admin/system/users/${TARGET_USER_ID}`);
        cy.get('[data-cy="user-status"]').within(() => {
            cy.contains("dt", "API key").next("dd").should("contain", userKey.slice(0, 8));
            cy.contains("dt", "API key last used").next("dd").should("not.have.text", "Never");
        });

        cy.get('[data-cy="user-admin-actions"] .js-revoke-api-key').click();
        cy.get(".bootbox .btn-danger").click();

        cy.get('[data-cy="user-status"]', { timeout: 20000 }).within(() => {
            cy.contains("dt", "API key").next("dd").should("have.text", "None");
        });

        cy.request({ method: "GET", url: `/api/person/${TARGET_USER_ID}`, headers: { "x-api-key": userKey }, failOnStatusCode: false, withCredentials: false })
            .its("status")
            .should("eq", 401);

        cy.request({ method: "POST", url: "/api/public/user/login", body: { userName: username, password }, withCredentials: false })
            .its("status")
            .should("eq", 200);
    });
});
