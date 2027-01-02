/// <reference types="cypress" />

import { inOwnCookieJar } from "../../../support/cookie-jar";

// Writes use API keys; a session write needs the page's CSRF token.
const deleteAll = (report, call = "makePrivateFinanceOnlyAPICall") =>
    inOwnCookieJar(() =>
        cy[call]("GET", `/api/report-presets/${report}`).then(({ body }) => {
            body.presets.forEach((preset) => cy[call]("DELETE", `/api/report-presets/${report}/${preset.id}`));
        }),
    );

const save = (report, body, status = 200) =>
    cy.makePrivateFinanceOnlyAPICall("POST", `/api/report-presets/${report}`, body, status);

describe("Saved report presets", () => {
    const name = "Monthly board pack";

    it("a treasurer saves, reloads with a new date, and deletes a preset", () => {
        cy.setupPersonaSession("finance-only");
        deleteAll("zero-givers");
        cy.visit("/finance/reports/zero-givers");
        cy.get("#DateStart").clear().type("1990-01-01");
        cy.get("#DateEnd").clear().type("1990-01-31");
        cy.get("#letterheadnone").check();
        cy.get("#reportPresetName").type(name);
        cy.get("#reportPresetSave").click();
        cy.get("#reportPresetSelect option").should("contain", name);

        cy.visit("/finance/reports/zero-givers");
        cy.get("#reportPresetSelect").select(name);
        cy.get("#reportPresetLoad").click();
        cy.get("#DateStart").should("have.value", "1990-01-01");
        cy.get("#DateEnd").should("have.value", "1990-01-31");
        cy.get("#letterheadnone").should("be.checked");

        cy.get("#DateEnd").clear().type("1990-02-28");
        cy.intercept("GET", "**/finance/reports/zero-givers/download*").as("download");
        cy.get("#downloadZeroGiversCsv").click();
        cy.wait("@download").then(({ request, response }) => {
            const query = new URL(request.url).searchParams;
            expect(query.get("DateStart")).to.eq("1990-01-01");
            expect(query.get("DateEnd")).to.eq("1990-02-28");
            expect(query.get("letterhead")).to.eq("none");
            expect(response.statusCode).to.eq(302);
            expect(response.headers.location).to.include("/account/exports");
        });

        cy.location("pathname").should("match", /\/account\/exports$/);
        cy.visit("/finance/reports/zero-givers");
        cy.get("#reportPresetSelect").select(name);
        cy.get("#reportPresetDelete").click();
        cy.get(".bootbox .btn-danger").click();
        cy.get("#reportPresetSelect option").should("have.length", 1);
    });

    it("a treasurer saves a Year-End Giving year and re-runs it", () => {
        cy.setupPersonaSession("finance-only");
        deleteAll("year-end");
        cy.visit("/finance/reports/year-end?year=2017");
        cy.get("#year").select("2018");
        cy.get("#reportPresetName").type(name);
        cy.get("#reportPresetSave").click();
        cy.get("#reportPresetSelect option").should("contain", name);

        cy.visit("/finance/reports/year-end?year=2017");
        cy.get("#reportPresetSelect").select(name);
        cy.get("#reportPresetLoad").click();
        cy.get("#year").should("have.value", "2018");
        cy.get("#showYear").click();
        cy.location("search").should("eq", "?year=2018");
        cy.get("#yearPdf").should("have.attr", "href").and("include", "DateStart=2018-01-01");
        cy.get("#yearGifts")
            .invoke("text")
            .then((text) => expect(Number(text)).to.be.greaterThan(0));

        cy.makePrivateNoFinanceAPICall("GET", "/api/report-presets/year-end", null, 403);
        cy.get("#reportPresetSelect").select(name);
        cy.get("#reportPresetDelete").click();
        cy.get(".bootbox .btn-danger").click();
        cy.get("#reportPresetSelect option").should("have.length", 1);
    });

    it("restores multi-select filters and radios", () => {
        cy.setupPersonaSession("finance-only");
        deleteAll("pledge-reminders");
        inOwnCookieJar(() =>
            save("pledge-reminders", {
                name,
                options: { classList: ["1"], funds: ["1"], pledge_filter: "all", only_owe: "no" },
            }),
        );
        cy.visit("/finance/reports/pledge-reminders");
        cy.get("#fundsList").should("have.class", "tomselected");
        cy.get("#reportPresetSelect").select(name);
        cy.get("#reportPresetLoad").click();
        cy.get("#classList").invoke("val").should("deep.equal", ["1"]);
        cy.get("#fundsList").invoke("val").should("deep.equal", ["1"]);
        cy.get("#pledgeFilterAll").should("be.checked");
        cy.get("#onlyOweNo").should("be.checked");
        deleteAll("pledge-reminders");
    });

    it("leaves current report options intact when a saved fund is unavailable", () => {
        cy.setupPersonaSession("finance-only");
        deleteAll("pledge-reminders");
        inOwnCookieJar(() =>
            save("pledge-reminders", {
                name,
                options: { funds: ["999999999"], pledge_filter: "all" },
            }),
        );
        cy.visit("/finance/reports/pledge-reminders");
        cy.get("#pledgeFilterPledge").check();
        cy.get("#reportPresetSelect").select(name);
        cy.get("#reportPresetLoad").click();
        cy.contains("This preset uses options that are no longer available.").should("be.visible");
        cy.get("#pledgeFilterPledge").should("be.checked");
        deleteAll("pledge-reminders");
    });

    it("keeps only the report's fields, rejects bad values, and replaces a name", () => {
        const report = "zero-givers";
        deleteAll(report);
        save(report, { name, options: { DateStart: "not-a-date" } }, 400);
        save(report, { name, options: { letterhead: "gold" } }, 400);
        save(report, { name: " ", options: { letterhead: "none" } }, 400);
        save(report, { name, options: { letterhead: "none" } });
        save(report, { name, options: { letterhead: "address", extra: "x" } }).then(({ body }) => {
            expect(body.presets).to.have.length(1);
            expect(body.presets[0].options).to.deep.equal({ letterhead: "address" });
        });
        cy.makePrivateFinanceOnlyAPICall("GET", "/api/report-presets/no-such-report", null, 404);
        deleteAll(report);
    });

    it("is private to its owner and follows the report's permission", () => {
        deleteAll("zero-givers");
        save("zero-givers", { name, options: { letterhead: "none" } })
            .its("body.id")
            .then((id) => {
                cy.makePrivateAdminAPICall("GET", "/api/report-presets/zero-givers").then(({ body }) => {
                    expect(body.presets.map((preset) => preset.id)).not.to.include(id);
                });
                cy.makePrivateAdminAPICall("DELETE", `/api/report-presets/zero-givers/${id}`, null, 404);
                cy.makePrivateNoFinanceAPICall("GET", "/api/report-presets/zero-givers", null, 403);
                deleteAll("zero-givers");
            });
    });

    it("refuses a session write without a CSRF token", () => {
        cy.setupPersonaSession("finance-only");
        cy.request({
            method: "POST",
            url: "/api/report-presets/zero-givers",
            body: { name, options: { letterhead: "none" } },
            failOnStatusCode: false,
        })
            .its("status")
            .should("eq", 403);
    });

    it("staff save and load directory options", () => {
        cy.setupAdminSession();
        deleteAll("directory", "makePrivateAdminAPICall");
        cy.visit("/people/reports/directory");
        cy.get("#bDirPhoto").uncheck();
        cy.get("#bDirAddress").uncheck();
        cy.get("#NumCols3").check();
        cy.get("#reportPresetName").type(name);
        cy.get("#reportPresetSave").click();
        cy.get("#reportPresetSelect option").should("contain", name);

        cy.visit("/people/reports/directory");
        cy.get("#reportPresetSelect").select(name);
        cy.get("#reportPresetLoad").click();
        cy.get("#bDirPhoto").should("not.be.checked");
        cy.get("#bDirAddress").should("not.be.checked");
        cy.get("#bDirMailingAddress").should("be.disabled");
        cy.get("#NumCols3").should("be.checked");
        deleteAll("directory", "makePrivateAdminAPICall");
    });

    it("saves and restores the Giving Statements donor and resets older presets without a donor to All donors", () => {
        cy.setupPersonaSession("finance-only");
        deleteAll("giving-statements");
        const legacyName = "Legacy preset without donor";
        inOwnCookieJar(() =>
            save("giving-statements", {
                name: legacyName,
                options: { DateStart: "2018-01-01", DateEnd: "2018-12-31" },
            }),
        );

        cy.visit("/finance/reports/giving-statements");
        cy.get("#personId option")
            .eq(1)
            .invoke("val")
            .then((donorId) => {
                expect(donorId).to.not.eq("0");
                cy.get("#personId").select(donorId);
                cy.get("#reportPresetName").type(name);
                cy.get("#reportPresetSave").click();
                cy.get("#reportPresetSelect option").should("contain", name);

                // Reload page, select All donors first, then load the saved donor preset.
                cy.visit("/finance/reports/giving-statements");
                cy.get("#personId").should("have.value", "0");
                cy.get("#reportPresetSelect").select(name);
                cy.get("#reportPresetLoad").click();
                cy.get("#personId").should("have.value", donorId);

                // Loading an older preset without personId over a selected donor resets to All donors ("0").
                cy.get("#reportPresetSelect").select(legacyName);
                cy.get("#reportPresetLoad").click();
                cy.get("#personId").should("have.value", "0");
                cy.get("#DateStart").should("have.value", "2018-01-01");
            });

        deleteAll("giving-statements");
    });
});
