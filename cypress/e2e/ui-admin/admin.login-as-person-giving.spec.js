/// <reference types="cypress" />

import { absoluteUrl, stripBasePath } from "../../support/urls";

// Giving during Login as Person (RFC 0004 T21): an administrator with Finance sees the
// member's pledges, and pledges never change, even where Login as Person may change
// other things.
const MEMBER = 2; // Mathew Campbell, Campbell family
const SETTINGS = ["bAllowLoginAsPerson", "bLoginAsPersonCanWrite", "bMemberSignIn", "bPortalShowGiving", "bEnabledFinance"];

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

    it("keeps the household statement for an administrator without Finance", () => {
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
        cy.get('[data-cy="household-statement"]')
            .should("have.attr", "href")
            .then((href) => cy.request({ url: absoluteUrl(stripBasePath(href)), encoding: "binary" }))
            .its("headers.content-type")
            .should("contain", "application/pdf");

        portalToken().then((token) => {
            cy.request({ method: "POST", url: "/portal/login-as-person/stop", form: true, body: { csrf_token: token }, followRedirect: false });
        });
        setSetting("bEnabledFinance", "1");
    });
});
