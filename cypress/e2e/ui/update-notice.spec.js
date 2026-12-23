/// <reference types="cypress" />

// Seed a newer release through the shared fixture: it backs up the real release
// caches, writes a 99.0.1 release, and restores the caches afterwards.
const releaseFixture = (mode) => cy.shell(`php cypress/support/release-summary-fixture.php ${mode}`);

function expectClick(target, selector) {
    cy.intercept("POST", "**/api/update-notice/click", { body: { success: true } }).as("noticeClick");
    cy.visit("/people/dashboard");
    cy.get("#upgradeMenu").click();
    cy.get(selector).invoke("removeAttr", "target").invoke("attr", "href", "#");
    cy.get(selector).click();
    cy.wait("@noticeClick").its("request.body").should("deep.equal", { target });
}

describe("Header update notice telemetry", () => {
    before(() => releaseFixture("plain"));
    after(() => releaseFixture("restore"));

    it("reports the upgrade click from an admin", () => {
        cy.setupAdminSession();
        expectClick("upgrade", '[data-update-notice-target="upgrade"]');
    });

    it("reports the release notes click from an admin", () => {
        cy.setupAdminSession();
        expectClick("release_notes", '[data-update-notice-target="release_notes"]');
    });

    it("offers a standard user only the release notes and reports that click", () => {
        cy.setupStandardSession();
        cy.visit("/people/dashboard");
        cy.get("#upgradeMenu").click();
        cy.get('[data-update-notice-target="upgrade"]').should("not.exist");
        expectClick("release_notes", '[data-update-notice-target="release_notes"]');
    });
});

describe("Update notice click API", () => {
    before(() => releaseFixture("plain"));
    after(() => releaseFixture("restore"));

    it("accepts a known target and rejects an unknown one", () => {
        cy.makePrivateAdminAPICall("POST", "/api/update-notice/click", { target: "release_notes" }, 200);
        cy.makePrivateAdminAPICall("POST", "/api/update-notice/click", { target: "elsewhere" }, 400);
    });

    it("accepts the click from a non-admin user", () => {
        cy.makePrivateUserAPICall("POST", "/api/update-notice/click", { target: "release_notes" }, 200);
    });
});
