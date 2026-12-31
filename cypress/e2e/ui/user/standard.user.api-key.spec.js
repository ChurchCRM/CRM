/// <reference types="cypress" />

import { inOwnCookieJar } from "../../../support/cookie-jar";
import { PERSONAS } from "../../../support/personas-data";

// email-only-staff (user 915): no config depends on its key, and issuing one rotates it.
const { username, password } = PERSONAS["email-only-staff"].login;

const statusWithKey = (key) =>
    cy
        .request({ method: "GET", url: "/api/person/915", headers: { "x-api-key": key }, failOnStatusCode: false, withCredentials: false })
        .its("status");

const openApiTab = () => {
    cy.visit("/account");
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

    it("can regenerate with an optional expiry date, see last-used time, and revoke without changing password", () => {
        openApiTab();
        cy.get("#apiKeyExpiresAt").clear().type("2099-12-31");
        cy.get("#regenApiKey").click();
        cy.get("#apiKey", { timeout: 20000 })
            .should(($input) => expect($input.val()).not.to.match(/…$/))
            .invoke("val")
            .then((expiringKey) => {
                cy.get("#apiKeyExpiryStatus").should("not.contain", "Never");
                inOwnCookieJar(() => statusWithKey(expiringKey).should("eq", 200));

                openApiTab();
                cy.get("#apiKeyLastUsed").should("not.have.text", "Never");

                cy.get("#revokeApiKey").click();
                cy.get(".bootbox .btn-danger").click();
                cy.get("#apiKey", { timeout: 20000 }).should("have.value", "No API key");
                cy.get("#revokeApiKey").should("be.disabled");

                inOwnCookieJar(() => statusWithKey(expiringKey).should("eq", 401));
                cy.request({ method: "POST", url: "/api/public/user/login", body: { userName: username, password }, withCredentials: false })
                    .its("status")
                    .should("eq", 200);
            });
    });
});
