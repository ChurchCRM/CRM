/// <reference types="cypress" />

describe("Content-Security-Policy header", () => {
    afterEach(() => {
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bEnforceCSP", { value: "1" }, 200);
    });

    it("is enforced on the login page", () => {
        cy.request("/session/begin").then((response) => {
            const csp = response.headers["content-security-policy"];
            expect(csp, "enforcing CSP header").to.be.a("string");
            expect(response.headers).not.to.have.property("content-security-policy-report-only");
            expect(csp).to.match(/script-src [^;]*'nonce-/);
        });
    });

    it("drops to report-only when bEnforceCSP is off", () => {
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bEnforceCSP", { value: "0" }, 200);
        cy.request("/session/begin").then((response) => {
            expect(response.headers).not.to.have.property("content-security-policy");
            expect(response.headers["content-security-policy-report-only"]).to.match(/script-src [^;]*'nonce-/);
        });
    });

    it("is sent on Slim's own 404 page", () => {
        cy.request({ url: "/external/verify", failOnStatusCode: false }).then((response) => {
            expect(response.status).to.eq(404);
            expect(response.headers["content-security-policy"], "CSP on the 404 page").to.match(/frame-ancestors 'self'/);
            expect(response.headers["x-frame-options"]).to.eq("SAMEORIGIN");
        });
    });

    describe("plugin-added origins", () => {
        const origin = "https://www.googletagmanager.com";
        const togglePlugin = (action) => {
            cy.setupAdminSession();
            cy.request({ method: "POST", url: `/plugins/api/plugins/google-analytics/${action}`, failOnStatusCode: false }).its("status").should("be.oneOf", [200, 400]);
        };

        afterEach(() => togglePlugin("disable"));

        it("adds the origin only while the plugin is enabled", () => {
            togglePlugin("disable");
            cy.request("/session/begin").its("headers.content-security-policy").should("not.contain", origin);
            togglePlugin("enable");
            cy.request("/session/begin").its("headers.content-security-policy").should("match", new RegExp(`script-src [^;]*${origin}`));
        });
    });
});
