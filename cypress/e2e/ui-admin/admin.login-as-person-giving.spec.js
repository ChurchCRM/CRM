/// <reference types="cypress" />

import { absoluteUrl, stripBasePath } from "../../support/urls";

// Giving during Login as Person (RFC 0004 T21): an administrator with Finance sees the
// member's pledges, and pledges never change, even where Login as Person may change
// other things.
const MEMBER = 2; // Mathew Campbell, Campbell family
const SETTINGS = ["bAllowLoginAsPerson", "bLoginAsPersonCanWrite", "bMemberSignIn", "bPortalShowGiving", "bPortalShowExpenses", "bEnabledFinance"];

const admin = (method, url, body = null, status = 200) => cy.makePrivateAdminAPICall(method, url, body, status);
const setSetting = (name, value) => admin("POST", `admin/api/system/config/${name}`, { value });

const signInAsAdmin = () =>
    cy.env(["admin.username", "admin.password"]).then((env) => {
        cy.clearCookies();
        cy.request({
            method: "POST",
            url: "/session/begin",
            form: true,
            followRedirect: false,
            body: { User: env["admin.username"], Password: env["admin.password"] },
        }).its("status").should("eq", 302);
    });

const startLoginAsPerson = () =>
    cy.request(`/people/view/${MEMBER}`).then(({ body }) =>
        cy.request({
            method: "POST",
            url: `/admin/api/person/${MEMBER}/login-as-person`,
            headers: { "X-CSRF-Token": body.match(/data-csrf-token="([^"]+)"/)[1] },
            body: {},
        }),
    );

const householdStatementStatus = () =>
    cy.request({ url: `/portal/giving/statement?year=${new Date().getFullYear() - 1}`, failOnStatusCode: false }).its("status");

const portalToken = () => cy.request("/portal/").then(({ body }) => body.match(/name="csrf_token" value="([^"]+)"/)[1]);

describe("Login as Person: giving", () => {
    const saved = {};

    before(() => {
        SETTINGS.forEach((name) => {
            cy.getSystemConfig(name).then((value) => {
                saved[name] = value;
            });
        });
    });

    after(() => {
        Object.entries(saved).forEach(([name, value]) => cy.restoreSystemConfig(name, value));
    });

    it("shows the member's pledges and refuses every pledge change, even with changes allowed", () => {
        setSetting("bAllowLoginAsPerson", "1");
        setSetting("bLoginAsPersonCanWrite", "1");
        setSetting("bMemberSignIn", "1");
        setSetting("bPortalShowGiving", "1");
        signInAsAdmin();
        startLoginAsPerson();

        cy.visit("/portal/giving");
        cy.get("#login-as-person-banner").should("be.visible");
        cy.get("nav").should("contain", "Giving");
        cy.request("/api/portal/giving/pledges").its("status").should("eq", 200);
        cy.get('[data-cy="household-statement"]')
            .should("have.attr", "href")
            .then((href) => cy.request({ url: absoluteUrl(stripBasePath(href)), encoding: "binary" }))
            .its("headers.content-type")
            .should("contain", "application/pdf");

        portalToken().then((token) => {
            cy.request({
                method: "POST",
                url: "/api/portal/giving/pledges",
                headers: { "X-CSRF-Token": token },
                body: { funds: [{ fund: 2, amount: 25 }], owner: "me", schedule: "Monthly", start: new Date().toISOString().slice(0, 10) },
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.eq(409);
                expect(response.body.message).to.eq("Pledges cannot be changed while you are signed in as another person.");
            });
            cy.request({ method: "POST", url: "/portal/login-as-person/stop", form: true, body: { csrf_token: token }, followRedirect: false });
        });
    });

    it("hides the household statement from an administrator without Finance", () => {
        setSetting("bAllowLoginAsPerson", "1");
        setSetting("bMemberSignIn", "1");
        setSetting("bPortalShowGiving", "1");
        setSetting("bEnabledFinance", "0");
        signInAsAdmin();
        startLoginAsPerson();

        cy.visit("/portal/giving");
        cy.get("#login-as-person-banner").should("be.visible");
        cy.get(".portal-tabs").should("not.exist");
        cy.get('[data-cy="giving-history"]').should("not.exist");
        cy.request({ url: `/portal/giving/${new Date().getFullYear()}/statement`, failOnStatusCode: false }).its("status").should("be.oneOf", [403, 404]);
        cy.get('[data-cy="household-statement"]').should("not.exist");
        cy.get('[data-cy="giving-hidden"]').should("contain", "Giving is hidden during Login as Person.");
        cy.get("#history-year").should("not.exist");
        householdStatementStatus().should("eq", 404);

        portalToken().then((token) => {
            cy.request({ method: "POST", url: "/portal/login-as-person/stop", form: true, body: { csrf_token: token }, followRedirect: false });
        });
        setSetting("bEnabledFinance", "1");
    });

    it("hides the household statement from an administrator with Finance when the member's giving is off", () => {
        setSetting("bAllowLoginAsPerson", "1");
        setSetting("bMemberSignIn", "1");
        setSetting("bPortalShowGiving", "0");
        setSetting("bEnabledFinance", "1");
        signInAsAdmin();
        startLoginAsPerson();

        cy.visit("/portal/giving");
        cy.get("#login-as-person-banner").should("be.visible");
        cy.get('[data-cy="household-statement"]').should("not.exist");
        cy.get('[data-cy="giving-hidden"]').should("be.visible");
        householdStatementStatus().should("eq", 404);

        portalToken().then((token) => {
            cy.request({ method: "POST", url: "/portal/login-as-person/stop", form: true, body: { csrf_token: token }, followRedirect: false });
        });
    });

    it("shows expenses read-only to an administrator with Finance, and hides them without it", () => {
        setSetting("bAllowLoginAsPerson", "1");
        setSetting("bLoginAsPersonCanWrite", "1");
        setSetting("bMemberSignIn", "1");
        setSetting("bPortalShowExpenses", "1");
        setSetting("bEnabledFinance", "1");
        signInAsAdmin();
        startLoginAsPerson();

        cy.visit("/portal/expenses");
        cy.get("#login-as-person-banner").should("be.visible");
        cy.get("#portal-expenses").should("be.visible");
        cy.get("#portal-expense-new").should("not.exist");
        cy.request({ url: "/portal/expenses/new", followRedirect: false }).its("status").should("eq", 303);
        cy.request("/api/portal/expenses").its("status").should("eq", 200);
        portalToken().then((token) => {
            for (const url of ["/api/portal/expenses", "/api/portal/expenses/1/resubmit", "/api/portal/expenses/1/cancel"]) {
                cy.request({ method: "POST", url, headers: { "X-CSRF-Token": token }, body: { version: 1 }, failOnStatusCode: false }).then(({ status, body }) => {
                    expect(status, url).to.eq(409);
                    expect(body.reason).to.eq("login_as_person");
                });
            }
        });

        setSetting("bEnabledFinance", "0");
        cy.visit("/portal/");
        cy.get("#portal-nav").should("not.contain", "My Expenses");
        cy.request({ url: "/portal/expenses", failOnStatusCode: false }).its("status").should("eq", 404);
        cy.request({ url: "/api/portal/expenses", failOnStatusCode: false }).its("status").should("eq", 404);
        setSetting("bEnabledFinance", "1");
        portalToken().then((token) => {
            cy.request({ method: "POST", url: "/portal/login-as-person/stop", form: true, body: { csrf_token: token }, followRedirect: false });
        });
    });
});
