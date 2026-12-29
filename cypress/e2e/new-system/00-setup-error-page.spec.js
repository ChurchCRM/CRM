/// <reference types="cypress" />

/**
 * Setup human error page and missing-vendor fallback (#13142)
 *
 * Runs against the throwaway setup copy (isolatedSetup:* tasks in
 * cypress/configs/new-system.config.ts) so it also runs on an installed stack.
 */
describe("00 - Setup error page and missing vendor page", () => {
    let root = "";

    const setupPath = (path = "") => `/${root}/setup/${path}`;

    before(() => {
        cy.task("isolatedSetup:create").then((dir) => {
            root = dir;
        });
    });

    after(() => {
        cy.task("isolatedSetup:remove");
    });

    it("renders a human HTML error page for a mistyped setup URL", () => {
        cy.visit(setupPath("does-not-exist"), { failOnStatusCode: false });
        cy.get("h1.setup-title").should("have.text", "Page Not Found");
        cy.contains("Back to Setup")
            .should("have.attr", "href")
            .and("include", setupPath());
        cy.get("body").should("contain.text", "does-not-exist");
        cy.get("body").should("not.contain.text", '"request"');
    });

    it("still returns JSON for setup errors when JSON is requested", () => {
        cy.request({
            url: setupPath("does-not-exist"),
            headers: { Accept: "application/json" },
            failOnStatusCode: false,
        }).then((resp) => {
            expect(resp.status).to.eq(404);
            expect(resp.headers["content-type"]).to.include("application/json");
            expect(resp.body).to.have.property("error");
            expect(resp.body).to.have.property("request");
        });
    });

    afterEach(() => {
        cy.task("isolatedSetup:vendor", "restored");
    });

    it("renders a friendly incomplete-upload page through both entry points when vendor is missing", () => {
        cy.task("isolatedSetup:vendor", "missing");

        for (const entry of [`/${root}/index.php`, setupPath()]) {
            cy.request({
                url: entry,
                headers: { Accept: "text/html" },
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status, entry).to.eq(503);
                expect(resp.headers["content-type"], entry).to.include("text/html");
            });

            cy.visit(entry, { failOnStatusCode: false });
            cy.get("h1").should("have.text", "Incomplete Upload");
            cy.get("body").should("contain.text", "vendor folder");
            cy.get("body").should("contain.text", "Upload the complete ChurchCRM release package again");
        }
    });

    it("returns a 503 JSON payload through both entry points when vendor is missing and JSON is requested", () => {
        cy.task("isolatedSetup:vendor", "missing");

        for (const entry of [`/${root}/index.php`, setupPath()]) {
            cy.request({
                url: entry,
                headers: { Accept: "application/json" },
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status, entry).to.eq(503);
                expect(resp.headers["content-type"], entry).to.include("application/json");
                expect(resp.body, entry).to.include({ code: 503 });
                expect(resp.body.error, entry).to.include("vendor folder");
            });
        }
    });
});
