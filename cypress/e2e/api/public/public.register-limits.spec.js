/// <reference types="cypress" />

describe("API Public Registration limits", () => {
    const BUCKET = "public-register.ip";
    const LIMIT = 10;
    const MAX_PEOPLE = 20;
    const created = { persons: [], families: [] };
    const unique = (prefix) => `${prefix}${Date.now()}${Math.floor(Math.random() * 1000)}`;

    const member = (n) => ({ firstName: `Member${n}`, lastName: "Limits", gender: 1, role: 1, email: "" });
    const family = (name, people) => ({
        Name: name,
        Address1: "1 Limit St",
        City: "Testville",
        State: "TS",
        Country: "US",
        Zip: "12345",
        people,
    });
    const register = (path, body) =>
        cy.request({ method: "POST", url: `/api/public/register/${path}`, body, failOnStatusCode: false });
    const pendingFamilies = () =>
        cy
            .makePrivateAdminAPICall("GET", "/api/families/self-register", null, 200)
            .then((response) => response.body.families);

    // Every spec shares one client address, so leave the window empty for the rest of the run.
    beforeEach(() => cy.expireSignInThrottle(BUCKET));
    after(() => {
        cy.expireSignInThrottle(BUCKET);
        cy.cleanupPeople(created.persons);
        cy.cleanupFamilies(created.families);
    });

    it("rejects a family carrying more people than the cap and saves nothing", () => {
        const name = unique("TooBig");
        const people = Array.from({ length: MAX_PEOPLE + 1 }, (_, n) => member(n));

        register("family", family(name, people)).then((resp) => {
            expect(resp.status).to.eq(400);
            expect(resp.body.error).to.contain(String(MAX_PEOPLE));
        });
        pendingFamilies().then((families) => {
            expect(families.map((f) => f.Name)).not.to.include(name);
        });
        cy.makePrivateAdminAPICall("GET", "/api/persons/self-register", null, 200).then((response) => {
            expect(response.body.people.filter((p) => p.LastName === "Limits")).to.have.length(0);
        });
    });

    it("still registers a family at the cap and a single person, both pending review", () => {
        register("family", family(unique("AtCap"), Array.from({ length: MAX_PEOPLE }, (_, n) => member(n)))).then(
            (resp) => {
                expect(resp.status).to.eq(200);
                created.families.push(resp.body.Id);
                pendingFamilies().then((families) => {
                    const saved = families.find((f) => f.Id === resp.body.Id);
                    expect(saved.NeedsReview).to.eq(true);
                });
            },
        );
        register("person", { firstName: "Solo", lastName: unique("Limits"), gender: 2 }).then((resp) => {
            expect(resp.status).to.eq(200);
            created.persons.push(resp.body.Id);
            cy.makePrivateAdminAPICall("GET", "/api/persons/self-register", null, 200).then((response) => {
                const saved = response.body.people.find((p) => p.Id === resp.body.Id);
                expect(saved.NeedsReview).to.eq(true);
            });
        });
    });

    it("throttles repeated submissions from one address across both endpoints", () => {
        // Invalid requests still count, and they save nothing.
        Cypress._.times(LIMIT / 2, () => {
            register("family", family("", [member(0)])).its("status").should("eq", 400);
            register("person", { lastName: "NoFirstName", gender: 1 }).its("status").should("eq", 400);
        });

        const name = unique("Throttled");
        register("family", family(name, [member(0)])).then((resp) => {
            expect(resp.status).to.eq(429);
            expect(Number(resp.headers["retry-after"])).to.be.greaterThan(0);
            expect(resp.body.error).to.be.a("string").and.not.be.empty;
        });
        register("person", { firstName: "Late", lastName: name, gender: 1 }).its("status").should("eq", 429);
        pendingFamilies().then((families) => {
            expect(families.map((f) => f.Name)).not.to.include(name);
        });
    });
});
