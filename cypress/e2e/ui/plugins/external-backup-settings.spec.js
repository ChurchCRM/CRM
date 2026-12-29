/// <reference types="cypress" />

describe("External Backup Settings UI - XSS Protection", () => {
    const PLUGIN_ID = "external-backup";
    const payload = '<img src=x onerror="window.__backupXss=1">Server error';

    before(() => {
        cy.setupAdminSession();
        cy.request({
            method: "POST",
            url: `/plugins/api/plugins/${PLUGIN_ID}/enable`,
            headers: { "Content-Type": "application/json" },
            failOnStatusCode: false,
        });
        cy.request({
            method: "POST",
            url: `/plugins/api/plugins/${PLUGIN_ID}/settings`,
            headers: { "Content-Type": "application/json" },
            body: {
                settings: {
                    endpoint: "https://example.com/webdav",
                    username: "demo",
                    password: "demo-password",
                },
            },
        }).its("status").should("eq", 200);
    });

    after(() => {
        cy.setupAdminSession();
        cy.request({
            method: "POST",
            url: `/plugins/api/plugins/${PLUGIN_ID}/reset`,
            headers: { "Content-Type": "application/json" },
            failOnStatusCode: false,
        });
        cy.request({
            method: "POST",
            url: `/plugins/api/plugins/${PLUGIN_ID}/disable`,
            headers: { "Content-Type": "application/json" },
            failOnStatusCode: false,
        });
    });

    beforeEach(() => {
        cy.setupAdminSession();
        cy.visit("/plugins/external-backup/settings");
    });

    it("escapes HTML in the connection test and manual backup messages", () => {
        cy.intercept("POST", "**/plugins/external-backup/api/test", {
            statusCode: 200,
            body: { success: false, message: payload },
        }).as("testConnection");
        cy.intercept("POST", "**/plugins/external-backup/api/backup", {
            statusCode: 200,
            body: { success: false, message: payload },
        }).as("manualBackup");

        cy.get("#testConnection").should("be.visible").click();
        cy.wait("@testConnection");
        cy.get("#testResult .alert").should("contain.text", payload);
        cy.get("#testResult img").should("not.exist");

        cy.get("#doRemoteBackup").should("be.visible").click();
        cy.wait("@manualBackup");
        cy.get("#backupResult .alert").should("contain.text", payload);
        cy.get("#backupResult img").should("not.exist");

        cy.window().its("__backupXss").should("be.undefined");
    });
});