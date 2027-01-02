/// <reference types="cypress" />

import { confirmSeparateZeroGifts } from "../../../support/canadian-gift-review";

const statements = "/finance/reports/giving-statements";
const register = "/finance/receipts";
const year = 2023;
const largestPage = 100;

describe("Treasurer issues Canadian receipts for a large church one page at a time", () => {
    const settings = {
        sChurchCountry: "CA",
        sCharityLegalName: "Sample Canadian Charity",
        sCharityRegisteredAddress: "456 Sample Street\nOttawa ON K1A 0A1\nCanada",
        sCharityRegistrationNumber: "123456789RR0001",
        sReceiptIssueLocality: "Ottawa",
        sTaxSigner: "Authorized Treasurer",
        sCurrencySymbol: "$",
        sCanadianReceiptArchivePath: "/tmp/churchcrm-receipt-archive-cypress",
    };
    const saved = {};
    const paymentKeys = [];
    const familyIds = [];
    const signature = "iVBORw0KGgoAAAANSUhEUgAAAHgAAAAoCAIAAAC6iKlyAAAAUklEQVR42u3QQQ0AAAgEoOtjJhsZ2hbOBxsJSPVwIApEi0a0aNEWRItGtGjRFkSLRrRo0YgWjWjRohEtGtGiRSNaNKJFi0a0aESLFo1o0Yj+ZwGy/zgts+HrHQAAAABJRU5ErkJggg==";
    const run = `${Date.now()}`.slice(-6);

    const reviewSelection = () => {
        cy.visit(`${statements}?template=canadian`);
        cy.get("#calendarYear").clear().type(String(year));
        cy.get("#canadianFamily").select(familyIds.map(String));
        cy.get("#canadianReview").click();
    };
    const confirmPage = () => {
        cy.get('#canadianReportForm select[name^="mixedDonors"]').each(($select) => cy.wrap($select).select("no"));
        cy.get('#canadianReportForm input[name^="donorVerified"]').check();
        ["signerAuthorized", "monetaryOnly", "receivedDatesVerified"].forEach((name) => cy.get(`#canadianReportForm input[name="${name}"]`).check());
    };
    const pageIsBlank = () => {
        cy.get('#canadianReportForm input[name^="donorVerified"]').should("not.be.checked");
        cy.get('#canadianReportForm select[name^="mixedDonors"]').should("have.value", "");
        [...["signerAuthorized", "monetaryOnly", "receivedDatesVerified"], "includeMemo"].forEach((name) => cy.get(`#canadianReportForm input[name="${name}"]`).should("not.be.checked"));
    };
    const familiesOnPage = () =>
        cy.get("#canadianReportForm fieldset[data-family-id]").then(($sets) => Array.from($sets, (set) => Number(set.dataset.familyId)));

    before(() => {
        cy.getSystemConfig("iCanadianReceiptPageSize").then((old) => { saved.iCanadianReceiptPageSize = old; });
        Object.entries(settings).forEach(([key, value]) => {
            cy.getSystemConfig(key).then((old) => { saved[key] = old; });
            cy.setSystemConfig(key, value);
        });
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/tax-signature", { imgBase64: `data:image/png;base64,${signature}` }, 200);
        Cypress._.times(3, (index) => {
            const name = `Pages${run}x${index}`;
            cy.makePrivateAdminAPICall("POST", "/api/families", {
                family: { name, address1: `${index + 1} rue Exemple`, city: "Montréal", state: "QC", zip: "H2X 1Y4", country: "CA" },
                members: [{ firstName: "Donor", roleId: 1, gender: 2 }],
            }, 201).then(({ body }) => {
                familyIds.push(body.family.id);
                cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                    type: "Payment", iMethod: "CASH", FYID: 28, FamilyID: String(body.family.id), Date: `${year}-03-01`,
                    FundSplit: JSON.stringify([{ FundID: "1", Amount: 10 + index, NonDeductible: 0 }]),
                }, 200).then(({ body: payment }) => paymentKeys.push(payment.groupKey));
            });
        });
        cy.adminRequestLogin();
        cy.request(register).then(({ body: page }) => cy.request({
            method: "POST", url: `${register}/reconcile`, form: true,
            body: { year: String(year), acknowledge: "1", csrf_token: page.match(/name="csrf_token" value="([^"]+)"/)[1] },
        }));
    });
    beforeEach(() => {
        cy.adminRequestLogin();
        cy.then(() => familyIds.forEach((id) => confirmSeparateZeroGifts(id, year)));
    });
    after(() => {
        cy.adminRequestLogin();
        paymentKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404]));
        if (familyIds.length) cy.cleanupFamilies(familyIds);
        cy.makePrivateAdminAPICall("DELETE", "/admin/api/system/tax-signature", null, 200);
        Object.entries(saved).forEach(([key, value]) => cy.restoreSystemConfig(key, value));
    });

    it("sets the page size, issues every family across two pages, and shows issued families as done", () => {
        cy.visit("/finance/statements/settings");
        cy.intercept("POST", "**/finance/api/config/iCanadianReceiptPageSize").as("savePageSize");
        cy.get("#statementTax input[name='iCanadianReceiptPageSize']").should("not.be.disabled").clear().type("2").blur();
        cy.wait("@savePageSize").its("response.statusCode").should("eq", 200);

        cy.intercept("POST", "**/finance/reports/giving-statements*").as("firstReview");
        reviewSelection();
        cy.wait("@firstReview").its("request.body").should("match", /(^|&)selection=\d+%2C\d+%2C\d+(&|$)/).and("not.include", "family%5B%5D");
        cy.get("#canadianPageLabel").should("have.text", "Page 1 of 2");
        cy.get('#canadianReportForm input[name="selection"]').invoke("val").then((value) => {
            const selection = String(value).split(",").map(Number);
            expect([...selection].sort()).to.deep.eq([...familyIds].sort());
            familiesOnPage().should("deep.eq", selection.slice(0, 2));
            cy.wrap(selection).as("selection");
        });
        confirmPage();
        cy.get('#canadianReportForm input[name="includeMemo"]').check();
        cy.get("#canadianNextPage").click();
        cy.get("#canadianPageLabel").should("have.text", "Page 2 of 2");
        pageIsBlank();
        cy.get("#canadianPreviousPage").click();
        cy.get("#canadianPageLabel").should("have.text", "Page 1 of 2");
        pageIsBlank();
        confirmPage();
        // Every family adds the same few fields and the selection is one value, so even the largest page stays under PHP's max_input_vars (1000).
        cy.get("#canadianReportForm").then(($form) => {
            const fields = Array.from(new FormData($form[0]).keys());
            const perFamily = fields.filter((key) => /\[\d+\]$/.test(key) || key === "family[]").length / 2;
            expect(fields.filter((key) => key === "selection")).to.have.length(1);
            expect(fields.length - 2 * perFamily + largestPage * perFamily).to.be.lessThan(1000);
        });
        cy.get("#canadianIssue").click();

        cy.get("#issueSummary").should("contain", `2 of 2 receipts issued for ${year}.`);
        cy.get('#issueResults tr[data-ok="1"]').should("have.length", 2);
        cy.get("#issuedPageLabel").should("have.text", "Page 1 of 2");
        cy.setSystemConfig("iCanadianReceiptPageSize", "3");
        cy.get("#reviewNextPage").click();

        cy.get("#canadianPageLabel").should("have.text", "Page 2 of 2");
        cy.get("@selection").then((selection) => {
            familiesOnPage().should("deep.eq", [selection[2]]);
            cy.get(`[name="donorNames[${selection[2]}]"]`).should("have.value", `Donor Pages${run}x${familyIds.indexOf(selection[2])}`);
        });
        confirmPage();
        cy.get("#canadianIssue").click();

        cy.get("#issueSummary").should("contain", `1 of 1 receipts issued for ${year}.`);
        cy.get("#reviewNextPage").should("not.exist");
        cy.setSystemConfig("iCanadianReceiptPageSize", "2");
        cy.get("@selection").then((selection) => cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment", iMethod: "CASH", FYID: 28, FamilyID: String(selection[0]), Date: `${year}-04-01`,
            FundSplit: JSON.stringify([{ FundID: "1", Amount: 5, NonDeductible: 0 }]),
        }, 200)).then(({ body: payment }) => paymentKeys.push(payment.groupKey));

        reviewSelection();
        cy.get('#canadianReportForm fieldset[data-issued="1"]').should("have.length", 2).and("contain", "Receipt No.");
        cy.get("@selection").then((selection) => {
            cy.get(`#canadianReportForm fieldset[data-family-id="${selection[0]}"] [data-gifts-changed]`).should("contain", "replace that receipt");
            cy.get(`#canadianReportForm fieldset[data-family-id="${selection[1]}"] [data-gifts-changed]`).should("not.exist");
        });
        cy.get('#canadianReportForm input[name="family[]"]').should("not.exist");
        cy.get("#canadianBlocked").should("not.exist");
        cy.get("#canadianIssue").should("be.disabled");
        cy.get("#canadianNextPage").click();
        cy.get("#canadianPageLabel").should("have.text", "Page 2 of 2");
        cy.get('#canadianReportForm fieldset[data-issued="1"]').should("have.length", 1);
        cy.get("#canadianPreviousPage").click();
        cy.get("#canadianPageLabel").should("have.text", "Page 1 of 2");

        cy.request(`${register}?year=${year}`).then(({ body }) => {
            familyIds.forEach((id) => expect(String(body)).to.include(`${year}-F${id}`));
        });
    });
});
