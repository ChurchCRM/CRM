/// <reference types="cypress" />

const PLUGIN_URL = "/plugins/api/plugins/mailchimp";

const API_ROUTES = [
    "/plugins/mailchimp/api/lists",
    "/plugins/mailchimp/api/list/abc123",
    "/plugins/mailchimp/api/list/abc123/missing",
    "/plugins/mailchimp/api/list/abc123/not-subscribed",
    "/plugins/mailchimp/api/person/1",
    "/plugins/mailchimp/api/family/1",
];

const PAGE_ROUTES = [
    "/plugins/mailchimp/dashboard",
    "/plugins/mailchimp/list/abc123/unsubscribed",
    "/plugins/mailchimp/list/abc123/missing",
];

const pageRequest = (url, keyName) =>
    cy.readEnv(keyName).then((apiKey) =>
        cy.request({
            method: "GET",
            url,
            headers: { "x-api-key": apiKey },
            failOnStatusCode: false,
            followRedirect: false,
            withCredentials: false,
        }),
    );

describe("MailChimp plugin routes require the Email role", () => {
    before(() => {
        cy.makePrivateAdminAPICall("POST", `${PLUGIN_URL}/reset`);
        cy.makePrivateAdminAPICall("POST", `${PLUGIN_URL}/enable`);
    });

    after(() => {
        cy.makePrivateAdminAPICall("POST", `${PLUGIN_URL}/disable`);
    });

    it("refuses the API for a staff user without the Email role", () => {
        for (const url of API_ROUTES) {
            cy.makePrivateFinanceOnlyAPICall("GET", url, null, 403).then((resp) => {
                expect(resp.body.message).to.eq("User must have Email permission");
            });
        }
    });

    it("sends a staff user without the Email role to the access-denied page", () => {
        for (const url of PAGE_ROUTES) {
            pageRequest(url, "finance.only.api.key").then((resp) => {
                expect(resp.status).to.eq(302);
                expect(resp.headers.location).to.include("access-denied?role=Email");
            });
        }
    });

    it("lets a user with the Email role through", () => {
        cy.makePrivateAdminAPICall("GET", "/plugins/mailchimp/api/lists", null, 200).then((resp) => {
            expect(resp.body.success).to.eq(true);
        });
        cy.makePrivateAdminAPICall("GET", "/plugins/mailchimp/api/list/abc123/not-subscribed", null, 404);
        pageRequest("/plugins/mailchimp/dashboard", "admin.api.key").its("status").should("eq", 200);
    });

    it("lets a non-admin user with the Email role through", () => {
        cy.makePrivateEditRecordsAPICall("GET", "/plugins/mailchimp/api/lists", null, 200).then((resp) => {
            expect(resp.body.success).to.eq(true);
        });
        cy.makePrivateEditRecordsAPICall("GET", "/plugins/mailchimp/api/person/1", null, 200);
        cy.makePrivateEditRecordsAPICall("GET", "/plugins/mailchimp/api/family/45", null, 200).then((resp) => {
            expect(resp.body).to.deep.eq([]);
        });
        cy.makePrivateEditRecordsAPICall("GET", "/plugins/mailchimp/api/list/abc123/not-subscribed", null, 404);
        pageRequest("/plugins/mailchimp/dashboard", "editrecords.api.key").its("status").should("eq", 200);
    });
});
