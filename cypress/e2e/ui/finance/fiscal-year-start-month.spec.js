/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";
import { absoluteUrl } from "../../../support/urls";

/**
 * A non-January fiscal year must not change the period a giving statement covers unless the
 * church asks for it (#13184). Donors file taxes on the calendar year, so statements default to
 * January 1 – December 31 (sGivingStatementPeriod = calendar) on every path: Year-End Giving, the
 * family profile, the emailed statement and the Member Portal. Fiscal-year statements stay
 * available (sGivingStatementPeriod = fiscal). Seed family 20 (Black, member 100) has a June 2017
 * gift and March 2018 gifts.
 *
 * January start, year 2018:            2018-01-01 to 2018-12-31 — March in, June out.
 * July start, calendar year 2018:      2018-01-01 to 2018-12-31 — March in, June out.
 * July start, calendar year 2017:      2017-01-01 to 2017-12-31 — June in, March out.
 * July start, fiscal year 2018:        2017-07-01 to 2018-06-30 — March in, June out.
 * July start, fiscal year 2017:        2016-07-01 to 2017-06-30 — June in, March out.
 */

const statement = (year, familyId = 20) =>
    cy
        .request({
            url: "/finance/reports/giving-statements/download",
            qs: { familyId, year },
            encoding: "binary",
        })
        .then((response) => {
            expect(response.status).to.eq(200);
            expect(response.headers["content-type"]).to.include("application/pdf");
            return pdfText(response.body).then((lines) => ({ response, text: lines.join("\n") }));
        });

// The portal link is a browser path that already includes the install root.
const portalStatement = (year) => {
    cy.visit(`/portal/giving?year=${year}`);
    return cy.get('[data-cy="household-statement"]').then((link) => {
        const href = link.attr("href");
        expect(href).to.match(new RegExp(`/portal/giving/statement\\?year=${year}$`));
        const root = new URL(Cypress.config("baseUrl")).pathname.replace(/\/+$/, "");
        const path = root && href.startsWith(`${root}/`) ? href.slice(root.length) : href;
        return cy.request({ url: absoluteUrl(path), encoding: "binary" }).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.headers["content-type"]).to.include("application/pdf");
            return pdfText(response.body).then((lines) => lines.join("\n"));
        });
    });
};

const mailpit = (path) => cy.request(`${Cypress.mailpitUrl()}/api/v1/${path}`);

// The first giving statement email that was not in the inbox before, with its PDF text.
const newStatementEmail = (knownIds, attemptsLeft = 20) =>
    mailpit("messages?limit=200").then(({ body }) => {
        const message = body.messages.find((entry) => !knownIds.includes(entry.ID) && entry.Subject.includes("Giving Statement"));
        if (!message) {
            expect(attemptsLeft, "new giving statement email").to.be.greaterThan(0);
            cy.wait(500);
            return newStatementEmail(knownIds, attemptsLeft - 1);
        }
        return mailpit(`message/${message.ID}`).then(({ body: full }) => {
            const pdf = full.Attachments.find((part) => part.ContentType === "application/pdf");
            expect(pdf, "PDF attachment").to.exist;
            return cy
                .request({ url: `${Cypress.mailpitUrl()}/api/v1/message/${message.ID}/part/${pdf.PartID}`, encoding: "binary" })
                .then((part) => pdfText(part.body))
                .then((lines) => ({ subject: full.Subject, text: full.Text, pdf: lines.join("\n") }));
        });
    });

const emailStatement = (year, familyId = 20) =>
    mailpit("messages?limit=200").then(({ body }) => {
        const knownIds = body.messages.map((message) => message.ID);
        cy.visit(`/people/family/${familyId}`);
        cy.get('form[action$="/giving-statements/email"]')
            .filter(`:has(input[name="year"][value="${year}"])`)
            .find('input[name="csrf_token"]')
            .invoke("val")
            .then((token) => {
                cy.request({
                    method: "POST",
                    url: "/finance/reports/giving-statements/email",
                    form: true,
                    body: { familyId, year, csrf_token: token },
                    followRedirect: false,
                }).then((response) => {
                    expect(response.status).to.eq(302);
                    expect(response.headers.location).to.include(`TaxEmailSent=${year}`);
                });
            });
        return newStatementEmail(knownIds);
    });

const setConfig = (name, value) => {
    cy.setupAdminSession();
    cy.makePrivateAdminAPICall("POST", `admin/api/system/config/${name}`, { value: String(value) }, 200);
    cy.getSystemConfig(name).should("eq", String(value));
};

