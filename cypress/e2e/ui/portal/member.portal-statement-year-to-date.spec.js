/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";
import { churchToday, isCurrentYearInProgress } from "../../../support/statement-period";
import { absoluteUrl } from "../../../support/urls";

// In the Campbell family (1) Alice (901) is head of household and Darren (4) is another relative.
// On December 31 "tomorrow" is next year and the statements read as completed.
describe("Member Portal statements for the year in progress", () => {
    const MONTHS = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
    const stamp = Date.now();
    const fund = { name: `YTD Spec ${stamp}` };
    const createdKeys = [];
    const saved = {};
    const dates = {};

    const longDate = (iso) => `${MONTHS[Number(iso.slice(5, 7)) - 1]} ${iso.slice(8, 10)} ${iso.slice(0, 4)}`;
    const shiftDays = (iso, days) => {
        const date = new Date(`${iso}T12:00:00Z`);
        date.setUTCDate(date.getUTCDate() + days);
        return date.toISOString().slice(0, 10);
    };
    const recordPayment = (giver, amount, date) =>
        cy
            .makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                {
                    type: "Payment",
                    iMethod: "CASH",
                    Date: date,
                    FundSplit: JSON.stringify([{ FundID: String(fund.id), Amount: amount, NonDeductible: 0, Comment: "" }]),
                    ...giver,
                },
                200,
            )
            .then(({ body }) => createdKeys.push(body.groupKey));
    const pdfAt = (path) =>
        cy.request({ url: absoluteUrl(path), encoding: "binary" }).then((response) => {
            expect(response.headers["content-type"]).to.contain("application/pdf");
            return pdfText(response.body).then((lines) => lines.join(" "));
        });
    const statusOf = (path) => cy.request({ url: absoluteUrl(path), failOnStatusCode: false }).its("status");

    before(() => {
        cy.getSystemConfig("bPortalShowGiving").then((value) => {
            saved.bPortalShowGiving = value;
        });
        cy.setSystemConfig("bPortalShowGiving", "1");
        cy.useChurchTimeZone();
        cy.getSystemConfig("sTimeZone").then((timeZone) => {
            dates.today = churchToday(timeZone);
            dates.year = Number(dates.today.slice(0, 4));
            dates.inProgress = isCurrentYearInProgress(dates.today);
            dates.tomorrow = shiftDays(dates.today, 1);
            dates.nextYear = `${dates.year + 1}-06-15`;
        });
        cy.makePrivateAdminAPICall("POST", "/finance/api/funds", { name: fund.name }, 201).then(({ body }) => {
            fund.id = body.fund.id;
            recordPayment({ FamilyID: 1 }, 41.37, dates.today);
            recordPayment({ FamilyID: 1 }, 43.59, dates.tomorrow);
            recordPayment({ PersonID: 4 }, 17.23, dates.today);
            recordPayment({ PersonID: 4 }, 19.81, dates.nextYear);
        });
    });

    after(() => {
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
        cy.then(() => cy.makePrivateAdminAPICall("DELETE", `/finance/api/funds/${fund.id}`, null, [200, 404]));
        cy.restoreSystemConfig("bPortalShowGiving", saved.bPortalShowGiving);
    });

    it("opens My Giving on the previous year and marks a year in progress", () => {
        cy.signInAsMember(901);
        cy.visit("/portal/giving");
        cy.get("#history-year option:selected").should("have.value", String(dates.year - 1));
        cy.get(`#history-year option[value="${dates.year}"]`)
            .should("contain.text", String(dates.year))
            .and(dates.inProgress ? "contain.text" : "not.contain.text", "year to date");
        cy.get(`#history-year option[value="${dates.year - 1}"]`).should("not.contain.text", "year to date");
    });

    it("titles this year's household statement for how far the year has run and leaves out later gifts", () => {
        cy.signInAsMember(901);
        cy.visit(`/portal/giving?year=${dates.year}`);
        cy.get('[data-cy="giving-history"]').should("contain", "41.37").and("not.contain", "43.59");
        pdfAt(`/portal/giving/statement?year=${dates.year}`).then((text) => {
            const start = `${dates.year}-01-01`;
            const yearEnd = `through ${longDate(`${dates.year}-12-31`)}`;
            if (dates.inProgress) {
                const range = start === dates.today ? longDate(dates.today) : `${longDate(start)} through ${longDate(dates.today)}`;
                expect(text).to.contain(`Year-to-date giving statement as of ${longDate(dates.today)}`);
                expect(text).to.contain(range).and.not.contain(yearEnd);
            } else {
                expect(text).to.contain("Giving Statement").and.contain(`${longDate(start)} ${yearEnd}`).and.not.contain("Year-to-date");
            }
            expect(text).to.contain("41.37").and.not.contain("43.59");
        });
    });

    it("titles a member's own giving summary for how far the year has run", () => {
        cy.signInAsMember(4);
        pdfAt(`/portal/giving/${dates.year}/statement`).then((text) => {
            expect(text).to.contain(
                dates.inProgress
                    ? `Year-to-date giving summary as of ${longDate(dates.today)} (not a tax statement)`
                    : "Giving summary (not a tax statement)",
            );
            expect(text).to.contain("17.23").and.not.contain("19.81");
        });
    });

    it("refuses statements for a year that has not started", () => {
        cy.signInAsMember(4);
        cy.visit("/portal/giving");
        cy.get(`#history-year option[value="${dates.year + 1}"]`).should("not.exist");
        statusOf(`/portal/giving/${dates.year + 1}/statement`).should("eq", 404);
        cy.clearCookies();
        cy.signInAsMember(901);
        statusOf(`/portal/giving/statement?year=${dates.year + 1}`).should("eq", 404);
    });
});
