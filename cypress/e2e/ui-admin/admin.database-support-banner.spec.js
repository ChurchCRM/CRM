/// <reference types="cypress" />

const itemFor = (id) => `#notificationCenterMenuItem [data-notification-id="${id}"]`;
const dismissKeyFor = (id) => `notification.dismissed.${id}`;
const BLOCK_ID = "database-below-minimum";
const WARNING_ID = "database-out-of-support";

const versionParts = (serverVersion) =>
    serverVersion.replace(/^5\.5\.5-/, "").match(/\d+\.\d+/)[0].split(".").map(Number);

const olderThan = (serverVersion, floorMajor, floorMinor) => {
    const [major, minor] = versionParts(serverVersion);
    return major < floorMajor || (major === floorMajor && minor < floorMinor);
};

const belowSupportedFloor = (serverVersion) => {
    const isMariaDb = /mariadb/i.test(serverVersion);
    return isMariaDb ? olderThan(serverVersion, 10, 11) : olderThan(serverVersion, 8, 4);
};

const belowMinimum = (serverVersion) => {
    const isMariaDb = /mariadb/i.test(serverVersion);
    return isMariaDb ? olderThan(serverVersion, 10, 6) : olderThan(serverVersion, 8, 0);
};

// null on a supported server. The block notice and the security-risk notice never share a server.
const noticeFor = (serverVersion) => {
    if (belowMinimum(serverVersion)) {
        return { id: BLOCK_ID, text: "older than ChurchCRM can install or upgrade" };
    }
    if (belowSupportedFloor(serverVersion)) {
        return { id: WARNING_ID, text: "is a security risk" };
    }
    return null;
};

const readServerVersion = () => {
    cy.visit("/admin/system/debug");
    return cy
        .contains("#env-db td", "Server Version")
        .next()
        .invoke("text")
        .then((text) => text.trim());
};

// Dismissal is a per-user setting with no un-dismiss UI; undo it through the
// app's own API so a run never leaves the shared admin with the notice hidden.
const resetDismissal = (dismissKey) => {
    cy.window().then((win) =>
        win.CRM.APIRequest({
            path: `user/${win.CRM.userId}/setting/${encodeURIComponent(dismissKey)}`,
            method: "POST",
            data: JSON.stringify({ value: "false" }),
        }),
    );
};

const assertNoDatabaseNotice = () => {
    cy.get(itemFor(BLOCK_ID)).should("not.exist");
    cy.get(itemFor(WARNING_ID)).should("not.exist");
};

// Signs in without cy.session, whose setup dismisses every notification.
const freshLogin = (usernameKey, passwordKey) =>
    cy.readEnv(usernameKey).then((username) =>
        cy.readEnv(passwordKey).then((password) => {
            cy.clearAllCookies();
            cy.visit("/session/begin");
            cy.get("input[name=User]").type(username);
            cy.get("input[name=Password]").type(`${password}{enter}`);
            cy.expectStaffSignedIn();
        }),
    );

const openCenter = () => cy.get("#notificationCenterMenu").click();

describe("Database version notice", () => {
    it("follows the running database version on the dashboard and the upgrader", () => {
        cy.setupAdminSession();
        cy.visit("/people/dashboard");
        readServerVersion().then((serverVersion) => {
            const notice = noticeFor(serverVersion);
            if (notice) {
                resetDismissal(dismissKeyFor(notice.id));
            }
            for (const page of ["/people/dashboard", "/admin/system/upgrade"]) {
                cy.visit(page);
                if (notice) {
                    const item = itemFor(notice.id);
                    openCenter();
                    cy.get(item).should("be.visible").and("contain", notice.text).find(".js-dismiss-notification").should("exist");
                    if (notice.id === WARNING_ID) {
                        cy.get(item).should("contain", "no longer ships security fixes");
                    }
                    cy.get(itemFor(notice.id === BLOCK_ID ? WARNING_ID : BLOCK_ID)).should("not.exist");
                    cy.get(item).find(".js-notification-more").click();
                    cy.get("#notificationDetailPanel").should("be.visible").and("contain", notice.text);
                    cy.get("#notificationDetailPanel .btn-close").click();
                    cy.get("#notificationDetailPanel").should("not.be.visible");
                } else {
                    assertNoDatabaseNotice();
                }
            }
            cy.get("#upgrade-wizard-card").should("be.visible");
        });
    });

    it("dismisses from the notification center and stays dismissed per user", () => {
        cy.setupAdminSession();
        cy.visit("/people/dashboard");
        readServerVersion().then((serverVersion) => {
            const notice = noticeFor(serverVersion);
            if (!notice) {
                cy.visit("/people/dashboard");
                assertNoDatabaseNotice();
                return;
            }
            const item = itemFor(notice.id);
            const dismissKey = dismissKeyFor(notice.id);
            resetDismissal(dismissKey);
            cy.visit("/people/dashboard");
            openCenter();
            cy.get(item).should("be.visible");
            cy.intercept("POST", `**/api/user/*/setting/${dismissKey}`).as("dismissDbWarning");
            cy.get(item).find(".js-dismiss-notification").click();
            cy.wait("@dismissDbWarning");
            cy.get(item).should("not.exist");

            freshLogin("admin.username", "admin.password");
            cy.visit("/people/dashboard");
            cy.get(item).should("not.exist");

            freshLogin("locale.admin.username", "locale.admin.password");
            resetDismissal(dismissKey);
            cy.visit("/people/dashboard");
            openCenter();
            cy.get(item).should("be.visible");

            freshLogin("admin.username", "admin.password");
            resetDismissal(dismissKey);
            cy.visit("/people/dashboard");
            openCenter();
            cy.get(item).should("be.visible");
        });
    });

    it("is not shown to a standard user", () => {
        cy.setupStandardSession();
        cy.visit("/people/dashboard");
        assertNoDatabaseNotice();
    });
});
