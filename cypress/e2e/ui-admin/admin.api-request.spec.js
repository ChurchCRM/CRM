/// <reference types="cypress" />

describe("Public page API initialization", () => {
    it("leaves staff request helpers unavailable on the sign-in page", () => {
        cy.clearAllCookies();
        cy.visit("/session/begin");
        cy.window().its("CRM.localesLoaded").should("eq", true);
        cy.window().then((win) => {
            expect(win.CRM.APIRequest).to.be.undefined;
            expect(win.CRM.AdminAPIRequest).to.be.undefined;
        });
    });
});

describe("Shared API request helpers", () => {
    beforeEach(() => {
        cy.setupAdminSession();
        cy.visit("/admin/people");
    });

    for (const [wrapper, prefix, path] of [
        ["APIRequest", "/api/", "persons/roles"],
        ["AdminAPIRequest", "/admin/api/", "grades/presets/us/preview"],
    ]) {
        it(`${wrapper} preserves caller options and sends bodyless requests`, () => {
            cy.intercept("GET", `**${prefix}${path}`).as("request");
            cy.window().then((win) => {
                const beforeSend = cy.stub().callsFake(function (xhr, settings) {
                    expect(xhr.url).to.eq(`${win.CRM.root}${prefix}${path}`);
                    expect(settings.url).to.eq(xhr.url);
                    expect(settings.path).to.eq(path);
                    expect(this).to.eq(settings);
                });
                const options = Object.freeze({ path, beforeSend });
                const request = win.CRM[wrapper](options);
                expect(request.done).to.be.a("function");
                expect(request.fail).to.be.a("function");
                return request.then(() => {
                    expect(beforeSend).to.have.been.calledOnce;
                    expect(options).to.deep.eq({ path, beforeSend });
                });
            });
            cy.wait("@request").its("request.headers").should("not.have.property", "content-type");
        });

        it(`${wrapper} respects beforeSend cancellation and JSON body headers`, () => {
            cy.intercept("POST", `**${prefix}${path}`, { statusCode: 200, body: {} }).as("request");
            cy.window().then((win) => {
                const cancelled = win.CRM[wrapper]({ path, method: "POST", beforeSend: () => false, error: () => {} });
                expect(cancelled.statusText).to.eq("canceled");
                const data = JSON.stringify({ example: true });
                return win.CRM[wrapper]({ path, method: "POST", data });
            });
            cy.wait("@request").then(({ request }) => {
                expect(request.headers["content-type"]).to.include("application/json");
                expect(request.body).to.deep.eq({ example: true });
            });
        });
    }
});
