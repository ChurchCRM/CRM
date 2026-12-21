/// <reference types="cypress" />

import { inOwnCookieJar } from "../../../support/cookie-jar";
import { PERSONAS } from "../../../support/personas-data";

// email-only-staff (user 915): no config depends on its key, and issuing one rotates it.
const { username, password } = PERSONAS["email-only-staff"].login;

const statusWithKey = (key) =>
    cy
        .request({ method: "GET", url: "/api/person/915", headers: { "x-api-key": key }, failOnStatusCode: false, withCredentials: false })
        .its("status");

// The first-walk tour opens over the page for a persona who has not finished it.
const openApiTab = () => {
    cy.visit("/account");
    cy.get("body").then(($body) => {
        const $panel = $body.find("#firstWalk");
        if ($panel.length && ($panel.hasClass("show") || $panel.hasClass("showing"))) {
            cy.get("#firstWalk .btn-close").click();
            cy.get("#firstWalk").should("not.have.class", "show").and("not.have.class", "showing");
        }
    });
    cy.get('#settingsNav a[href="#tab-api"]').click();
};

describe("Staff member views and regenerates their API key", () => {
    let issuedKey;

    before(() => {
        cy.request({ method: "POST", url: "/api/public/user/login", body: { userName: username, password }, withCredentials: false }).then(({ body }) => {
            issuedKey = body.apiKey;
        });
    });

    beforeEach(() => cy.setupPersonaSession("email-only-staff"));

    it("sees only the key prefix, never the full key", () => {
        openApiTab();
        cy.get("#apiKey").should("have.value", `${issuedKey.slice(0, 8)}…`);
        cy.document().then((doc) => expect(doc.documentElement.outerHTML).not.to.contain(issuedKey));
    });

    it("sees the full new key once after Regenerate, and it authenticates", () => {
        openApiTab();
        cy.get("#regenApiKey").click();
        cy.get("#apiKey", { timeout: 20000 })
            .should(($input) => expect($input.val()).not.to.match(/…$/))
            .invoke("val")
            .then((newKey) => {
                expect(newKey).not.to.eq(issuedKey);
                expect(newKey).to.have.length.greaterThan(8);
                inOwnCookieJar(() => {
                    statusWithKey(newKey).should("eq", 200);
                    statusWithKey(issuedKey).should("eq", 401);
                });

                openApiTab();
                cy.get("#apiKey").should("have.value", `${newKey.slice(0, 8)}…`);
                cy.document().then((doc) => expect(doc.documentElement.outerHTML).not.to.contain(newKey));
            });
    });
});
