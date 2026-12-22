/// <reference types="cypress" />

import { createPersonInEditor } from "../../../support/person-editor";

/**
 * An API key and the public login apply the same forced steps as a session
 * (#12771): a user who must change their password, or whose mandatory 2FA has
 * no grace left, gets no key access until the step is done.
 *
 * The spec makes its own person and user, so no seeded account is confined.
 */
describe("API keys and the public login respect the forced sign-in steps (#12771)", () => {
    const PASSWORD = "Copper!Willow-12771";
    const STAFF_ROUTE = "/api/person/2";
    const tag = `ForcedStep${Date.now()}`;

    let personId;
    let loginName;

    const publicLogin = (expectedStatus) =>
        cy
            .apiRequest({
                method: "POST",
                url: "/api/public/user/login",
                headers: { "content-type": "application/json" },
                body: { userName: loginName, password: PASSWORD },
                failOnStatusCode: false,
            })
            .then((resp) => {
                expect(resp.status).to.eq(expectedStatus);
                return resp;
            });

    const regenKey = () =>
        cy.makePrivateAdminAPICall("POST", `/api/user/${personId}/apikey/regen`, null, 200).its("body.apiKey");

    const setRequired = (required) =>
        cy.makePrivateAdminAPICall("POST", `/admin/api/user/${personId}/setTwoFactorRequired`, { required }, 200);

    const setGraceDays = (days) =>
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/i2FAGracePeriodDays", { value: String(days) }, 200);

    const setKnownPassword = () => {
        cy.setupAdminSession({ forceLogin: true });
        cy.then(() => cy.visit(`admin/system/user/${personId}/changePassword`));
        cy.get("#NewPassword1").type(PASSWORD);
        cy.get("#NewPassword2").type(PASSWORD);
        cy.get("#NewPassword1").closest("form").submit();
        cy.contains("Password Change Successful");
    };

    before(() => {
        createPersonInEditor({ FirstName: "Sam", LastName: tag, Gender: 1, Classification: 1, Email: `${tag.toLowerCase()}@example.com` }).then(
            (id) => {
                personId = id;
            },
        );

        cy.setupAdminSession({ forceLogin: true });
        cy.then(() => cy.visit(`admin/system/users/new?personId=${personId}`));
        cy.get("#UserName")
            .invoke("val")
            .then((value) => {
                loginName = value;
            });
        cy.get("#SaveButton").click();
        cy.url().should("include", "admin/system/users").and("not.include", "/new");

        setKnownPassword();
    });

    afterEach(() => {
        setRequired(false);
        setGraceDays(7);
    });

    after(() => {
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${personId}/`, null, [200, 404]);
        cy.cleanupPeople([personId]);
        cy.then(() => Cypress.session.clearAllSavedSessions());
    });

    it("gives a user with no forced step a key that works", () => {
        publicLogin(200)
            .its("body.apiKey")
            .then((key) => {
                expect(key).to.be.a("string").and.not.be.empty;
                cy.makePrivateAPICall(key, "GET", STAFF_ROUTE, null, 200);
            });
    });

    it("refuses the key and the public login once 2FA is required with no grace left", () => {
        regenKey().then((key) => {
            setGraceDays(0);
            setRequired(true);

            cy.makePrivateAPICall(key, "GET", STAFF_ROUTE, null, 403)
                .its("body.message")
                .should("eq", "Set up two-factor authentication to continue.");
            publicLogin(403).its("body").should("not.have.property", "apiKey");

            setRequired(false);
            cy.makePrivateAPICall(key, "GET", STAFF_ROUTE, null, 200);
            publicLogin(200)
                .its("body.apiKey")
                .then((newKey) => {
                    expect(newKey).to.be.a("string").and.not.eq(key);
                    cy.makePrivateAPICall(newKey, "GET", STAFF_ROUTE, null, 200);
                    cy.makePrivateAPICall(key, "GET", STAFF_ROUTE, null, 401);
                });
        });
    });

    // Last: it resets the password.
    it("refuses the key of a user who must change their password until the change is done", () => {
        cy.makePrivateAdminAPICall("POST", `/admin/api/user/${personId}/password/reset`, null, 200);
        regenKey().then((key) => {
            cy.makePrivateAPICall(key, "GET", STAFF_ROUTE, null, 403)
                .its("body.message")
                .should("eq", "You must set a new password before continuing.");
        });

        setKnownPassword();
        publicLogin(200)
            .its("body.apiKey")
            .then((key) => {
                cy.makePrivateAPICall(key, "GET", STAFF_ROUTE, null, 200);
            });
    });
});
