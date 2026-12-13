/// <reference types="cypress" />

const CACHE = "src/Include/cache/releases.ser";

function inApp(shell) {
    return cy.exec(`if [ "$GITHUB_ACTIONS" = "true" ]; then
        docker compose -f docker/docker-compose.yaml -f docker/docker-compose.parallel.yaml exec -T -w /home/ChurchCRM "webserver-$DEPLOYMENT" sh -c '${shell}'
    else
        sh -c '${shell}'
    fi`);
}

function seedRelease() {
    const php = "require \"src/vendor/autoload.php\"; file_put_contents(\"" + CACHE
        + "\", serialize([new ChurchCRM\\dto\\ChurchCRMRelease([\"name\" => \"99.0.0\"])]));";
    return inApp(`[ -f ${CACHE} ] && cp ${CACHE} ${CACHE}.bak; php -r '${php}'`);
}

function restoreReleases() {
    return inApp(`if [ -f ${CACHE}.bak ]; then mv ${CACHE}.bak ${CACHE}; else rm -f ${CACHE}; fi`);
}

function expectClick(target, selector) {
    cy.intercept("POST", "**/api/update-notice/click", { body: { success: true } }).as("noticeClick");
    cy.visit("/v2/dashboard");
    cy.get("#upgradeMenu").click();
    cy.get(selector).invoke("removeAttr", "target").invoke("attr", "href", "#");
    cy.get(selector).click();
    cy.wait("@noticeClick").its("request.body").should("deep.equal", { target });
}

describe("Header update notice telemetry", () => {
    before(seedRelease);
    after(restoreReleases);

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
        cy.visit("/v2/dashboard");
        cy.get("#upgradeMenu").click();
        cy.get('[data-update-notice-target="upgrade"]').should("not.exist");
        expectClick("release_notes", '[data-update-notice-target="release_notes"]');
    });
});

describe("Update notice click API", () => {
    before(seedRelease);
    after(restoreReleases);

    it("accepts a known target and rejects an unknown one", () => {
        cy.makePrivateAdminAPICall("POST", "/api/update-notice/click", { target: "release_notes" }, 200);
        cy.makePrivateAdminAPICall("POST", "/api/update-notice/click", { target: "elsewhere" }, 400);
    });

    it("accepts the click from a non-admin user", () => {
        cy.makePrivateUserAPICall("POST", "/api/update-notice/click", { target: "release_notes" }, 200);
    });
});
