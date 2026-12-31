/// <reference types="cypress" />

// public.register.spec.js
{
describe("API Public Registration", () => {
    // The families the tests register, so after() can remove them and their
    // members again (#9769) — a public registration is a real family+person
    // write and used to be left behind on every run.
    const registeredFamilyIds = [];

    after(() => {
        cy.cleanupFamilies(registeredFamilyIds);
    });

    const memberEmailsOf = (familyId) =>
        cy
            .makePrivateAdminAPICall("GET", "/api/families/self-register")
            .then((resp) => resp.body.families.find((f) => f.Id === familyId).MemberEmails);

    it("Should allow family registration without authentication", () => {
        const testFamily = {
            Name: "Cypress Test Family",
            Address1: "123 Test Street",
            Address2: "",
            City: "Testville",
            State: "TS",
            Country: "US",
            Zip: "12345",
            HomePhone: "(555) 123-4567",
            Email: "test@example.com",
            people: [
                {
                    firstName: "John",
                    lastName: "Tester",
                    gender: 1,
                    role: 1,
                    email: "john@example.com",
                    cellPhone: "(555) 987-6543",
                    homePhone: "",
                    workPhone: "",
                    birthday: "01/15/1980",
                    hideAge: false
                }
            ]
        };

        cy.request({
            method: "POST",
            url: "/api/public/register/family",
            body: testFamily,
        }).then((resp) => {
            expect(resp.status).to.eq(200);
            expect(resp.body).to.have.property('Id');
            registeredFamilyIds.push(resp.body.Id);
            expect(resp.body.Name).to.eq(testFamily.Name);
            expect(resp.body.Address1).to.eq(testFamily.Address1);
            expect(resp.body).to.not.have.property("Email");
            memberEmailsOf(resp.body.Id).should("deep.equal", ["john@example.com"]);
        });
    });

    it("Saves the family Email on the registering person when they give none", () => {
        const name = `Cypress Family Email ${Date.now()}`;
        cy.request({
            method: "POST",
            url: "/api/public/register/family",
            body: {
                Name: name,
                Address1: "1 Test Street",
                City: "Testville",
                State: "TS",
                Country: "US",
                Zip: "12345",
                Email: "household@example.com",
                people: [
                    { firstName: "Ruth", lastName: "Registrant", gender: 2, role: 1, email: "" },
                    { firstName: "Boaz", lastName: "Registrant", gender: 1, role: 2, email: "" },
                ],
            },
        }).then((resp) => {
            registeredFamilyIds.push(resp.body.Id);
            expect(resp.body).to.not.have.property("Email");
            memberEmailsOf(resp.body.Id).should("deep.equal", ["household@example.com"]);
        });
    });

    it("Saves the family Email on a head of household when a child is listed first", () => {
        const name = `Cypress Child First ${Date.now()}`;
        cy.request({
            method: "POST",
            url: "/api/public/register/family",
            body: {
                Name: name,
                Address1: "1 Test Street",
                City: "Testville",
                State: "TS",
                Country: "US",
                Zip: "12345",
                Email: "household@example.com",
                people: [
                    { firstName: "Obed", lastName: "Registrant", gender: 1, role: 3, email: "" },
                    { firstName: "Ruth", lastName: "Registrant", gender: 2, role: 1, email: "" },
                ],
            },
        }).then((resp) => {
            registeredFamilyIds.push(resp.body.Id);
            expect(resp.body).to.not.have.property("Email");
            memberEmailsOf(resp.body.Id).should("deep.equal", ["household@example.com"]);
        });
    });

    it("Refuses a malformed family Email and saves nothing", () => {
        const name = `Cypress Bad Email ${Date.now()}`;
        cy.request({
            method: "POST",
            url: "/api/public/register/family",
            body: {
                Name: name,
                Email: "not-an-email",
                people: [{ firstName: "Ruth", lastName: "Registrant", gender: 2, role: 1, email: "" }],
            },
            failOnStatusCode: false,
        }).then((resp) => {
            expect(resp.status).to.eq(400);
            cy.makePrivateAdminAPICall("GET", "/api/families/self-register")
                .its("body.families")
                .then((families) => expect(families.map((f) => f.Name)).not.to.include(name));
        });
    });

    it("Should return validation error for invalid family data", () => {
        const invalidFamily = {
            Name: "", // Empty name should fail validation
            Address1: "",
            City: "",
            State: "",
            Country: "",
            Zip: "",
            HomePhone: "",
            Email: "",
            people: []
        };

        cy.request({
            method: "POST",
            url: "/api/public/register/family",
            body: invalidFamily,
            failOnStatusCode: false
        }).then((resp) => {
            // Should return 400 Bad Request for validation errors
            expect(resp.status).to.be.oneOf([400, 401]);
            expect(resp.body).to.have.property('error');
        });
    });
});
}

// public.register-limits.spec.js
{
describe("API Public Registration limits", () => {
    const BUCKET = "public-register.ip";
    const LIMIT = 10;
    const MAX_PEOPLE = 20;
    const created = { persons: [], families: [] };
    const unique = (prefix) => `${prefix}${Date.now()}${Math.floor(Math.random() * 1000)}`;

    const member = (n, lastName = "Limits") => ({ firstName: `Member${n}`, lastName, gender: 1, role: 1, email: "" });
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

    beforeEach(() => cy.expireSignInThrottle(BUCKET));
    after(() => {
        cy.expireSignInThrottle(BUCKET);
        cy.cleanupPeople(created.persons);
        cy.cleanupFamilies(created.families);
    });

    it("rejects a family carrying more people than the cap and saves nothing", () => {
        const name = unique("TooBig");
        const people = Array.from({ length: MAX_PEOPLE + 1 }, (_, n) => member(n, name));

        register("family", family(name, people)).then((resp) => {
            expect(resp.status).to.eq(400);
            expect(resp.body.message).to.contain(String(MAX_PEOPLE));
        });
        pendingFamilies().then((families) => {
            expect(families.map((f) => f.Name)).not.to.include(name);
        });
        cy.makePrivateAdminAPICall("GET", "/api/persons/self-register", null, 200).then((response) => {
            expect(response.body.people.filter((p) => p.LastName === name)).to.have.length(0);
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
            expect(Number(resp.headers["retry-after"])).to.be.within(1, 3600);
            expect(resp.body.message).to.eq("Too many registrations. Please try again in a few minutes.");
        });
        register("person", { firstName: "Late", lastName: name, gender: 1 }).its("status").should("eq", 429);
        pendingFamilies().then((families) => {
            expect(families.map((f) => f.Name)).not.to.include(name);
        });
    });
});
}
