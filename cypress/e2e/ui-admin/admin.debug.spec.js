/// <reference types="cypress" />

describe("Admin Debug", () => {
    let installSource;

    before(() => {
        cy.getSystemConfig("sInstallSource").then((value) => { installSource = value; });
    });

    after(() => {
        cy.restoreSystemConfig("sInstallSource", installSource);
    });

    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("View system debug", () => {
        cy.visit("/admin/system/debug");

        // The Environment card's tabs include Database, PHP, Web Server, Locale.
        cy.contains("Environment");
        cy.contains("Database");

        // Status banner is always rendered; it either shows "All checks
        // passing" or "Issues detected" depending on fixture state.
        cy.contains(/All checks passing|Issues detected/);

        // Timezone card keeps the stable selectors the JS relies on.
        cy.get("#debug-timezone").should("exist").invoke("text").should("not.be.empty");
        cy.get("#browser-timezone").should("exist").invoke("text").should("not.be.empty");
        cy.get("#browser-time").should("exist").invoke("text").should("not.be.empty");
        cy.get("#timezone-summary").should("exist").invoke("text").should("not.be.empty");
    });

    it("groups admin tasks and links health rows on the dashboard", () => {
        cy.visit("/admin/");
        const groups = {
            Database: ["/admin/system/backup", "/admin/system/restore", "/admin/system/reset"],
            Troubleshooting: ["/admin/system/logs", "/admin/system/debug"],
        };
        Object.entries(groups).forEach(([title, paths]) => {
            paths.forEach((path) => {
                cy.contains(".admin-task-group", title).find(`a[href$="${path}"]`).should("be.visible");
            });
        });
        cy.get("#system-status a[href$='#debug-integrity']").should("be.visible");
        cy.get("#system-status a[href$='/admin/system/orphaned-files']").should("be.visible");
        cy.get("#system-status a[href$='/admin/system/upgrade']").should("be.visible");
        cy.get("#latest-release").should("exist");
        cy.get("#telemetry-status").should("have.attr", "href").and("match", /\/admin\/system\/debug#telemetry$/);
        cy.get(".page-header .btn-list").should("not.exist");
        cy.get("#admin-counts a[href$='/admin/system/users']").should("have.length", 3);
    });

    it("is one click from the admin dashboard", () => {
        cy.visit("/admin/");
        cy.contains(".admin-task-group a", "Debug").click();
        cy.location("pathname").should("include", "/admin/system/debug");
    });

    it("links each status chip to its section and opens the locale tab", () => {
        cy.visit("/admin/system/debug");
        cy.get(".debug-status-chip").each((chip) => {
            cy.get(chip.attr("href")).should("exist");
        });
        cy.get('.debug-status-chip[href="#env-locale"]').click();
        cy.get("#env-locale").should("be.visible");
        cy.get("#debug-prerequisites summary").click();
        cy.get("#debug-prerequisites details li").should("be.visible");
    });

    it("lets an administrator identify and copy the installer for support", () => {
        cy.viewport(390, 844);
        cy.setSystemConfig("sInstallSource", "custom-panel");
        cy.setupAdminSession();
        cy.visit("/admin/system/debug#debug-environment");
        cy.contains("#env-app tr", "Install Source").within(() => {
            cy.get("code").should("have.text", "custom-panel");
            cy.get("button[data-copy]").should("have.attr", "data-copy", "custom-panel");
        });
        cy.setSystemConfig("sInstallSource", "");
        cy.setupAdminSession();
        cy.visit("/admin/system/debug#debug-environment");
        cy.contains("#env-app tr", "Install Source").find("code").should("have.text", "Unknown");
    });

    it("explains in plain words what is and is not sent", () => {
        cy.visit("/admin/system/debug#telemetry");
        cy.get("#telemetry details summary").click();
        cy.contains("#telemetry tr", "Size as a range, never an exact number").should("be.visible").and("contain", "churches of every size");
        cy.contains("#telemetry tr", "Pages used, such as Groups or Events").should("contain", "Only if you turn it on");
        cy.contains("#telemetry li", "Donors, giving or other financial data").should("be.visible");
        cy.get("#telemetry").should("not.contain", "Monday");
    });

    it("View email debug", () => {
        cy.visit("admin/email/debug");

        // Page title was "Debug Email Connection"; it's now "Email Debug"
        // and the page always renders one of three status cards (config
        // error / success / failure). Assert on structural elements
        // present in every state.
        cy.contains("Email Debug");
        cy.contains("SMTP Configuration");
    });

    it("Gen DirectoryReports", () => {
        cy.visit("/people/reports/directory");
        cy.contains("Directory Reports");
        cy.contains("Select classifications to include");
    });
});
