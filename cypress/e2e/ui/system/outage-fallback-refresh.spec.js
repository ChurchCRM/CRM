/// <reference types="cypress" />

/**
 * Outage fallback refresh - closest reachable browser contract.
 *
 * Bootstrapper::systemFailure() only emits the minimal fallback page when
 * renderErrorPage() itself throws during a refreshing outage (install or
 * restore in progress). Cypress cannot trigger that without breaking the
 * error template or the database state for the rest of the suite, so this
 * spec does not fake that response. Instead it pins the other half of the
 * refresh contract that is reachable in a healthy install: standalone
 * error pages for non-refreshing failures must not emit a meta refresh,
 * so the refresh added for outage fallbacks cannot leak onto pages that
 * should stay put. The refreshing fallback markup itself is covered by
 * BootstrapperTest::testSystemFailureFallbackRefreshesWhenRequested().
 */
describe("Outage fallback refresh", () => {
    const nonRefreshingErrorPages = [
        { url: "/errors/not-found.php?path=old-page.php", status: 404 },
        { url: "/errors/config-error.php", status: 503 },
        { url: "/errors/php-error.php", status: 503 },
    ];

    nonRefreshingErrorPages.forEach(({ url, status }) => {
        it(`${url} does not auto-refresh`, () => {
            cy.request({ url, failOnStatusCode: false }).then((response) => {
                expect(response.status).to.equal(status);
                expect(response.body).to.not.match(/http-equiv=["']refresh["']/i);
            });
        });
    });

    it("renders no meta refresh tag in the browser for a non-refreshing error page", () => {
        cy.visit("/errors/not-found.php?path=old-page.php", { failOnStatusCode: false });
        cy.get('meta[http-equiv="refresh"]').should("not.exist");
    });
});
