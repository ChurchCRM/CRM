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
    // The click carries the version rendered in this tab (the fixture seeds 99.0.1),
    // so attribution survives a release-cache change between render and click.
    cy.wait("@noticeClick").its("request.body").should("deep.equal", { target, version: "99.0.1" });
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

    it("accepts upgrade only from an administrator and release notes from both roles", () => {
        cy.makePrivateAdminAPICall("POST", "/api/update-notice/click", { target: "upgrade", version: "99.0.1" }, 200);
        cy.makePrivateUserAPICall("POST", "/api/update-notice/click", { target: "upgrade", version: "99.0.1" }, 403);
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/update-notice/click",
            { target: "release_notes", version: "99.0.1" },
            200,
        );
        cy.makePrivateUserAPICall(
            "POST",
            "/api/update-notice/click",
            { target: "release_notes", version: "99.0.1" },
            200,
        );
    });

    it("accepts the rendered version when the release cache has moved on and rejects a malformed one", () => {
        // The cache holds 99.0.1; a tab rendered earlier reports its own version.
        cy.makePrivateAdminAPICall("POST", "/api/update-notice/click", { target: "upgrade", version: "98.0.0" }, 200);
        cy.makePrivateUserAPICall(
            "POST",
            "/api/update-notice/click",
            { target: "release_notes", version: "98.0.0" },
            200,
        );
        cy.makePrivateAdminAPICall("POST", "/api/update-notice/click", { target: "upgrade", version: "latest" }, 400);
        cy.makePrivateAdminAPICall("POST", "/api/update-notice/click", { target: "upgrade", version: 99 }, 400);
        cy.makePrivateAdminAPICall("POST", "/api/update-notice/click", { target: "upgrade", version: "98.0.0\n" }, 400);
        cy.makePrivateAdminAPICall("POST", "/api/update-notice/click", { target: "upgrade", version: null }, 400);
    });
});

// The shared login helper dismisses notices, so sign in through the form.
const formLogin = (role) => {
    cy.readEnv(`${role}.username`).then((username) => {
        cy.readEnv(`${role}.password`).then((password) => {
            cy.clearCookies();
            cy.visit("/session/begin");
            cy.get("input[name=User]").type(username);
            cy.get("input[name=Password]").type(password + "{enter}", { log: false });
            cy.expectStaffSignedIn();
        });
    });
};

const csrfFrom = (html) => {
    const match = html.match(/data-csrf-token="([^"]+)"/);
    expect(match, "CSRF token on the page").to.not.eq(null);
    return match[1];
};

describe("Shared update notice and header icon", () => {
    before(() => releaseFixture("plain"));
    after(() => releaseFixture("restore"));

    it("shows staff the notice and release link, without the upgrade link", () => {
        formLogin("standard");
        cy.visit("/people/dashboard");
        cy.get("#upgradeMenu").should("be.visible");
        cy.get("#notificationCenterMenu").click();
        cy.contains('[data-notification-id="system-update-available"]', "Version 99.0.1 is available").should("be.visible");
        cy.get('[data-notification-id="system-update-available"] a')
            .should("have.attr", "href")
            .and("match", /\/system\/releases$/);
        cy.get('a[href$="/admin/system/upgrade"]').should("not.exist");
    });

    it("keeps staff dismissal local to the session", () => {
        formLogin("standard");
        cy.visit("/people/dashboard").then(() => {
            cy.document().then((doc) => {
                cy.request({
                    method: "POST",
                    url: "/system/releases/dismiss-update-notice",
                    headers: { "X-CSRF-Token": csrfFrom(doc.documentElement.outerHTML) },
                    body: {},
                }).its("status").should("eq", 204);
            });
        });
        cy.reload();
        cy.get('[data-notification-id="system-update-available"]').should("not.exist");

        // A fresh session sees the notice again: dismissal was not persisted.
        formLogin("standard");
        cy.visit("/people/dashboard");
        cy.get("#notificationCenterMenu").click();
        cy.contains('[data-notification-id="system-update-available"]', "Version 99.0.1 is available").should("be.visible");
    });

    it("clears the notice and header icon when the cached release is the installed version", () => {
        releaseFixture("current");
        formLogin("standard");
        cy.visit("/people/dashboard");
        cy.get('[data-notification-id="system-update-available"]').should("not.exist");
        cy.get("#systemUpdateMenuItem").should("have.class", "d-none");
        cy.get("#upgradeMenu").should("not.be.visible");

        formLogin("admin");
        cy.visit("/people/dashboard");
        cy.get('[data-notification-id="system-update-available"]').should("not.exist");
        cy.get("#systemUpdateMenuItem").should("have.class", "d-none");
    });
});
