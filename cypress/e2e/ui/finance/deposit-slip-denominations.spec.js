/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";

describe("Deposit slip counts the coins and bills of the church's currency", () => {
    const keys = ["sChurchCountry", "sCurrencySymbol", "sCurrencyPosition", "sThousandsSeparator", "sDecimalSeparator", "bDisplayBillCounts"];
    const original = {};
    let depositId;

    const slipText = () =>
        cy
            .request({ url: `/api/deposits/${depositId}/pdf`, encoding: "binary" })
            .then((response) => pdfText(response.body))
            .then((lines) => lines.join("\n"));

    before(() => {
        cy.setupAdminSession();
        keys.forEach((key) => cy.getSystemConfig(key).then((value) => { original[key] = value; }));
        cy.request("POST", "/api/deposits", {
            depositType: "Bank", depositComment: "Denomination rows", depositDate: "2025-10-25",
        }).its("body.Id").then((id) => {
            depositId = id;
            cy.request("POST", "/api/payments/pledges", {
                type: "Payment", iMethod: "CASH", Date: "2025-10-25", FamilyID: "3", FYID: 29,
                tScanString: "", DepositID: id,
                FundSplit: JSON.stringify([{ FundID: "1", Amount: 42, NonDeductible: 0, Comment: "Cash count" }]),
            });
        });
    });

    beforeEach(() => {
        cy.setupAdminSession();
        cy.setSystemConfig("bDisplayBillCounts", "1");
    });

    after(() => {
        cy.setupAdminSession();
        cy.request("DELETE", `/api/deposits/${depositId}`);
        keys.forEach((key) => cy.restoreSystemConfig(key, original[key]));
    });

    const configure = (settings) => Object.entries(settings).forEach(([key, value]) => cy.setSystemConfig(key, value));

    it("prints US coins and bills for a dollar church", () => {
        cy.setSystemConfig("sChurchCountry", "United States");
        cy.setSystemConfig("sCurrencySymbol", "$");
        cy.setSystemConfig("sCurrencyPosition", "before");
        cy.setSystemConfig("sThousandsSeparator", ",");
        cy.setSystemConfig("sDecimalSeparator", ".");
        slipText().then((text) => {
            expect(text).to.match(/\$\s0\.25(?!\d)/);
            expect(text).to.match(/\$\s2(?![\d.,])/);
            expect(text).not.to.match(/\$\s0\.20(?!\d)/);
            expect(text).to.match(/\$\s42\.00/);
        });
    });

    it("prints euro coins and bills, keeping the deposit total", () => {
        cy.setSystemConfig("sCurrencySymbol", "€");
        cy.setSystemConfig("sCurrencyPosition", "after");
        cy.setSystemConfig("sThousandsSeparator", ".");
        cy.setSystemConfig("sDecimalSeparator", ",");
        slipText().then((text) => {
            expect(text).to.match(/(?<![\d,])0,02\s€/);
            expect(text).to.match(/(?<![\d,])0,20\s€/);
            expect(text).to.match(/(?<![\d,])2,00\s€/);
            expect(text).to.match(/(?<![\d,])200\s€/);
            expect(text).not.to.match(/(?<![\d,])0,25\s€/);
            expect(text).to.match(/(?<![\d,])42,00\s€/);
        });
    });

    it("prints yen coins, notes and totals without decimals", () => {
        configure({ sChurchCountry: "Japan", sCurrencySymbol: "¥", sCurrencyPosition: "before", sThousandsSeparator: ",", sDecimalSeparator: "." });
        slipText().then((text) => {
            expect(text).to.match(/¥\s1\n/);
            expect(text).to.match(/¥\s500\n/);
            expect(text).to.match(/¥\s2,000\n/);
            expect(text).to.match(/¥\s10,000\n/);
            expect(text).to.match(/¥\s42\n/);
            expect(text).not.to.match(/¥\s[\d,]+\.\d/);
        });
    });

    it("reads a bare kr as Swedish kronor for a church in Sweden", () => {
        configure({ sChurchCountry: "Sweden", sCurrencySymbol: "kr", sCurrencyPosition: "after", sThousandsSeparator: ".", sDecimalSeparator: "," });
        slipText().then((text) => {
            expect(text).to.match(/(?<![\d,.])1,00\skr/);
            expect(text).to.match(/(?<![\d,.])10,00\skr/);
            expect(text).to.match(/(?<![\d,.])1\.000\skr/);
            expect(text).not.to.match(/(?<![\d,.])0,50\skr/);
            expect(text).to.match(/(?<![\d,.])42,00\skr/);
        });
    });
});
