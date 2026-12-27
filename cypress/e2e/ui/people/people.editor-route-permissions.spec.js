/// <reference types="cypress" />

// The person and family editors are people-module routes for a signed-in browser (#13019):
// /people/person/new, /people/person/{id}/edit, /people/family/new, /people/family/{id}/edit.
// Owen (allbutfinance) holds Add Records and Edit Records. The spec takes one away at a time
// in the user editor and gives both back afterwards.
const OWEN = 914;
const suffix = `EditorRoutes${Date.now()}`;
const createdPeople = [];
const createdFamilies = [];

const signIn = (who) =>
    cy.env([`${who}.username`, `${who}.password`]).then((env) => {
        cy.clearCookies();
        cy.request({
            method: "POST",
            url: "/session/begin",
            form: true,
            followRedirect: false,
            body: { User: env[`${who}.username`], Password: env[`${who}.password`] },
        })
            .its("status")
            .should("eq", 302);
    });

// The form's fields as the page would post them.
const readForm = (url, selector) =>
    cy.request(url).then(({ status, body }) => {
        expect(status, url).to.eq(200);
        const form = Cypress.$(new DOMParser().parseFromString(body, "text/html")).find(selector);
        expect(form.length, `${selector} on ${url}`).to.eq(1);
        const fields = {};
        form.serializeArray().forEach(({ name, value }) => {
            fields[name] = value;
        });
        return fields;
    });

const post = (url, body, headers = {}) =>
    cy.request({ method: "POST", url, form: true, body, headers, followRedirect: false, failOnStatusCode: false });

const get = (url, headers = {}) => cy.request({ url, headers, followRedirect: false, failOnStatusCode: false });

const setOwenRights = ({ add, edit }) => {
    signIn("admin");
    const url = `/admin/system/users/${OWEN}/edit`;
    readForm(url, "form:has(#AddRecords)").then((fields) => {
        delete fields.AddRecords;
        delete fields.EditRecords;
        post(url, { ...fields, ...(add ? { AddRecords: "1" } : {}), ...(edit ? { EditRecords: "1" } : {}), save: "" })
            .its("status")
            .should("eq", 302);
    });
    signIn("allbutfinance");
};

const idFrom = (response, pattern) => {
    expect(response.status, "saved").to.eq(302);
    const id = Number(String(response.headers.location).match(pattern)?.[1]);
    expect(id, String(response.headers.location)).to.be.greaterThan(0);
    return id;
};

const newPerson = (firstName) =>
    readForm("/people/person/new", "#personEditor").then((fields) =>
        post("/people/person/new", { ...fields, FirstName: firstName, LastName: suffix, PersonSubmit: "" }),
    );

const newFamily = (name) =>
    readForm("/people/family/new", "#familyEditor").then((fields) =>
        post("/people/family/new", { ...fields, Name: name, FirstName1: `Head${suffix}`, FamilySubmit: "" }),
    );

const expectNoPerson = (firstName) =>
    cy.makePrivateAdminAPICall("GET", `/api/persons/search/${firstName}`, null, 200).its("body").should("be.empty");

const expectNoFamily = (name) =>
    cy.makePrivateAdminAPICall("GET", `/api/families/search/${name}`, null, 200).its("body.Families").should("be.empty");

const expectRedirect = (url, target, headers = {}) =>
    get(url, headers).then(({ status, headers }) => {
        expect(status, url).to.eq(302);
        expect(String(headers.location), url).to.match(target);
    });

