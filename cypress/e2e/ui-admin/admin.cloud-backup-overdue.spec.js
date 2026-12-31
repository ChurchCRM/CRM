/// <reference types="cypress" />

/**
 * The default backup timestamp format cannot round-trip hours 0-9, so this
 * spec stores Y-m-d H:i:s. A weekly interval stays recent across the church
 * timezone and a UTC browser.
 */
describe("Admin Dashboard — overdue cloud backup warning", () => {
    const BANNER = "#cloud-backup-overdue-warning";
    const PLUGIN = "/plugins/api/plugins/external-backup";
    const OLD_BACKUP = "2000-01-01 00:00:00";
    let dateFormat;

    const pluginSettings = (settings) =>
        cy.makePrivateAdminAPICall("POST", `${PLUGIN}/settings`, { settings });

    const recentBackup = () => {
        const when = new Date(Date.now() - 60 * 60 * 1000);
        const pad = (n) => String(n).padStart(2, "0");

        return (
            `${when.getUTCFullYear()}-${pad(when.getUTCMonth() + 1)}-${pad(when.getUTCDate())} ` +
            `${pad(when.getUTCHours())}:${pad(when.getUTCMinutes())}:${pad(when.getUTCSeconds())}`
        );
    };

    const visitDashboard = () => {
        cy.setupAdminSession();
        cy.visit("/admin/");
    };

    before(() => {
        cy.makePrivateAdminAPICall("POST", `${PLUGIN}/enable`);
        pluginSettings({
            endpoint: "https://example.com/webdav/",
            username: "demo",
            password: "demo-password",
            autoInterval: "168",
        });
        cy.getSystemConfig("sDateFilenameFormat").then((value) => {
            dateFormat = value;
        });
        cy.setSystemConfig("sDateFilenameFormat", "Y-m-d H:i:s");
    });

    after(() => {
        pluginSettings({ lastBackupTimestamp: "", autoInterval: "" });
        cy.makePrivateAdminAPICall("POST", `${PLUGIN}/reset`);
        cy.makePrivateAdminAPICall("POST", `${PLUGIN}/disable`);
        cy.restoreSystemConfig("sDateFilenameFormat", dateFormat);
    });

    it("shows the warning when the last successful backup is overdue", () => {
        pluginSettings({ lastBackupTimestamp: OLD_BACKUP });
        visitDashboard();
        cy.get(BANNER)
            .should("be.visible")
            .and("contain", "Cloud backup is overdue")
            .and("contain", OLD_BACKUP);
    });

    it("hides the warning when the last successful backup is recent", () => {
        pluginSettings({ lastBackupTimestamp: recentBackup() });
        visitDashboard();
        cy.get(BANNER).should("not.exist");
    });
});
