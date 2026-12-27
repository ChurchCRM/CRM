/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";
import { churchToday, isCurrentYearInProgress } from "../../../support/statement-period";

// Seed families 7 (Stewart) and 5 have no gifts this year; family 7 has one member, Alvin Stewart.
// On December 31 "tomorrow" is next year and the statements read as completed.
describe("Staff statements for the year in progress", () => {
    const MONTHS = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
    const download = "/finance/reports/giving-statements/download";
    const familyId = 7;
    const laterOnlyFamilyId = 5;
    const groupKeys = [];
    const depositIds = [];
    const dates = {};
    const mailpit = (path) => cy.request(`${Cypress.mailpitUrl()}/api/v1/${path}`);

    const longDate = (iso) => `${MONTHS[Number(iso.slice(5, 7)) - 1]} ${iso.slice(8, 10)} ${iso.slice(0, 4)}`;
    const shiftDays = (iso, days) => {
        const date = new Date(`${iso}T12:00:00Z`);
        date.setUTCDate(date.getUTCDate() + days);
        return date.toISOString().slice(0, 10);
    };
    const recordPayment = (amount, date, depositId = null, family = familyId) =>
        cy
            .makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                {
                    type: "Payment",
                    iMethod: "CASH",
                    Date: date,
                    FamilyID: String(family),
                    FundSplit: JSON.stringify([{ FundID: "1", Amount: amount, NonDeductible: 0, Comment: "" }]),
                    ...(depositId ? { DepositID: depositId } : {}),
                },
                200,
            )
            .then(({ body }) => groupKeys.push(body.groupKey));
    const createDeposit = (date) =>
        cy
            .makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: "Year to date", depositDate: date }, 200)
            .then(({ body }) => {
                depositIds.push(body.Id);
                return body.Id;
            });
    const newStatementEmail = (knownIds, attemptsLeft = 20) =>
        mailpit("messages?limit=200").then(({ body }) => {
            const message = body.messages.find((entry) => !knownIds.includes(entry.ID) && entry.Subject.includes("Giving Statement"));
            if (!message) {
                expect(attemptsLeft, "new giving statement email").to.be.greaterThan(0);
                cy.wait(500);
                return newStatementEmail(knownIds, attemptsLeft - 1);
            }
            return mailpit(`message/${message.ID}`).its("body");
        });

    before(() => {
        cy.useChurchTimeZone();
        cy.getSystemConfig("sTimeZone").then((timeZone) => {
            dates.today = churchToday(timeZone);
            dates.year = Number(dates.today.slice(0, 4));
            dates.inProgress = isCurrentYearInProgress(dates.today);
            recordPayment(21, dates.today);
            recordPayment(23, shiftDays(dates.today, 1));
            recordPayment(25, `${dates.year - 1}-06-15`);
            recordPayment(27, `${dates.year + 1}-06-15`);
            createDeposit(dates.today).then((depositId) => {
                recordPayment(33, dates.today, depositId);
                recordPayment(29, shiftDays(dates.today, 1), depositId);
            });
            createDeposit(shiftDays(dates.today, 1)).then((depositId) => recordPayment(31, dates.today, depositId));
            recordPayment(35, shiftDays(dates.today, 1), null, laterOnlyFamilyId);
        });
    });

    after(() => {
        cy.then(() => groupKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404])));
        cy.then(() => depositIds.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404])));
    });

    beforeEach(() => cy.setupAdminSession());

    const openDepositCount = () => {
        cy.visit(`/finance/reports/year-end?year=${dates.year}`);
        return cy
            .contains(/open deposits are dated in this year or hold its gifts|Every deposit dated in this year or holding its gifts is closed/)
            .invoke("text")
            .then((text) => Number(text.match(/(\d+) open deposits/)?.[1] ?? 0));
    };

    it("titles this year's statement PDF for how far the year has run and leaves out later gifts", () => {
        cy.request({ url: `${download}?familyId=${familyId}&year=${dates.year}`, encoding: "binary" }).then((response) => {
            expect(response.headers["content-type"]).to.include("application/pdf");
            return pdfText(response.body).then((lines) => {
                const text = lines.join(" ");
                const yearEnd = `through ${longDate(`${dates.year}-12-31`)}`;
                if (dates.inProgress) {
                    expect(text).to.contain(`Year-to-date giving statement as of ${longDate(dates.today)}`).and.not.contain(yearEnd);
                } else {
                    expect(text).to.contain("Giving Statement").and.contain(yearEnd).and.not.contain("Year-to-date");
                }
                expect(text).to.contain("21.00").and.not.contain("23.00");
            });
        });
    });

    it("names this year's CSV for how far the year has run and leaves out later gifts", () => {
        cy.request(`${download}?familyId=${familyId}&year=${dates.year}&output=csv`).then((response) => {
            expect(response.headers["content-type"]).to.include("text/csv");
            const disposition = response.headers["content-disposition"];
            expect(disposition).to.contain("GivingStatement");
            expect(disposition.includes("YearToDate"), disposition).to.eq(dates.inProgress);
            expect(response.body).to.contain(dates.today).and.not.contain(shiftDays(dates.today, 1));
        });
    });

    it("leaves a later-dated gift off a Deposit Date run even when its deposit is dated today", () => {
        cy.request(`${download}?familyId=${familyId}&year=${dates.year}&datetype=Deposit&output=csv`).then((response) => {
            expect(response.body).to.contain(dates.today).and.not.contain(shiftDays(dates.today, 1));
        });
    });

    it("leaves a later-dated gift off a Deposit Date run that ends today", () => {
        cy.request(`${download}?familyId=${familyId}&DateStart=${dates.year}-01-01&DateEnd=${dates.today}&datetype=Deposit&output=csv`).then((response) => {
            expect(response.body).to.contain(dates.today).and.not.contain(shiftDays(dates.today, 1));
        });
    });

    it("warns that a Deposit Date run leaves out a gift through today on a deposit dated after today", () => {
        cy.request(`${download.replace("/download", "/preview")}?familyId=${familyId}&year=${dates.year}&datetype=Deposit`).then(({ body }) => {
            expect(body.undepositedWarning).to.contain("on a deposit dated outside this period").and.contain("31.00");
        });
    });

    it("refuses a statement for a year that has not started", () => {
        cy.request({ url: `${download}?familyId=${familyId}&year=${dates.year + 1}`, followRedirect: false }).then((response) => {
            expect(response.status).to.eq(302);
            expect(response.headers["content-type"] ?? "").not.to.include("application/pdf");
            expect(response.headers.location).to.include("/finance/reports/giving-statements?");
        });
    });

    it("offers no later year on the family profile or on Year-End Giving, and marks this year", () => {
        cy.visit(`/people/family/${familyId}`);
        cy.get(`a[href*="giving-statements/download?familyId=${familyId}&year=${dates.year}"]`).should("exist");
        cy.get(`a[href*="year=${dates.year + 1}"]`).should("not.exist");
        cy.visit("/finance/reports/year-end");
        cy.get(`#year option[value="${dates.year + 1}"]`).should("not.exist");
        cy.get(`#year option[value="${dates.year}"]`).should("have.text", dates.inProgress ? `${dates.year} (year to date)` : String(dates.year));
    });

    it("offers no statement year on the family profile for a family whose only gift this year is dated after today", () => {
        cy.visit(`/people/family/${laterOnlyFamilyId}`);
        cy.get(`a[href*="giving-statements/download?familyId=${laterOnlyFamilyId}&year=${dates.year}"]`).should("not.exist");
    });

    it("counts an open deposit dated after today on Year-End Giving when it holds a gift dated through today", () => {
        // Holds no gifts, so neither page counts it.
        createDeposit(shiftDays(dates.today, 1));
        createDeposit(shiftDays(dates.today, 1)).then((depositId) =>
            recordPayment(37, dates.today, depositId).then(() => {
                const giftKey = groupKeys.at(-1);
                openDepositCount().then((withGift) => {
                    expect(withGift).to.be.greaterThan(0);
                    cy.visit("/finance/");
                    cy.get("#year-end-entry").contains(new RegExp(`: ${withGift} deposits? (is|are) still open`));
                    cy.makePrivateAdminAPICall("DELETE", `/api/payments/${giftKey}`, null, 200);
                    openDepositCount().should("equal", withGift - 1);
                    cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, 200);
                });
            }),
        );
    });

    it("emails this year's statement worded for how far the year has run", () => {
        mailpit("messages?limit=200").then(({ body }) => {
            const knownIds = body.messages.map((message) => message.ID);
            cy.visit(`/people/family/${familyId}`);
            cy.get('form[action$="/giving-statements/email"]')
                .filter(`:has(input[name="year"][value="${dates.year}"])`)
                .find('input[name="csrf_token"]')
                .invoke("val")
                .then((token) => {
                    cy.request({
                        method: "POST",
                        url: "/finance/reports/giving-statements/email",
                        form: true,
                        body: { familyId, year: dates.year, csrf_token: token },
                        followRedirect: false,
                    })
                        .its("headers.location")
                        .should("include", `TaxEmailSent=${dates.year}`);
                });
            newStatementEmail(knownIds).then((message) => {
                if (dates.inProgress) {
                    expect(message.Subject).to.eq(`${dates.year} Year-to-Date Giving Statement`);
                    expect(message.Text).to.contain(`year-to-date giving statement, as of ${longDate(dates.today)}`);
                } else {
                    expect(message.Subject).to.eq(`${dates.year} Giving Statement`);
                    expect(message.Text).to.contain(`your ${dates.year} giving statement from`).and.not.contain("year-to-date");
                }
            });
        });
    });
});