describe("Person and family editor routes", () => {
    let personId;
    let familyId;

    after(() => {
        setOwenRights({ add: true, edit: true });
        cy.clearCookies();
        cy.cleanupFamilies(createdFamilies);
        cy.cleanupPeople(createdPeople);
    });

    it("opens and saves each new and edit form with Add Records and Edit Records", () => {
        setOwenRights({ add: true, edit: true });

        newPerson(`Ann${suffix}`).then((response) => {
            personId = idFrom(response, /\/people\/view\/(\d+)$/);
            createdPeople.push(personId);
            const url = `/people/person/${personId}/edit`;
            readForm(url, "#personEditor").then((fields) => {
                expect(fields.FirstName).to.eq(`Ann${suffix}`);
                post(url, { ...fields, MiddleName: "Edited", PersonSubmit: "" }).then((saved) => {
                    expect(idFrom(saved, /\/people\/view\/(\d+)$/)).to.eq(personId);
                });
            });
            readForm(url, "#personEditor").its("MiddleName").should("eq", "Edited");
        });

        newFamily(`Fam${suffix}`).then((response) => {
            familyId = idFrom(response, /\/people\/family\/(\d+)$/);
            createdFamilies.push(familyId);
            const url = `/people/family/${familyId}/edit`;
            readForm(url, "#familyEditor").then((fields) => {
                expect(fields.Name).to.eq(`Fam${suffix}`);
                post(url, { ...fields, City: `City${suffix}`, FamilySubmit: "" }).then((saved) => {
                    expect(idFrom(saved, /\/people\/family\/(\d+)$/)).to.eq(familyId);
                });
            });
            readForm(url, "#familyEditor").its("City").should("eq", `City${suffix}`);
        });
    });

    it("sends a staff member without Add Records away from both new-record forms", () => {
        setOwenRights({ add: false, edit: true });

        expectRedirect("/people/person/new", /\/people\/dashboard$/);
        expectRedirect("/people/family/new", /\/v2\/access-denied\?role=AddRecords$/);

        // A post with a valid token is turned away too, and saves nothing.
        readForm(`/people/person/${personId}/edit`, "#personEditor").then((fields) => {
            post("/people/person/new", { ...fields, FirstName: `NoAdd${suffix}`, PersonSubmit: "" }).then(({ status, headers }) => {
                expect(status).to.eq(302);
                expect(String(headers.location)).to.match(/\/people\/dashboard$/);
            });
        });
        expectNoPerson(`NoAdd${suffix}`);

        // Edit Records still opens the edit forms.
        get(`/people/person/${personId}/edit`).its("status").should("eq", 200);
        get(`/people/family/${familyId}/edit`).its("status").should("eq", 200);
    });

    it("sends a staff member without Edit Records away from both edit forms", () => {
        setOwenRights({ add: true, edit: false });

        expectRedirect(`/people/person/${personId}/edit`, /\/people\/dashboard$/);
        expectRedirect(`/people/family/${familyId}/edit`, /\/v2\/access-denied\?role=EditRecords$/);

        get("/people/person/new").its("status").should("eq", 200);
        get("/people/family/new").its("status").should("eq", 200);
    });

    it("refuses a save without the CSRF token and keeps the record unchanged", () => {
        setOwenRights({ add: true, edit: true });

        readForm("/people/person/new", "#personEditor").then(({ csrf_token: token, ...fields }) => {
            expect(token, "person editor csrf_token").to.be.a("string").and.not.be.empty;
            post("/people/person/new", { ...fields, FirstName: `NoToken${suffix}`, LastName: suffix, PersonSubmit: "" })
                .its("status")
                .should("eq", 403);
        });
        readForm("/people/family/new", "#familyEditor").then(({ csrf_token: token, ...fields }) => {
            expect(token, "family editor csrf_token").to.be.a("string").and.not.be.empty;
            post("/people/family/new", { ...fields, Name: `NoToken${suffix}`, FirstName1: `NoToken${suffix}`, FamilySubmit: "" })
                .its("status")
                .should("eq", 403);
        });
        expectNoPerson(`NoToken${suffix}`);
        expectNoFamily(`NoToken${suffix}`);

        const personUrl = `/people/person/${personId}/edit`;
        readForm(personUrl, "#personEditor").then(({ csrf_token: token, ...fields }) => {
            post(personUrl, { ...fields, MiddleName: "NoToken", PersonSubmit: "" }).its("status").should("eq", 403);
        });
        readForm(personUrl, "#personEditor").its("MiddleName").should("eq", "Edited");

        const familyUrl = `/people/family/${familyId}/edit`;
        readForm(familyUrl, "#familyEditor").then(({ csrf_token: token, ...fields }) => {
            post(familyUrl, { ...fields, City: "NoToken", FamilySubmit: "" }).its("status").should("eq", 403);
        });
        readForm(familyUrl, "#familyEditor").its("City").should("eq", `City${suffix}`);
    });

    it("refuses an API key on the editor URLs while the API routes keep answering it", () => {
        cy.clearCookies();
        cy.env(["allbutfinance.api.key"]).then((env) => {
            const headers = { "x-api-key": env["allbutfinance.api.key"] };
            const editorUrls = ["/people/person/new", `/people/person/${personId}/edit`, "/people/family/new", `/people/family/${familyId}/edit`];

            editorUrls.forEach((url) => {
                // A key is never a session here: the request goes to staff sign-in.
                expectRedirect(url, /\/session\/begin$/, headers);
                post(url, { FirstName: `ApiKey${suffix}`, LastName: suffix, Name: `ApiKey${suffix}`, FamCount: "0" }, headers).then(({ status, headers: sent }) => {
                    expect(status, `POST ${url}`).to.eq(302);
                    expect(String(sent.location), `POST ${url}`).to.match(/\/session\/begin$/);
                });
            });
            expectNoPerson(`ApiKey${suffix}`);
            expectNoFamily(`ApiKey${suffix}`);

            cy.request({ url: `/api/person/${personId}`, headers }).its("status").should("eq", 200);
            cy.request({ url: `/api/family/${familyId}`, headers }).its("status").should("eq", 200);
        });
    });

    it("refuses a signed-in session that also sends an API key", () => {
        setOwenRights({ add: true, edit: true });
        cy.env(["allbutfinance.api.key"]).then((env) => {
            // CSRFMiddleware skips its token check when a key header is present, so only the session check stops this.
            const headers = { "x-api-key": env["allbutfinance.api.key"] };
            const refused = (url, body) =>
                post(url, body, headers).then(({ status, body: sent }) => {
                    expect(status, `POST ${url}`).to.eq(403);
                    expect(JSON.stringify(sent), `POST ${url}`).to.include("This action needs a signed-in browser session.");
                });

            readForm("/people/person/new", "#personEditor").then(({ csrf_token: token, ...fields }) =>
                refused("/people/person/new", { ...fields, FirstName: `KeyAndSession${suffix}`, LastName: suffix, PersonSubmit: "" }),
            );
            readForm("/people/family/new", "#familyEditor").then(({ csrf_token: token, ...fields }) =>
                refused("/people/family/new", { ...fields, Name: `KeyAndSession${suffix}`, FirstName1: `KeyAndSession${suffix}`, FamilySubmit: "" }),
            );
            expectNoPerson(`KeyAndSession${suffix}`);
            expectNoFamily(`KeyAndSession${suffix}`);

            const personUrl = `/people/person/${personId}/edit`;
            readForm(personUrl, "#personEditor").then(({ csrf_token: token, ...fields }) =>
                refused(personUrl, { ...fields, MiddleName: "KeyAndSession", PersonSubmit: "" }),
            );
            readForm(personUrl, "#personEditor").its("MiddleName").should("eq", "Edited");

            const familyUrl = `/people/family/${familyId}/edit`;
            readForm(familyUrl, "#familyEditor").then(({ csrf_token: token, ...fields }) =>
                refused(familyUrl, { ...fields, City: "KeyAndSession", FamilySubmit: "" }),
            );
            readForm(familyUrl, "#familyEditor").its("City").should("eq", `City${suffix}`);
        });
    });
});
