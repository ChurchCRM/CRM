/// <reference types="cypress" />

describe("Staff dashboard badges", () => {
    it("shows the current Calendar, Finance, Fundraiser, and Self Registration counts", () => {
        cy.setupAdminSession();
        cy.clearLocalStorage();
        cy.intercept("GET", "**/api/header/badges*", {
            body: {
                cart: [11, 12],
                events: { Birthdays: 3, Anniversaries: 4, Events: 5 },
                openDeposits: 2,
                expensesWaiting: 4,
                activeFundraisers: 1,
                selfRegister: { count: 6, approved: 0, total: 6 },
                communityFeedback: 0,
                timerJobsMinIntervalMinutes: 15,
            },
        }).as("badges");
        cy.intercept("POST", "**/api/background/timerjobs", { body: { ran: false } }).as("timerJobs");

        cy.visit("/people/dashboard");

        cy.get("#BirthdateNumber").should("have.text", "3");
        cy.get("#AnniversaryNumber").should("have.text", "4");
        cy.get("#EventsNumber").should("have.text", "5");
        cy.get("#openDeposits").should("have.text", "2");
        cy.get("#expensesWaiting").should("have.text", "4").and("not.have.class", "d-none");
        cy.get("#activeFundraisers").should("have.text", "1");
        cy.get("#selfRegisterPending").should("have.text", "6").and("not.have.class", "d-none");
        cy.get("#selfRegisterDashboardCount").should("have.text", "6");
        cy.get("#iconCount").should("have.text", "2");
        cy.wait("@timerJobs");
    });

    it("loads every header badge in one request and the timer jobs once per interval", () => {
        cy.setupAdminSession();
        cy.clearLocalStorage();
        cy.intercept("GET", "**/api/header/badges*").as("badges");
        cy.intercept("POST", "**/api/background/timerjobs", { body: { ran: false } }).as("timerJobs");
        for (const path of ["calendar/events-counters", "deposits/open-count", "fundraisers/active-count", "persons/self-register/count", "community-feedback", "cart/"]) {
            cy.intercept("GET", `**/api/${path}*`, cy.spy().as(`legacy-${path}`));
        }

        cy.visit("/people/dashboard");
        cy.wait("@badges");
        cy.wait("@timerJobs");
        cy.visit("/people/dashboard");
        cy.wait("@badges");

        cy.get("@badges.all").should("have.length", 2);
        cy.get("@timerJobs.all").should("have.length", 1);
        cy.get("@legacy-cart/").should("not.have.been.called");
        cy.get("@legacy-community-feedback").should("not.have.been.called");
    });

    describe("Timer jobs on page load", () => {
        const intervalConfig = "iTimerJobsMinIntervalMinutes";
        let originalInterval;

        before(() => cy.getSystemConfig(intervalConfig).then((value) => { originalInterval = value; }));
        after(() => cy.restoreSystemConfig(intervalConfig, originalInterval));

        it("retries interrupted and failed scheduler requests while badge loading fails", () => {
            cy.setSystemConfig(intervalConfig, "15");
            cy.setupAdminSession();
            cy.clearLocalStorage();
            let releaseBadges;
            const badgeRelease = new Cypress.Promise((resolve) => { releaseBadges = resolve; });
            cy.intercept("GET", "**/api/header/badges*", (req) => badgeRelease.then(() => {
                req.reply({ statusCode: 500, body: {} });
            })).as("failedBadges");
            cy.intercept("POST", "**/api/background/timerjobs", { body: { ran: false } }).as("timerJobs");
            cy.intercept({ method: "POST", url: "**/api/background/timerjobs", times: 1 }, {
                statusCode: 500, body: {},
            }).as("failedTimerJobs");
            cy.intercept({ method: "POST", url: "**/api/background/timerjobs", times: 1 }, {
                forceNetworkError: true,
            }).as("interruptedTimerJobs");

            cy.visit("/people/dashboard");
            cy.wait("@interruptedTimerJobs").should("have.property", "error");
            cy.then(() => releaseBadges());
            cy.wait("@failedBadges");

            cy.reload();
            cy.wait("@failedTimerJobs").its("response.statusCode").should("eq", 500);
            cy.wait("@failedBadges");

            cy.reload();
            cy.wait("@timerJobs").its("response.statusCode").should("eq", 200);
            cy.window().should((win) => {
                const key = `crm.timerJobs.lastRun.${win.CRM.root}.${win.CRM.userId}`;
                expect(Number(win.localStorage.getItem(key))).to.be.greaterThan(0);
            });
            cy.wait("@failedBadges");

            cy.reload();
            cy.wait("@failedBadges");
            cy.get("@timerJobs.all").should("have.length", 1);
        });

        it("runs on every page load when the configured interval is zero even if badges fail", () => {
            cy.setSystemConfig(intervalConfig, "0");
            cy.setupAdminSession();
            cy.clearLocalStorage();
            cy.intercept("GET", "**/api/header/badges*", { statusCode: 500, body: {} }).as("failedBadges");
            cy.intercept("POST", "**/api/background/timerjobs", { body: { ran: true } }).as("timerJobs");

            cy.visit("/people/dashboard");
            cy.wait("@timerJobs");
            cy.wait("@failedBadges");
            cy.window().should((win) => {
                const key = `crm.timerJobs.lastRun.${win.CRM.root}.${win.CRM.userId}`;
                expect(Number(win.localStorage.getItem(key))).to.be.greaterThan(0);
            });
            cy.reload();
            cy.wait("@timerJobs");
            cy.wait("@failedBadges");
            cy.get("@timerJobs.all").should("have.length", 2);
        });
    });

    it("keeps the cart actions available when another badge provider fails", () => {
        cy.setupAdminSession();
        cy.request("DELETE", "/api/cart/", {});
        cy.request("POST", "/api/cart/", { Persons: [1] });
        cy.intercept("GET", "**/api/header/badges*", {
            statusCode: 500,
            body: { message: "Failed to load header badges" },
        }).as("badges");
        cy.intercept("GET", "**/api/cart/").as("cart");
        cy.intercept("POST", "**/api/background/timerjobs", { body: { ran: false } });

        cy.visit("/people/dashboard");
        cy.wait("@badges");
        cy.wait("@cart").its("response.body.PeopleCart").should("deep.equal", [1]);
        cy.get("#iconCount").should("have.text", "1");
        cy.get("#iconCount").closest("[data-bs-toggle='dropdown']").click();
        cy.get("#cart-dropdown-menu").within(() => {
            for (const action of ["View Cart", "Empty Cart", "Empty Cart to Group", "Empty Cart to Family", "Check In to Event", "Map Cart"]) {
                cy.contains("a", action).should("be.visible");
            }
            cy.get("#emptyCartToGroup").click();
        });
        cy.get(".modal.show .modal-title").should("contain", "Group");
        cy.get(".modal.show .btn-close").click();
        cy.request("DELETE", "/api/cart/", {});
    });
});
