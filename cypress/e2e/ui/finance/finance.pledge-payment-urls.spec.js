/// <reference types="cypress" />

import { basePath } from "../../../support/urls";

describe("Pledges and payments have their own URLs", () => {
    const created = [];
    let paymentKey;
    let pledgeKey;

    const record = (type) =>
        cy
            .makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                {
                    type,
                    iMethod: "CASH",
                    Date: "2025-10-25",
                    FYID: 29,
                    FamilyID: "1",
                    schedule: "Once",
                    FundSplit: JSON.stringify([{ FundID: "1", Amount: 12, NonDeductible: 0, Comment: "" }]),
                },
                200,
            )
            .its("body.groupKey")
            .then((key) => {
                created.push(key);
                return key;
            });
    const open = (url) => cy.request({ url, failOnStatusCode: false, followRedirect: false });
    const redirectsTo = (url, status, pathname, search = {}) =>
        open(url).then((response) => {
            expect(response.status, url).to.eq(status);
            const location = new URL(response.headers.location, Cypress.config("baseUrl"));
            expect(decodeURIComponent(location.pathname)).to.eq(`${basePath()}${pathname}`);
            expect(Object.fromEntries(location.searchParams)).to.deep.eq(search);
        });
    const editorType = (url) => {
        cy.visit(url);
        return cy.window().its("CRM.pledgeEditor.type");
    };

    before(() => {
        record("Payment").then((key) => {
            paymentKey = key;
        });
        record("Pledge").then((key) => {
            pledgeKey = key;
        });
    });

    after(() => {
        created.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
    });

    describe("as a finance user", () => {
        beforeEach(() => cy.setupAdminSession());

        it("moves the old new-payment URL for good and keeps its parameters", () => {
            redirectsTo("/finance/pledge/new?type=Payment&depositId=5&familyId=1&linkBack=%2Ffinance%2Fdeposit%2F5", 301, "/finance/payment/new", {
                depositId: "5",
                familyId: "1",
                linkBack: "/finance/deposit/5",
            });
            redirectsTo("/finance/pledge/new?type=Payment", 301, "/finance/payment/new");
            editorType("/finance/payment/new?familyId=1").should("eq", "Payment");
        });

        it("opens a pledge from the old new-pledge URL and from a bare /finance/pledge/new", () => {
            editorType("/finance/pledge/new?type=Pledge&familyId=1").should("eq", "Pledge");
            editorType("/finance/pledge/new").should("eq", "Pledge");
        });

        it("sends an old payment detail or edit URL to the payment page", () => {
            redirectsTo(`/finance/pledge/${encodeURIComponent(paymentKey)}`, 302, `/finance/payment/${paymentKey}`);
            redirectsTo(`/finance/pledge/${encodeURIComponent(paymentKey)}/edit?linkBack=%2Ffinance%2F`, 302, `/finance/payment/${paymentKey}/edit`, {
                linkBack: "/finance/",
            });
            open(`/finance/payment/${encodeURIComponent(paymentKey)}`).its("status").should("eq", 200);
            editorType(`/finance/payment/${encodeURIComponent(paymentKey)}/edit`).should("eq", "Payment");
        });

        it("sends a pledge opened under /finance/payment to the pledge page", () => {
            redirectsTo(`/finance/payment/${encodeURIComponent(pledgeKey)}`, 302, `/finance/pledge/${pledgeKey}`);
            redirectsTo(`/finance/payment/${encodeURIComponent(pledgeKey)}/edit`, 302, `/finance/pledge/${pledgeKey}/edit`);
            open(`/finance/pledge/${encodeURIComponent(pledgeKey)}`).its("status").should("eq", 200);
            editorType(`/finance/pledge/${encodeURIComponent(pledgeKey)}/edit`).should("eq", "Pledge");
        });

        it("returns 404 for an unknown group key under either path", () => {
            open("/finance/pledge/no-such-group-key").its("status").should("eq", 404);
            open("/finance/payment/no-such-group-key").its("status").should("eq", 404);
            open("/finance/payment/no-such-group-key/edit").its("status").should("eq", 404);
        });
    });

    describe("as a user without finance rights", () => {
        beforeEach(() => cy.setupNoFinanceSession());

        it("refuses every pledge and payment URL the same way, so no key's type leaks", () => {
            const urls = [
                `/finance/pledge/${encodeURIComponent(paymentKey)}`,
                `/finance/payment/${encodeURIComponent(pledgeKey)}`,
                `/finance/payment/${encodeURIComponent(paymentKey)}/edit`,
                "/finance/payment/no-such-group-key",
                "/finance/pledge/new?type=Payment",
                "/finance/payment/new",
            ];
            urls.forEach((url) => {
                open(url).then((response) => {
                    expect(response.status, url).to.eq(302);
                    const location = new URL(response.headers.location, Cypress.config("baseUrl"));
                    expect(location.pathname, url).to.eq(`${basePath()}/system/access-denied`);
                    expect(location.search, url).to.eq("?role=Finance");
                });
            });
        });
    });
});
