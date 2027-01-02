/// <reference types="cypress" />

// The shared login helper dismisses notices, so sign in through the form.
const login = (role) => {
    cy.readEnv(`${role}.username`).then((username) => {
        cy.readEnv(`${role}.password`).then((password) => {
            cy.visit("/session/begin");
            cy.get("input[name=User]").type(username);
            cy.get("input[name=Password]").type(password + "{enter}");
            cy.expectStaffSignedIn();
        });
    });
};

// CSRF tokens are session-wide (CSRFUtils), so any token rendered on a page
// in this session validates against the v2 CSRF middleware. The admin users
// table always renders one; the dashboard and header only render one inside
// conditional notices.
const csrfFrom = (html) => {
    const match = html.match(/data-csrf-token="([^"]+)"/);
    expect(match, "CSRF token on the page").to.not.eq(null);
    return match[1];
};

const releaseFixture = (mode) => cy.shell(`php cypress/support/release-summary-fixture.php ${mode}`);
const updateNotice = '[data-notification-id="system-update-available"]';

// The releases page is server-rendered from the same preview payload the
// admin wizard uses, newest first. Assert the page matches the payload
// exactly: in CI the upgrade path is empty (up-to-date state); on a
// behind-version install every release block, its notes and its changelog
// link are rendered.
const expectReleasesPageToMatchPreview = (preview) => {
    const expectedVersions = [...(preview.upgradePath ?? [])].map((release) => release.version).reverse();
    cy.visit("/system/releases");
    cy.get("#releases-page").should("be.visible");
    cy.contains(`Installed version: ${preview.installedVersion}`);
    if (expectedVersions.length === 0) {
        cy.get("#releases-up-to-date").should("be.visible");
        cy.get("#releases-list .version-notes-block").should("have.length", 0);
        return;
    }
    cy.get("#releases-list .version-notes-block")
        .should("have.length", expectedVersions.length)
        .then(($releases) => {
            expect([...$releases].map((node) => node.dataset.releaseVersion)).to.deep.equal(expectedVersions);
        });
    cy.get("#releases-list .version-notes-block").each(($release) => {
        cy.wrap($release).find(".release-notes").should("not.be.empty");
        cy.wrap($release).find("a").should("have.attr", "href").and("include", "changelog/");
    });
};

describe("System update notice for all staff", () => {
    it("renders the releases page for admins from the upgrade preview", () => {
        login("admin");
        cy.request("/admin/api/upgrade/preview").then(({ body }) => {
            expectReleasesPageToMatchPreview(body.data ?? body);
        });
    });

    it("lets staff read each newer release without upgrade controls", () => {
        login("admin");
        cy.request("/admin/api/upgrade/preview").then(({ body }) => {
            const preview = body.data ?? body;
            cy.visit("/session/end");
            login("standard");
            expectReleasesPageToMatchPreview(preview);
            cy.get('a[href$="/admin/system/upgrade"]').should("not.exist");
        });
    });

    it("dismisses the notice for only the current login session", () => {
        login("admin");
        // The route is CSRF-protected: a tokenless POST is rejected.
        cy.request({
            method: "POST",
            url: "/system/releases/dismiss-update-notice",
            body: {},
            failOnStatusCode: false,
        }).its("status").should("eq", 403);
        cy.request("/admin/system/users").then(({ body }) => {
            cy.request({
                method: "POST",
                url: "/system/releases/dismiss-update-notice",
                headers: { "X-CSRF-Token": csrfFrom(body) },
                body: {},
            }).its("status").should("eq", 204);
        });
        cy.visit("/people/dashboard");
        cy.get('[data-notification-id="system-update-available"]').should("not.exist");
        cy.reload();
        cy.get('[data-notification-id="system-update-available"]').should("not.exist");
    });
});

describe("An admin catching up on missed releases", () => {
    afterEach(() => releaseFixture("restore"));

    it("reads the release headlines and can open the upgrade page from the notice", () => {
        login("admin");
        releaseFixture("plain");
        cy.visit("/people/dashboard");
        cy.get("#notificationCenterMenu").click();
        cy.contains(updateNotice, "Version 99.0.1 is available").should("be.visible");
        cy.get(updateNotice).contains("Learn more").should("have.attr", "href").and("match", /\/admin\/system\/upgrade$/);

        releaseFixture("summary");
        cy.reload();
        cy.get("#notificationCenterMenu").click();
        cy.contains(updateNotice, "Releases behind: 2").should("be.visible");
        cy.get(updateNotice).contains("Read more").click();
        cy.get("#notificationDetailBody").should("be.visible").and("contain.text", "Missed releases include security fixes.")
            .and("contain.text", "99.0.1\n• Preview giving statements")
            .and("contain.text", "99.0.0\n• Safer staff sign-in");
        cy.get("#notificationDetailLink").should("be.visible").and("have.attr", "href").and("match", /\/admin\/system\/upgrade$/);
    });
});