describe("Giving statements follow the statement period, not only the fiscal year", () => {
    const original = {};
    const keys = ["iFYMonth", "sGivingStatementPeriod"];

    before(() => {
        cy.setupAdminSession();
        keys.forEach((key) =>
            cy.getSystemConfig(key).then((value) => {
                original[key] = value;
            }),
        );
    });

    after(() => {
        cy.setupAdminSession();
        keys.forEach((key) => cy.restoreSystemConfig(key, original[key]));
    });

    it("a January start keeps 2018 as the calendar year", () => {
        setConfig("iFYMonth", 1);
        setConfig("sGivingStatementPeriod", "calendar");

        cy.visit("/finance/reports");
        cy.contains("Your fiscal year starts in January").should("be.visible");

        cy.visit("/people/family/20");
        cy.contains("button", "Finance").click();
        cy.contains("Print 2018 Giving Statement").should("be.visible");

        statement(2018).then(({ text, response }) => {
            expect(text).to.include("March 04 2018");
            expect(text).not.to.include("June 11 2017");
            expect(text).to.include("January 01 2018 through December 31 2018");
            expect(response.headers["content-disposition"]).to.include("2018");
        });
    });

    it("statements default to the calendar tax year", () => {
        cy.setupAdminSession();
        cy.restoreSystemConfig("sGivingStatementPeriod", "calendar");
        cy.visit("/finance/statements/settings");
        cy.contains("Statement year").should("be.visible");
        cy.getSystemConfig("sGivingStatementPeriod").should("eq", "calendar");
    });

    describe("a July fiscal year", () => {
        it("staff statements cover January 1 – December 31 of the tax year by default", () => {
            setConfig("iFYMonth", 7);
            setConfig("sGivingStatementPeriod", "calendar");

            // The rest of Finance still follows the fiscal year.
            cy.visit("/finance/reports");
            cy.contains("Your fiscal year starts in July").should("be.visible");

            cy.visit("/finance/reports/year-end?year=2018");
            cy.get("#yearForm").should("contain.text", "Statement Year").and("contain.text", "2018 · 2018-01-01 – 2018-12-31");
            cy.get("#fiscalYearNote").should("not.exist");
            cy.get("#yearPdf").should("have.attr", "href").and("include", "DateStart=2018-01-01").and("include", "DateEnd=2018-12-31");

            cy.visit("/people/family/20");
            cy.contains("button", "Finance").click();
            cy.contains("Print 2018 Giving Statement").should("be.visible");
            cy.contains("Print 2017 Giving Statement").should("be.visible");
            cy.contains("Email 2018 Giving Statement").should("exist");
            cy.contains("Print 2017/18 Giving Statement").should("not.exist");

            statement(2018).then(({ text, response }) => {
                expect(text).to.include("March 04 2018");
                expect(text).not.to.include("June 11 2017");
                expect(text).to.include("January 01 2018 through December 31 2018");
                expect(response.headers["content-disposition"]).to.include("2018");
            });

            statement(2017).then(({ text }) => {
                expect(text).to.include("June 11 2017");
                expect(text).not.to.include("March 04 2018");
                expect(text).to.include("January 01 2017 through December 31 2017");
            });
        });

        it("the emailed statement names and covers the calendar tax year", () => {
            setConfig("iFYMonth", 7);
            setConfig("sGivingStatementPeriod", "calendar");
            emailStatement(2018).then(({ subject, text, pdf }) => {
                expect(subject).to.eq("2018 Giving Statement");
                expect(text).to.include("your 2018 giving statement");
                expect(pdf).to.include("January 01 2018 through December 31 2018");
                expect(pdf).to.include("March 04 2018");
                expect(pdf).not.to.include("June 11 2017");
            });
        });

        it("a member downloads a January 1 – December 31 statement from the portal", () => {
            setConfig("iFYMonth", 7);
            setConfig("sGivingStatementPeriod", "calendar");

            cy.signInAsMember(100);
            cy.visit("/portal/giving");
            cy.get('#history-year option[value="2018"]').should("have.text", "2018");
            cy.get('#history-year option[value="2017"]').should("have.text", "2017");

            portalStatement(2018).then((text) => {
                expect(text).to.include("January 01 2018 through December 31 2018");
                expect(text).to.include("March 04 2018");
                expect(text).not.to.include("June 11 2017");
            });
            portalStatement(2017).then((text) => {
                expect(text).to.include("January 01 2017 through December 31 2017");
                expect(text).to.include("June 11 2017");
                expect(text).not.to.include("March 04 2018");
            });
        });

        it("fiscal-year statements stay available and are labelled 2017/18", () => {
            setConfig("iFYMonth", 7);
            setConfig("sGivingStatementPeriod", "fiscal");

            cy.visit("/finance/reports/year-end?year=2018");
            cy.get("#yearForm").should("contain.text", "Church Fiscal Year").and("contain.text", "2017/18 · 2017-07-01 – 2018-06-30");
            cy.get("#fiscalYearNote").should("be.visible");

            cy.visit("/people/family/20");
            cy.contains("button", "Finance").click();
            cy.contains("Print 2017/18 Giving Statement").should("be.visible");
            cy.contains("Print 2016/17 Giving Statement").should("be.visible");

            statement(2018).then(({ text, response }) => {
                expect(text).to.include("March 04 2018");
                expect(text).not.to.include("June 11 2017");
                expect(text).to.include("July 01 2017 through June 30 2018");
                expect(response.headers["content-disposition"]).to.include("2018");
            });

            statement(2017).then(({ text }) => {
                expect(text).to.include("June 11 2017");
                expect(text).not.to.include("March 04 2018");
                expect(text).to.include("July 01 2016 through June 30 2017");
            });

            cy.signInAsMember(100);
            cy.visit("/portal/giving");
            cy.get('#history-year option[value="2018"]').should("have.text", "2017/18");
            cy.get('#history-year option[value="2017"]').should("have.text", "2016/17");
            portalStatement(2018).then((text) => {
                expect(text).to.include("July 01 2017 through June 30 2018");
                expect(text).to.include("March 04 2018");
                expect(text).not.to.include("June 11 2017");
            });
        });
    });
});
