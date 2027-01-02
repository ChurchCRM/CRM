/// <reference types="cypress" />

import {
    askForEmail,
    auditSince,
    lastAuditId,
    postCode,
    resetEmailSignIn,
    restoreSettings,
    setConfig,
    signInEmail,
    useMemberSignIn,
} from "../../../support/member-sign-in";

/**
 * Member sign-in row 6 (#10463): the sign-in pages and switching between staff
 * and portal (docs/member-sign-in-design.md §6.4, §7, §17 "Sign-in pages").
 * Judith Kennedy (judith.matthews@example.com) has a staff account and an
 * email of her own; Constance Hart is a member with no staff account.
 */

const judith = { personId: 0, email: "judith.matthews@example.com", username: "judith.matthews@example.com", password: "noMoney$" };
const constance = { personId: 0, email: "constance.hart@example.com" };
const standard = { username: "tony.wade@example.com", password: "basicjoe" };

const signInAtAdmin = ({ username, password }) => {
    cy.get("#UserBox").type(username);
    cy.get("#PasswordBox").type(`${password}{enter}`, { log: false });
};

const lookUpPerson = (person) =>
    cy.makePrivateAdminAPICall("GET", `/api/persons/search/${encodeURIComponent(person.email)}`, null, 200).then(({ body }) => {
        expect(body, person.email).to.have.length(1);
        person.personId = body[0].objid;
    });

const emailSignIn = (email) => {
    askForEmail(email);
    signInEmail(email).then(({ code }) => postCode(code).its("status").should("eq", 200));
};

const expectStaffSignInRedirect = (url) =>
    cy.request({ url, followRedirect: false }).then((response) => {
        expect(response.status, url).to.eq(302);
        expect(response.redirectedToUrl, url).to.match(/\/session\/begin$/);
    });

