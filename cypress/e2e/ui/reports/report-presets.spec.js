/// <reference types="cypress" />

const deleteAll = (report) =>
    cy.request(`/api/report-presets/${report}`).then(({ body }) => {
        body.presets.forEach((preset) => cy.request("DELETE", `/api/report-presets/${report}/${preset.id}`));
    });

const api = (method, url, body) => cy.request({ method, url, body, failOnStatusCode: false });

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
            expect(response.statusCode).to.eq(200);
        });

        cy.get("#reportPresetSelect").select(name);
        cy.get("#reportPresetDelete").click();
        cy.get(".bootbox .btn-danger").click();
        cy.get("#reportPresetSelect option").should("have.length", 1);
    });

    it("restores multi-select filters and radios", () => {
        cy.setupPersonaSession("finance-only");
        deleteAll("pledge-reminders");
        api("POST", "/api/report-presets/pledge-reminders", {
            name,
            options: { classList: ["1"], funds: ["1"], pledge_filter: "all", only_owe: "no" },
        }).its("status").should("eq", 200);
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

    it("keeps only the report's fields, rejects bad values, and replaces a name", () => {
        cy.setupPersonaSession("finance-only");
        deleteAll("zero-givers");
        const url = "/api/report-presets/zero-givers";
        api("POST", url, { name, options: { DateStart: "not-a-date" } }).its("status").should("eq", 400);
        api("POST", url, { name, options: { letterhead: "gold" } }).its("status").should("eq", 400);
        api("POST", url, { name: " ", options: { letterhead: "none" } }).its("status").should("eq", 400);
        api("POST", url, { name, options: { letterhead: "none" } }).its("status").should("eq", 200);
        api("POST", url, { name, options: { letterhead: "address", extra: "x" } }).then(({ body }) => {
            expect(body.presets).to.have.length(1);
            expect(body.presets[0].options).to.deep.equal({ letterhead: "address" });
        });
        api("GET", "/api/report-presets/missing-pledges").its("body.presets").should("be.an", "array");
        api("GET", "/api/report-presets/no-such-report").its("status").should("eq", 404);
        deleteAll("zero-givers");
    });

    it("is private to its owner and follows the report's permission", () => {
        cy.setupPersonaSession("finance-only");
        deleteAll("zero-givers");
        api("POST", "/api/report-presets/zero-givers", { name, options: { letterhead: "none" } })
            .its("body.id")
            .then((id) => {
                cy.setupAdminSession();
                api("GET", "/api/report-presets/zero-givers").then(({ body }) => {
                    expect(body.presets.map((preset) => preset.id)).not.to.include(id);
                });
                api("DELETE", `/api/report-presets/zero-givers/${id}`).its("status").should("eq", 404);
                cy.setupPersonaSession("office-staff");
                api("GET", "/api/report-presets/zero-givers").its("status").should("eq", 403);
                cy.setupPersonaSession("finance-only");
                deleteAll("zero-givers");
            });
    });

    it("staff save and load directory options", () => {
        cy.setupAdminSession();
        deleteAll("directory");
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
        deleteAll("directory");
    });
});
