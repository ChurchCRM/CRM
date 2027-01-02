/// <reference types="cypress" />

import { saveEditorRoles } from "../../../../support/user-access";

const LOGIN = 901; // noperm.user: no switches and no roles in the seed
const EMAIL_ROUTES = ["/api/people/emails", "/api/cart/emails"];

describe("API Email role: granting and revoking changes access to the email routes", () => {
    afterEach(() => {
        saveEditorRoles(LOGIN, []);
    });

    it("a login without the Email role is refused", () => {
        saveEditorRoles(LOGIN, []);
        EMAIL_ROUTES.forEach((route) => cy.makePrivateNoPermAPICall("GET", route, null, 403));
    });

    it("granting Email opens the routes and revoking it closes them again", () => {
        saveEditorRoles(LOGIN, ["email"]);
        EMAIL_ROUTES.forEach((route) => cy.makePrivateNoPermAPICall("GET", route, null, 200));

        saveEditorRoles(LOGIN, []);
        EMAIL_ROUTES.forEach((route) => cy.makePrivateNoPermAPICall("GET", route, null, 403));
    });
});
