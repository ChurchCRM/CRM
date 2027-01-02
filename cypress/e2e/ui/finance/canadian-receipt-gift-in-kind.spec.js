/// <reference types="cypress" />

import { confirmSeparateZeroGifts } from "../../../support/canadian-gift-review";

const statements = "/finance/reports/giving-statements";
const year = 2021;

describe("Treasurer sees a Canadian receipt held back for a gift in kind", () => {
    const settings = {
        sChurchCountry: "CA",
        sCharityLegalName: "Sample Canadian Charity",
        sCharityRegisteredAddress: "456 Sample Street\nOttawa ON K1A 0A1\nCanada",
        sCharityRegistrationNumber: "123456789RR0001",
        sReceiptIssueLocality: "Ottawa",
        sTaxSigner: "Authorized Treasurer",
        sCurrencySymbol: "$",
    };
    const saved = {};
    const families = {};
    const paymentKeys = [];
    const run = `${Date.now()}`.slice(-6);

    const createFamily = (label) =>
        cy.makePrivateAdminAPICall("POST", "/api/families", {
            family: { name: `InKindCA${run}${label}`, address1: "1 rue Exemple", city: "Montréal", state: "QC", zip: "H2X 1Y4", country: "CA" },
            members: [{ firstName: "Donor", roleId: 1, gender: 2 }],
        }, 201).then(({ body }) => { families[label] = body.family.id; });
    const pay = (label, date, method, amount, comment) =>
        cy.then(() => cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment", iMethod: method, FYID: 28, FamilyID: String(families[label]), Date: date,
            FundSplit: JSON.stringify([{ FundID: "1", Amount: amount, NonDeductible: 0, Comment: comment }]),
        }, 200)).then(({ body }) => paymentKeys.push(body.groupKey));
    const family = (label) => cy.get(`#canadianReportForm fieldset[data-family-id="${families[label]}"]`);

    before(() => {
        Object.entries(settings).forEach(([key, value]) => {
            cy.getSystemConfig(key).then((old) => { saved[key] = old; });
            cy.setSystemConfig(key, value);
        });
        createFamily("Property");
        createFamily("Money");
        pay("Property", `${year}-03-07`, "CASH", 45, "");
        pay("Property", `${year}-04-11`, "NONCASH", 200, "Winter coats");
        pay("Money", `${year}-05-02`, "CASH", 30, "");
    });
    beforeEach(() => cy.adminRequestLogin());
    after(() => {
        cy.adminRequestLogin();
        paymentKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404]));
        if (Object.keys(families).length) cy.cleanupFamilies(Object.values(families));
        Object.entries(saved).forEach(([key, value]) => cy.restoreSystemConfig(key, value));
    });

    it("names the gift of property as the reason and keeps the family out of the download", () => {
        confirmSeparateZeroGifts(families.Money, year);
        cy.visit(`${statements}?template=canadian`);
        cy.get("#calendarYear").clear().type(String(year));
        cy.get("#canadianFamily").select(Object.values(families).map(String));
        cy.get("#canadianReview").click();

        cy.get("#canadianBlocked").should("contain", "1 family cannot get a receipt yet");
        family("Property").find(".alert-danger")
            .should("contain", "Gift of property: official receipts for gifts in kind are not supported yet.");
        family("Property").find('input[name="family[]"]').should("be.disabled").and("not.be.checked");
        family("Property").find("[data-gift-list] summary").invoke("text").should("match", /^1 gift totaling \$\s?45\.00, plus 1 gift in kind \(estimate \$\s?200\.00\)$/);
        family("Property").find("[data-gift-list] summary").click();
        family("Property").find("tr[data-gift-row]").should("have.length", 2);
        family("Property").contains("tr[data-gift-row]", "Gift in kind").should("contain", "Winter coats").invoke("text").should("match", /200\.00 \(giver's estimate\)/);
        family("Property").contains("tr[data-gift-row]", "Cash").should("contain", "45.00").and("not.contain", "estimate");
        family("Money").find("[data-gift-list] summary").invoke("text").should("match", /^1 gift totaling \$\s?30\.00$/);
        family("Money").find(".alert-danger").should("not.exist");
        family("Money").find('input[name="family[]"]').should("be.enabled");
    });
});
