/// <reference types="cypress" />

// Issue #13509: the member-facing surfaces render with the page-view telemetry
// include wired in, alongside the legacy header pages that always had it. The
// capture itself is server-side (and silenced on test installs), so these specs
// assert the instrumented pages render cleanly; the include wiring is asserted
// in tests/tooling/telemetry-page-views.test.js.
describe("Page-view telemetry surfaces render", () => {
    it("renders the member portal sign-in page", () => {
        cy.clearCookies();
        cy.request({ url: `/portal/`, failOnStatusCode: false }).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.body).to.contain("Sign in");
        });
    });

    it("renders a kiosk page for a deviceless visit", () => {
        cy.clearCookies();
        cy.request({ url: `/kiosk/`, failOnStatusCode: false }).then((response) => {
            // Closed registration window answers 401 with the registration-closed
            // page; an open window registers the device and answers 200.
            expect(response.status).to.be.oneOf([200, 401]);
            expect(response.body).to.satisfy((body) =>
                body.includes("Kiosk Registration Disabled") || body.includes("ChurchCRM - Kiosk"));
        });
    });
});
