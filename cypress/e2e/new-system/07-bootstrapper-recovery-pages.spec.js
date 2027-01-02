/// <reference types="cypress" />

/**
 * Recovery pages for a live database the app cannot use (#13267).
 * Runs on the installed stack the earlier specs leave behind; every break is undone after each test.
 */
describe("07 - Database access and unfinished install pages", () => {
    const secrets = ["database-new-system", "changeme", "SQLSTATE", "Access denied", "'churchcrm'@"];

    const reportLink = (html) => {
        const href = html.match(/href="(https:\/\/github\.com\/ChurchCRM\/CRM\/issues\/new[^"]*)"/);
        expect(href, "report link").to.not.equal(null);
        return decodeURIComponent(href[1].replace(/&amp;/g, "&"));
    };

    const expectNoSecrets = (html) => {
        for (const secret of secrets) {
            expect(html, `page hides ${secret}`).to.not.include(secret);
            expect(reportLink(html), `report link hides ${secret}`).to.not.include(secret);
        }
    };

    afterEach(() => {
        cy.task("appDb:restoreAccess");
        cy.task("appDb:restoreVersionRows");
    });

    it("tells visitors the database user is not allowed to use the database, without naming it", () => {
        cy.task("appDb:revokeAccess");

        cy.request({ url: "/session/begin", failOnStatusCode: false }).then((response) => {
            expect(response.status).to.eq(500);
            expect(response.body).to.include("Database Connection Failed");
            expect(response.body).to.include("that user is not allowed to use this database");
            expect(response.body).to.include("database-setup-troubleshooting");
            expectNoSecrets(response.body);
            expect(reportLink(response.body)).to.include("Database Connection Failed");
        });

        cy.task("appDb:restoreAccess");
        cy.request({ url: "/session/begin", failOnStatusCode: false }).its("status").should("eq", 200);
        cy.visit("/session/begin");
        cy.get("input[name=User]").should("be.visible");
    });

    it("shows installation in progress for tables without a version row, and resumes once the row returns", () => {
        cy.task("appDb:removeVersionRows");

        cy.request({ url: "/session/begin", failOnStatusCode: false }).then((response) => {
            expect(response.status).to.eq(503);
            expect(response.headers["retry-after"]).to.eq("5");
            expect(response.body).to.include("Installation in progress");
            expect(response.body).to.include("This takes a moment. This page will continue on its own.");
            expect(response.body).to.include('http-equiv="refresh"');
            expect(response.body).to.include('id="refresh-page"');
            for (const secret of secrets) {
                expect(response.body, `page hides ${secret}`).to.not.include(secret);
            }
        });

        cy.task("appDb:restoreVersionRows");
        cy.request({ url: "/session/begin", failOnStatusCode: false }).its("status").should("eq", 200);
        cy.visit("/session/begin");
        cy.get("input[name=User]").should("be.visible");
    });
});
