/// <reference types="cypress" />

import { insertExpiredExport, insertStoppedExport } from "../../../support/export-job-fixtures";
import { setLegacySwitches } from "../../../support/user-access";

// Grace Financeonly (904) holds only the Finance switch. Turning that switch off
// is the permission loss the download re-checks.
const FINANCE_USER = 904;

describe("Background exports", () => {
    after(() => {
        setLegacySwitches(FINANCE_USER, { finance: true });
    });

    it("prepares a people CSV, tells the staff member it is ready, and downloads it", () => {
        cy.setupAdminSession();
        cy.visit("/people/reports/birthdays?month=7");
        cy.get("#downloadCsv").click();
        cy.location("pathname").should("match", /\/account\/exports$/);
        cy.location("search").should("include", "started=1");
        cy.get("#crm-toasts", { timeout: 30000 }).should("contain", "Your export is ready.");
        cy.location("search").then((search) => {
            const id = new URLSearchParams(search).get("export");
            // The open page catches up without a reload.
            cy.get(`#my-exports [data-export-id="${id}"] a`).should("contain", "Download");
            cy.get("#my-exports [role=status]").should("not.exist");
            cy.exportFile(id).then((file) => {
                expect(file.status).to.eq(200);
                expect(file.headers["content-type"]).to.include("text/csv");
                expect(file.headers["cache-control"]).to.include("no-store");
            });
            cy.reload();
            cy.get(`#my-exports [data-export-id="${id}"]`).should("contain", "Ready");
            cy.get(`#my-exports [data-export-id="${id}"] a`).should("contain", "Download");
            cy.get(`#my-exports [data-export-id="${id}"] button`).contains("Delete").click();
            cy.get(`#my-exports [data-export-id="${id}"]`).should("not.exist");
        });
    });

    it("updates an open My Exports page when an export finishes", () => {
        cy.setupAdminSession();
        cy.visit("/people/dashboard");
        cy.window()
            .its("CRM.userId")
            .then((userId) => insertStoppedExport(Number(userId), 1))
            .then((id) => {
                cy.visit("/account/exports?started=1");
                cy.get(`#my-exports [data-export-id="${id}"]`).should("contain", "Preparing");
                cy.get("#my-exports [role=status]").should("contain", "Preparing your export. You can keep working.");
                cy.request("POST", "/api/background/timerjobs", { force: true });
                cy.get(`#my-exports [data-export-id="${id}"] a`, { timeout: 30000 }).should("contain", "Download");
                cy.get("#my-exports [role=status]").should("not.exist");
                cy.get(`#my-exports [data-export-id="${id}"] button`).contains("Delete").click();
                cy.get(`#my-exports [data-export-id="${id}"]`).should("not.exist");
            });
    });

    it("tells an administrator on the Export page that the ChMeetings file is ready", () => {
        cy.setupAdminSession();
        cy.visit("/admin/export");
        cy.intercept("GET", "**/people/export/chmeetings").as("start");
        cy.get("#exportChMeetingsBtn").click();
        cy.get("#crm-toasts", { timeout: 30000 }).should("contain", "Your export is ready.");
        cy.get("@start")
            .its("response.body.exportId")
            .then((id) => {
                cy.request({ method: "DELETE", url: `/api/exports/${id}` });
            });
    });

    it("still shows the ready notice after one failed check", () => {
        cy.setupAdminSession();
        cy.visit("/admin/export");
        cy.intercept({ method: "GET", url: "**/api/exports/notices", times: 1 }, { statusCode: 503, body: {} }).as("failedCheck");
        cy.intercept("GET", "**/people/export/chmeetings").as("start");
        cy.get("#exportChMeetingsBtn").click();
        cy.wait("@failedCheck");
        cy.get("#crm-toasts", { timeout: 40000 }).should("contain", "Your export is ready.");
        cy.get("@start")
            .its("response.body.exportId")
            .then((id) => {
                cy.request({ method: "DELETE", url: `/api/exports/${id}` });
            });
    });

    it("does not start an export from another site's link", () => {
        cy.setupAdminSession();
        const exportIds = () => cy.request("/api/exports").then(({ body }) => body.exports.map((row) => row.id));
        exportIds().then((before) => {
            cy.request({
                url: "/groups/reports/photo-book?GroupID=1",
                headers: { "Sec-Fetch-Site": "cross-site" },
                followRedirect: false,
                failOnStatusCode: false,
            })
                .its("status")
                .should("eq", 403);
            exportIds().should("deep.equal", before);
        });
    });

    it("marks a job whose worker died as failed and offers Try again", () => {
        cy.setupAdminSession();
        cy.visit("/people/dashboard");
        cy.window()
            .its("CRM.userId")
            .then((userId) => insertStoppedExport(Number(userId)))
            .then((id) => {
                cy.request("POST", "/api/background/timerjobs", { force: true });
                cy.visit("/account/exports");
                cy.get(`#my-exports [data-export-id="${id}"]`).should("contain", "Failed");
                cy.get(`#my-exports [data-export-id="${id}"]`).should("contain", "The export stopped before it finished.");
                cy.get(`#my-exports [data-export-id="${id}"] button`).contains("Try Again").click();
                cy.location("search").should("include", "started=1");
                cy.get(`#my-exports [data-export-id="${id}"] [data-export-status]`).invoke("text").should("match", /Preparing|Ready/);
                cy.request({ method: "DELETE", url: `/api/exports/${id}`, failOnStatusCode: false });
            });
    });

    it("runs a job whose worker died once more", () => {
        cy.setupAdminSession();
        cy.visit("/people/dashboard");
        cy.window()
            .its("CRM.userId")
            .then((userId) => insertStoppedExport(Number(userId), 1))
            .then((id) => {
                cy.request("POST", "/api/background/timerjobs", { force: true });
                cy.exportFile(id).its("headers.content-type").should("include", "text/csv");
                cy.request({ method: "DELETE", url: `/api/exports/${id}` });
            });
    });

    it("hides one user's export from an administrator", () => {
        cy.setupPersonaSession("finance-only");
        cy.request({
            url: "/finance/reports/envelope-numbers",
            headers: { Accept: "application/json" },
        })
            .its("body.exportId")
            .then((id) => {
                cy.exportFile(id).its("status").should("eq", 200);
                cy.setupPersonaSession("church-admin");
                cy.request({ url: `/api/exports/${id}`, failOnStatusCode: false }).its("status").should("eq", 404);
                cy.request({ url: `/api/exports/${id}/file`, failOnStatusCode: false }).its("status").should("eq", 404);
                cy.request("/api/exports")
                    .its("body.exports")
                    .then((exports) => {
                        expect(exports.map((row) => row.id)).to.not.include(id);
                    });
                cy.setupPersonaSession("finance-only");
                cy.request({ method: "DELETE", url: `/api/exports/${id}`, failOnStatusCode: false });
            });
    });

    it("refuses the download after the user loses permission to run that export", () => {
        cy.setupPersonaSession("finance-only");
        cy.request({
            url: "/finance/reports/envelope-numbers",
            headers: { Accept: "application/json" },
        })
            .its("body.exportId")
            .then((id) => {
                cy.exportFile(id).its("status").should("eq", 200);
                setLegacySwitches(FINANCE_USER, { finance: false });
                cy.request({ url: `/api/exports/${id}/file`, failOnStatusCode: false }).its("status").should("eq", 403);
                setLegacySwitches(FINANCE_USER, { finance: true });
                cy.request({ method: "DELETE", url: `/api/exports/${id}` });
            });
    });

    it("removes an export 24 hours after it finishes", () => {
        cy.setupAdminSession();
        cy.visit("/people/dashboard");
        cy.window()
            .its("CRM.userId")
            .then((userId) => insertExpiredExport(Number(userId)))
            .then((id) => {
                cy.request("POST", "/api/background/timerjobs", { force: true });
                cy.request({ url: `/api/exports/${id}`, failOnStatusCode: false }).its("status").should("eq", 404);
            });
    });
});
