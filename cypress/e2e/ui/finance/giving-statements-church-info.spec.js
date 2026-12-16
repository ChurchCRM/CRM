/// <reference types="cypress" />

import { absoluteUrl } from "../../../support/urls";

// A statement's letterhead names the church. Seed family 1 (Campbell) has 2018 payments;
// Alice Campbell (901) is its head of household.
describe("Giving statements need the church name and address", () => {
    const saved = {};
    const KEYS = ["sChurchName", "sChurchAddress", "sChurchCity"];
    const period = "DateStart=2018-01-01&DateEnd=2018-12-31&datetype=Payment";
    const blocked = "Statements cannot be generated until the church name is filled in on Church Information.";

    before(() => {
        cy.setupAdminSession();
        KEYS.forEach((name) =>
            cy.getSystemConfig(name).then((value) => {
                saved[name] = value;
            }),
        );
    });

    after(() => {
        cy.setupAdminSession();
        KEYS.forEach((name) => cy.restoreSystemConfig(name, saved[name]));
    });

    describe("with Church Information filled in", () => {
        before(() => {
            cy.setupAdminSession();
            cy.setSystemConfig("sChurchName", "Spec Community Church");
            cy.setSystemConfig("sChurchAddress", "100 Spec Street");
            cy.setSystemConfig("sChurchCity", "Springfield");
        });

        beforeEach(() => cy.setupAdminSession());

        it("Year-End marks Church Information as done and offers the PDF", () => {
            cy.visit("/finance/reports/year-end?year=2018");
            cy.get("#yearChurchInfo").should("contain", "The church name and address are filled in for the statement letterhead.");
            cy.get("#yearChurchNameMissing").should("not.exist");
            cy.get("#yearPdf").should("be.visible");
        });
    });

    describe("with the church address missing", () => {
        before(() => {
            cy.setupAdminSession();
            cy.setSystemConfig("sChurchName", "Spec Community Church");
            cy.setSystemConfig("sChurchAddress", "");
        });

        beforeEach(() => cy.setupAdminSession());

        it("Year-End names the address as missing and still offers the PDF", () => {
            cy.visit("/finance/reports/year-end?year=2018");
            cy.get("#yearChurchInfo").should("contain", "Still missing for the statement letterhead: Church Address.");
            cy.get("#yearChurchInfo a").should("have.attr", "href").and("match", /\/admin\/system\/church-info$/);
            cy.get("#yearPdf").should("be.visible");
        });
    });

    describe("with the church name blank", () => {
        before(() => {
            cy.setupAdminSession();
            cy.setSystemConfig("sChurchName", "");
            cy.setSystemConfig("sChurchAddress", "100 Spec Street");
        });

        // An administrator stays on the setup page until the church has a name; finance staff do not.
        beforeEach(() => cy.setupStandardSession());

        it("Year-End names the church name as missing and offers no PDF", () => {
            cy.visit("/finance/reports/year-end?year=2018");
            cy.get("#yearChurchInfo").should("contain", "Still missing for the statement letterhead: Church Name.");
            cy.get("#yearChurchNameMissing").should("contain", blocked);
            cy.get("#yearPdf").should("not.exist");
            cy.get("#yearCsv").should("be.visible");
        });

        it("the statement download returns the review page instead of a PDF, while the CSV still downloads", () => {
            cy.request(`/finance/reports/giving-statements/download?output=pdf&${period}`).then((response) => {
                expect(response.headers["content-type"]).to.include("text/html");
                expect(response.body).to.contain(blocked);
            });
            cy.request(`/finance/reports/giving-statements/download?output=csv&${period}`)
                .its("headers")
                .its("content-type")
                .should("include", "text/csv");
            cy.visit(`/finance/reports/giving-statements?${period}&preview=1`);
            cy.get("#churchNameMissing").should("contain", blocked);
            cy.get("#downloadPdf").should("not.exist");
            cy.get("#downloadCsv").should("be.visible");
        });

        it("emailing a family's statement returns to the family with the reason", () => {
            cy.visit("/people/family/1");
            cy.contains("button", "Finance").click();
            cy.get("form[action$='/finance/reports/giving-statements/email'] button").first().click();
            cy.location("search").should("include", "TaxEmailError=ChurchName");
            cy.get("#taxEmailChurchName").should("contain", blocked);
        });

        it("the Member Portal offers no statement download", () => {
            cy.clearCookies();
            cy.visit("/portal/login");
            cy.signInAsMember(901);
            cy.visit("/portal/giving?year=2018");
            cy.get('[data-cy="statements-unavailable"]').should("be.visible");
            cy.get('[data-cy="household-statement"]').should("not.exist");
            ["/portal/giving/statement?year=2018", "/portal/giving/2018/statement"].forEach((url) =>
                cy.request({ url: absoluteUrl(url), failOnStatusCode: false }).its("status").should("eq", 404),
            );
        });
    });
});
