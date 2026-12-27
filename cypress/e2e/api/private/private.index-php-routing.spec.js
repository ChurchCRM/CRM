/// <reference types="cypress" />

/**
 * index.php front-controller — HTTP status/redirect contract
 *
 * Covers the dispatch logic in src/index.php: the removed legacy filename
 * shims (UserEditor.php / SettingsUser.php, migrated to Admin MVC in #9173),
 * the /index.php -> /people/dashboard redirect, and the 404 flow for paths that
 * don't resolve to a real .php file under the doc root (bare 404 for
 * js/css-looking paths, the in-app 404 for a signed-in user; a signed-out
 * visitor gets the standalone errors/not-found.php page).
 */
describe("API Private - index.php Routing", () => {
    beforeEach(() => {
        cy.setupStandardApiSession();
    });

    it("redirects /index.php to the v2 dashboard", () => {
        cy.request({ url: "/index.php", followRedirect: false, failOnStatusCode: false })
            .then((response) => {
                expect(response.status).to.equal(302);
                expect(response.headers.location).to.include("/people/dashboard");
            });
    });

    it("answers a removed shim, an unknown path or route, and a missing asset with 404", () => {
        const notFound = (url) => cy.request({ url, followRedirect: false, failOnStatusCode: false });
        ["/UserEditor.php?PersonID=1", "/SettingsUser.php", "/v2/this-route-was-never-real"].forEach((url) => {
            notFound(url).then((response) => {
                expect(response.status, url).to.equal(404);
                expect(response.body, url).to.include("Page Not Found");
            });
        });
        notFound("/this-page-was-never-real.php").then((response) => {
            expect(response.status).to.equal(404);
            expect(response.body).to.include("navbar-brand");
            expect(response.body).to.not.include("standalone-page");
        });
        notFound("/skin/v2/this-chunk-does-not-exist.js").then((response) => {
            expect(response.status).to.equal(404);
            expect(response.body).to.not.include("Page Not Found");
        });
    });
});
