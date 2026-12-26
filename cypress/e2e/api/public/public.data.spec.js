/// <reference types="cypress" />

describe("API Public Data", () => {
    it("Countries", () => {
        cy.request({
            method: "GET",
            url: "/api/public/data/countries",
        }).then((resp) => {
            const result = JSON.parse(JSON.stringify(resp.body));
            expect(resp.status).to.eq(200);
            expect(result.length).be.greaterThan(250);
        });
    });

    it("US States", () => {
        cy.request({
            method: "GET",
            url: "/api/public/data/countries/us/states",
        }).then((resp) => {
            const result = JSON.parse(JSON.stringify(resp.body));
            expect(resp.status).to.eq(200);
            expect(result["AL"]).to.eq("Alabama");
            expect(result["WA"]).to.eq("Washington");
        });
    });

    it("States Canada", () => {
        cy.request({
            method: "GET",
            url: "/api/public/data/countries/ca/states",
        }).then((resp) => {
            const result = JSON.parse(JSON.stringify(resp.body));
            expect(resp.status).to.eq(200);
            expect(result["BC"]).to.eq("British Columbia");
        });
    });

    // --- Regression guard: route must accept uppercase codes (frontend lowercases, but
    //     the regex [A-Za-z]{2} should also allow uppercase for robustness) ---
    it("US States uppercase country code returns 200", () => {
        cy.request({
            method: "GET",
            url: "/api/public/data/countries/US/states",
        }).then((resp) => {
            const result = JSON.parse(JSON.stringify(resp.body));
            expect(resp.status).to.eq(200);
            expect(result["AL"]).to.eq("Alabama");
        });
    });

    it("Canada States uppercase country code returns 200", () => {
        cy.request({
            method: "GET",
            url: "/api/public/data/countries/CA/states",
        }).then((resp) => {
            const result = JSON.parse(JSON.stringify(resp.body));
            expect(resp.status).to.eq(200);
            expect(result["BC"]).to.eq("British Columbia");
        });
    });

    // --- Valid ISO code with no states file returns 200 with empty object ---
    // XK (Kosovo) is in the Countries list but has no locale/states/xk.json file.
    it("Valid country code with no states file returns 200 empty object", () => {
        cy.request({
            method: "GET",
            url: "/api/public/data/countries/xk/states",
        }).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.deep.equal({});
        });
    });

    it("Valid country code uppercase with no states file returns 200 empty object", () => {
        cy.request({
            method: "GET",
            url: "/api/public/data/countries/XK/states",
        }).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.deep.equal({});
        });
    });

    // --- Path traversal and invalid inputs must all 404 ---
    it("rejects a path traversal and malformed country codes with 404", () => {
        [
            "/api/public/data/countries/../locale/messages/states",
            "/api/public/data/countries/u/states",
            "/api/public/data/countries/usa/states",
            "/api/public/data/countries/u1/states",
            "/api/public/data/countries/u./states",
        ].forEach((url) => {
            cy.request({ method: "GET", url, failOnStatusCode: false }).its("status").should("eq", 404);
        });
    });
});
