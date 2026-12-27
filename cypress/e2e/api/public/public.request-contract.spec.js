/// <reference types="cypress" />

// public.server-headers.spec.js
{
describe("Public server headers (#13489)", () => {
    it("does not tell visitors which PHP version runs the site", () => {
        cy.request("/session/begin").then((response) => {
            expect(response.status).to.eq(200);
            expect(response.headers).not.to.have.property("x-powered-by");
        });
    });
});
}

// public.direct-view-request.spec.js
{
describe('Direct requests to MVC view files', () => {
  [
    '/admin/views/dashboard.php',
    '/finance/views/dashboard.php',
    '/v2/templates/root/dashboard.php',
    '/admin/views/dashboard.php/extra',
    '/finance/views/dashboard.php/extra',
    '/v2/templates/root/dashboard.php/extra',
    '/admin/views/partials/member-portal-members.php',
    '/people/views/partials/portal-signin-card.php',
    '/people/views/sign-in-email.php',
    '/people/views/partials/email-attention-toolbar.php',
    '/portal/routes/login.php',
  ].forEach((path) => {
    it(`returns 403 for ${path}`, () => {
      cy.request({ url: path, followRedirect: false, failOnStatusCode: false })
        .its('status')
        .should('eq', 403);
    });
  });
});

describe('Direct requests to core plugin PHP files', () => {
  [
    '/plugins/core/mailchimp/src/MailChimpPlugin.php',
    '/plugins/core/gravatar/src/GravatarPlugin.php',
    '/plugins/core/mailchimp/src/MailChimpPlugin.php/extra',
  ].forEach((path) => {
    it(`returns 403 for ${path}`, () => {
      cy.request({ url: path, followRedirect: false, failOnStatusCode: false })
        .its('status')
        .should('eq', 403);
    });
  });
});
}

// public.csp-report.spec.js
{
describe("API Public CSP Report", () => {
    beforeEach(() => cy.expireSignInThrottle("csp-report.ip"));

    it("should accept an oversized or non-array body without error", () => {
        cy.request({
            method: "POST",
            url: "/api/public/csp-report",
            headers: { "content-type": "application/json" },
            body: JSON.stringify("x".repeat(20000)),
        }).its("status").should("eq", 204);
    });

    it("should accept CSP violation report with 204 status", () => {
        const cspReport = {
            "csp-report": {
                "document-uri": "http://example.com/page.html",
                "referrer": "",
                "violated-directive": "script-src 'self'",
                "effective-directive": "script-src",
                "original-policy": "default-src 'self'; script-src 'self'",
                "disposition": "report",
                "blocked-uri": "http://evil.example.com/malicious.js",
                "line-number": 1,
                "column-number": 1,
                "source-file": "http://example.com/page.html",
                "status-code": 200,
                "script-sample": ""
            }
        };

        cy.request({
            method: "POST",
            url: "/api/public/csp-report",
            body: cspReport
        }).then((resp) => {
            expect(resp.status).to.eq(204);
            // 204 responses have no body content
        });
    });

    it("should accept CSP report with minimal data", () => {
        const minimalReport = {
            "csp-report": {
                "violated-directive": "img-src 'self'",
                "blocked-uri": "http://untrusted.com/image.png"
            }
        };

        cy.request({
            method: "POST",
            url: "/api/public/csp-report",
            body: minimalReport
        }).then((resp) => {
            expect(resp.status).to.eq(204);
        });
    });

    it("should handle empty report object", () => {
        cy.request({
            method: "POST",
            url: "/api/public/csp-report",
            body: {},
            failOnStatusCode: false
        }).then((resp) => {
            expect(resp.status).to.eq(204);
        });
    });

    it("should refuse reports past 60 per address until the window ends", () => {
        const report = { "csp-report": { "violated-directive": "img-src 'self'" } };
        const post = () => cy.request({ method: "POST", url: "/api/public/csp-report", body: report, failOnStatusCode: false });

        Cypress._.times(60, () => post().its("status").should("eq", 204));
        post().then((resp) => {
            expect(resp.status).to.eq(429);
            expect(Number(resp.headers["retry-after"])).to.be.within(1, 300);
        });

        cy.expireSignInThrottle("csp-report.ip");
        post().its("status").should("eq", 204);
    });
});
}

// public.php-error-page.spec.js
{
describe('API Public PHP Error Page', () => {
  /**
   * Test the PHP version error page
   * This tests direct access to php-error.php without authentication
   * to ensure the page displays correctly with proper messaging
   */

  it('should load the PHP error page with clear messaging', () => {
    // Direct file access using cy.request to bypass routing middleware
    // The error page should be directly accessible and return 503 Service Unavailable (hard error)
    cy.request({
      method: 'GET',
      url: '/errors/php-error.php',
      failOnStatusCode: false
    }).then((response) => {
      // Page should return 503 Service Unavailable (hard blocking error)
      expect(response.status).to.equal(503);
      expect(response.body).to.include('PHP Version Not Supported');
    });
  });

  it('should display current PHP version and requirements', () => {
    // Simulate triggering the error page by checking index.php redirect
    cy.request({
      method: 'GET',
      url: '/errors/php-error.php',
      failOnStatusCode: false
    }).then((response) => {
      // Check for dynamic version requirement text (reads from composer.json)
      expect(response.body).to.match(/PHP \d+\.\d+ or later/);
      expect(response.body).to.include('Current PHP version:');
      expect(response.body).to.include('Required PHP version:');
      expect(response.body).to.include('Ask your web host to switch this site to PHP');
    });
  });

  it('should state the PHP version required by composer.json', () => {
    cy.readFile('src/composer.json').then((composer) => {
      const required = composer.config.platform.php;
      cy.request({ method: 'GET', url: '/errors/php-error.php', failOnStatusCode: false }).then((response) => {
        expect(response.body).to.include(`PHP ${required} or later`);
      });
    });
  });
});
}
