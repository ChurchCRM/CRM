/// <reference types="cypress" />

// GET /api/public/health is the readiness signal for the Docker healthcheck. It answers
// before the app bootstraps, so it never starts a session or upgrades the database.
describe("Public health check (#13472)", () => {
    it("answers ok without signing in, a session or a version", () => {
        cy.request("/api/public/health").then((response) => {
            expect(response.status).to.eq(200);
            expect(response.body).to.deep.eq({ status: "ok" });
            expect(response.headers["content-type"]).to.include("application/json");
            expect(response.headers["cache-control"]).to.include("no-store");
            expect(response.headers).not.to.have.property("set-cookie");
            expect(response.headers).not.to.have.property("x-crm-version");
        });
    });

    it("answers HEAD the same way", () => {
        cy.request({ method: "HEAD", url: "/api/public/health" }).its("status").should("eq", 200);
    });

    it("is read-only: it does not accept a POST", () => {
        cy.request({ method: "POST", url: "/api/public/health", body: {}, failOnStatusCode: false })
            .its("status")
            .should("be.oneOf", [404, 405]);
    });

    it("does not treat a longer path as the health check", () => {
        cy.request({ url: "/api/public/healthz", failOnStatusCode: false }).its("status").should("eq", 404);
    });
});