describe("Sign-in pages", () => {
    const saved = {};

    before(() => {
        cy.rememberTestEnv(["admin.username", "admin.password"]);
        cy.getSystemConfig("bEnableSelfRegistration").then((value) => {
            saved.selfRegistrationEnabled = value;
        });
        cy.task("mail:available").its("available").should("eq", true);
        lookUpPerson(judith);
        lookUpPerson(constance);
        useMemberSignIn(saved, { sMemberSignInFamilyRoles: "0,1,2", sMemberSignInClassifications: "0,1,2" });
    });

    beforeEach(() => {
        cy.clearCookies();
        setConfig("bMemberSignIn", "1");
        setConfig("bEnableSelfRegistration", "0");
        resetEmailSignIn([judith.personId, constance.personId]);
    });

    after(() => {
        restoreSettings(saved);
        cy.restoreSystemConfig("bEnableSelfRegistration", saved.selfRegistrationEnabled);
    });

    const admin = () => ({ username: Cypress.testEnv("admin.username"), password: Cypress.testEnv("admin.password") });

    describe("signed out", () => {
        it("sends the web root to the chooser while member sign-in is on, and sends /admin to staff sign-in", () => {
            cy.visit("/");
            cy.location("pathname").should("match", /\/session\/$/);
            cy.get("#sessionDoorMember").should("exist");
            cy.get("#sessionDoorStaff").should("have.attr", "href").and("match", /\/session\/begin$/);
            cy.request({ url: "/admin/system/users", followRedirect: false }).then((response) => {
                expect(response.status).to.eq(302);
                expect(response.redirectedToUrl).to.match(/\/session\/begin$/);
            });
            cy.visit("/admin/");
            cy.location("pathname").should("match", /\/session\/begin$/);
            cy.get("#UserBox").should("be.visible");
            cy.get('label[for="UserBox"]').should("have.text", "Username or Email Address");
            cy.get("#UserBox").should("have.attr", "type", "text").and("have.attr", "placeholder", "Enter your username or email");
            cy.get("#PasswordBox").should("be.visible").and("have.attr", "autocomplete", "current-password");
            cy.title().should("contain", "Sign in");
            cy.get(".login-form-title h1").should("contain", "Sign in");
            cy.get(".login-form-title").should("not.contain", "Welcome back");
            cy.get("#sessionChooserLink").should("have.attr", "href").and("match", /\/session\/$/);
            signInAtAdmin(admin());
            cy.location("pathname").should("match", /\/admin\/$/);
            cy.contains("Admin Dashboard");
        });

        it("offers Register your family in the top bar of the sign-in page only while registration is on, and Sign in on the registration page", () => {
            cy.visit("/portal/login");
            cy.get(".portal-header-guest").should("not.exist");

            setConfig("bEnableSelfRegistration", "1");
            cy.visit("/portal/login");
            cy.get(".portal-header-guest a").should("have.length", 1).and("contain", "Register your family").and("have.attr", "href").and("include", "/portal/register");

            cy.visit("/portal/register");
            cy.get(".portal-header-guest a").should("have.length", 1).and("contain", "Sign in").and("have.attr", "href").and("include", "/portal/login");
        });

        it("locks the sign-in button while the code is being sent", () => {
            cy.visit("/portal/login");
            // Stay on the page after the press, as a slow send does, so the button can be read.
            cy.get("#portalSignInForm").then(($form) => $form[0].addEventListener("submit", (event) => event.preventDefault()));
            cy.get("#portalSignInEmail").type("someone@example.com");
            cy.get("#portalSignInSubmit").click();
            cy.get("#portalSignInSubmit").should("be.disabled").and("contain", "Sending");
        });

        it("sends the web root and /portal/login to staff sign-in when member sign-in and registration are off", () => {
            setConfig("bMemberSignIn", "0");
            setConfig("bEnableSelfRegistration", "0");
            cy.visit("/");
            cy.location("pathname").should("match", /\/session\/begin$/);
            cy.get("#UserBox").should("be.visible");
            cy.get("#PasswordBox").should("be.visible");
            cy.visit("/portal/login");
            cy.location("pathname").should("match", /\/session\/begin$/);
            cy.get("#UserBox").should("be.visible");
        });

        it("offers registration and staff at the web root when member sign-in is off", () => {
            setConfig("bMemberSignIn", "0");
            setConfig("bEnableSelfRegistration", "1");
            cy.visit("/");
            cy.location("pathname").should("match", /\/session\/$/);
            cy.get("#sessionDoorRegister").should("have.class", "login-door-primary").and("have.attr", "href").and("include", "/portal/register");
            cy.get("#sessionDoorStaff").should("have.attr", "href").and("match", /\/session\/begin$/);
            cy.get("#sessionDoorStaff").click();
            cy.location("pathname").should("match", /\/session\/begin$/);
            cy.get("#UserBox").should("be.visible");
        });

        it("serves staff sign-in at /session/begin, keeping the query and accepting form posts", () => {
            cy.request({ url: "/session/begin?username=someone%40example.com", followRedirect: false }).then((response) => {
                expect(response.status).to.eq(200);
            });
            cy.request({ method: "POST", url: "/session/begin", form: true, body: { User: "x", Password: "y" }, followRedirect: false }).then(
                (response) => {
                    expect(response.status).to.eq(200);
                },
            );
            cy.visit("/session/begin?username=someone%40example.com");
            cy.location("pathname").should("match", /\/session\/begin$/);
            cy.get("#UserBox").should("have.value", "someone@example.com");
            cy.visit("/admin/?username=someone%40example.com");
            cy.location("pathname").should("match", /\/session\/begin$/);
            cy.get("#UserBox").should("have.value", "someone@example.com");
        });

        it("signs in through a form still posting to /session/begin", () => {
            cy.request({ method: "POST", url: "/session/begin", form: true, body: { User: standard.username, Password: standard.password } })
                .its("redirects")
                .should("satisfy", (redirects) => redirects.some((url) => url.includes("/people/dashboard")));
            cy.request("/api/persons/latest").its("status").should("eq", 200);
        });

        it("sends a signed-out staff page to the staff sign-in and back to it after sign-in", () => {
            cy.visit("/groups/dashboard");
            cy.location("pathname").should("match", /\/session\/begin$/);
            signInAtAdmin(admin());
            cy.location("pathname").should("match", /\/groups\/dashboard$/);

            cy.clearCookies();
            cy.visit("/people/properties/p");
            cy.location("pathname").should("match", /\/session\/begin$/);
            signInAtAdmin(admin());
            cy.location("pathname").should("match", /\/people\/properties\/[pfg]$/);
            cy.location("pathname").should("match", /\/people\/properties\/p$/);
        });
    });

    describe("staff sessions", () => {
        it("gives an administrator the Admin Dashboard at /admin", () => {
            cy.visit("/admin/");
            signInAtAdmin(admin());
            cy.visit("/admin/");
            cy.location("pathname").should("match", /\/admin\/$/);
            cy.contains("Admin Dashboard");
            cy.get("#UserBox").should("not.exist");
        });

        it("sends other staff from /admin to their dashboard, and keeps every other /admin page admin-only", () => {
            cy.visit("/admin/");
            signInAtAdmin(standard);
            cy.visit("/admin/");
            cy.location("pathname").should("match", /\/people\/dashboard$/);
            cy.visit("/admin/system/users");
            cy.location("pathname").should("match", /\/system\/access-denied$/);
            cy.request({ url: "/admin/api/member-portal/sign-in", failOnStatusCode: false }).its("status").should("eq", 403);
        });

        it("goes to its own portal and back without signing in again", () => {
            cy.visit("/admin/");
            signInAtAdmin(standard);
            cy.get('[aria-label="Open user menu"]').click();
            cy.contains(".dropdown-item", "Member Portal").click();
            cy.location("pathname").should("match", /\/portal\/$/);
            cy.get("#portalAccountChangePassword").should("exist");
            cy.get("#portal-account-toggle").click();
            cy.get("#portalAccountAdminConsole").should(($link) => expect($link.attr("href")).to.match(/\/people\/dashboard$/)).click();
            cy.location("pathname").should("match", /\/people\/dashboard$/);
            cy.get("#UserBox").should("not.exist");
        });

        it("signs out of the staff side and its portal session together", () => {
            cy.visit("/admin/");
            signInAtAdmin(standard);
            cy.visit("/portal/");
            cy.get("#portal-account-toggle").click();
            cy.get("#portalAccountSignOut").click();
            cy.location("pathname").should("match", /\/session\/$/);
            cy.request({ url: "/portal/", followRedirect: false }).its("redirectedToUrl").should("match", /\/portal\/login$/);
            expectStaffSignInRedirect("/people/dashboard");
        });
    });

    describe("member sessions", () => {
        it("sends the web root to the portal and refuses every staff route", () => {
            emailSignIn(judith.email);
            cy.visit("/");
            cy.location("pathname").should("match", /\/portal\/$/);
            ["/people/dashboard", "/admin/system/users", "/people/view/2", "/people/properties/p"].forEach(expectStaffSignInRedirect);
            cy.request({ url: "/api/persons/latest", failOnStatusCode: false }).its("status").should("eq", 401);
            cy.request({ url: "/admin/api/member-portal/sign-in", failOnStatusCode: false }).its("status").should("eq", 401);
            cy.visit("/admin/");
            cy.location("pathname").should("match", /\/session\/begin$/);
            cy.get("#UserBox").should("be.visible");
            cy.request("/api/portal/me").its("body.profile.id").should("eq", judith.personId);
        });

        it("hides Change Password and two-factor, whose pages answer 404", () => {
            emailSignIn(judith.email);
            cy.visit("/portal/profile");
            cy.get("#portalAccountChangePassword").should("not.exist");
            cy.get("#portal-profile-security").should("not.exist");
            cy.request({ url: "/portal/profile/password", failOnStatusCode: false }).its("status").should("eq", 404);
            cy.request({ url: "/portal/profile/two-factor", failOnStatusCode: false }).its("status").should("eq", 404);
        });

        it("shows no Admin Console to a member without a staff account", () => {
            emailSignIn(constance.email);
            cy.visit("/portal/");
            cy.get("#portalAccountAdminConsole").should("not.exist");
        });

        it("sends Admin Console to the staff sign-in, where a staff sign-in replaces the member session", () => {
            emailSignIn(judith.email);
            lastAuditId().then((startId) => {
                cy.visit("/portal/");
                cy.get("#portal-account-toggle").click();
                cy.get("#portalAccountAdminConsole").should(($link) => expect($link.attr("href")).to.match(/\/session\/begin$/)).click();
                cy.location("pathname").should("match", /\/session\/begin$/);
                signInAtAdmin(judith);
                cy.location("pathname").should("match", /\/people\/dashboard$/);

                cy.visit("/portal/");
                cy.get("#portalAccountAdminConsole").should(($link) => expect($link.attr("href")).to.match(/\/people\/dashboard$/));
                cy.get("#portalAccountChangePassword").should("exist");
                auditSince(startId).then((rows) => {
                    const events = rows.map((row) => [row.psa_per_ID, row.psa_Event, row.psa_Method, row.psa_Reason]);
                    expect(events).to.deep.eq([
                        [judith.personId, "session_ended", "email_code", "replaced"],
                        [judith.personId, "signed_in", "staff", null],
                    ]);
                });
            });
        });

        it("ends a staff session in the same browser when a member signs in by email", () => {
            cy.visit("/admin/");
            signInAtAdmin(standard);
            cy.location("pathname").should("match", /\/people\/dashboard$/);
            cy.visit("/portal/login");
            cy.get("#portalSignInEmail").should("be.visible");

            emailSignIn(constance.email);
            cy.request("/api/portal/me").its("body.profile.id").should("eq", constance.personId);
            expectStaffSignInRedirect("/people/dashboard");
            cy.request({ url: "/api/persons/latest", failOnStatusCode: false }).its("status").should("eq", 401);
            cy.visit("/portal/");
            cy.get("#portalAccountAdminConsole").should("not.exist");
            cy.get("#portalAccountChangePassword").should("not.exist");
        });
    });
});
