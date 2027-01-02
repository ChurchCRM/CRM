/// <reference types="cypress" />

describe("Staff shell requests", () => {
    beforeEach(() => {
        cy.setupAdminSession();
        cy.intercept("GET", "**/api/header/badges*").as("initialBadges");
        cy.visit("/people/dashboard");
        cy.wait("@initialBadges");
        cy.waitForLocales();
    });

    it("updates the badges that exist when a dashboard omits other counters", () => {
        cy.intercept("GET", "**/api/header/badges*", {
            body: {
                cart: [],
                events: { Birthdays: 3, Anniversaries: 4, Events: 5 },
                openDeposits: null,
                expensesWaiting: null,
                activeFundraisers: null,
                selfRegister: { count: 6, approved: 0, total: 6 },
                communityFeedback: 0,
                timerJobsMinIntervalMinutes: 15,
            },
        }).as("badges");

        cy.window().then((win) => {
            win.document.getElementById("AnniversaryNumber").remove();
            win.document.getElementById("selfRegisterDashboardCount")?.remove();
            if (!win.document.getElementById("selfRegisterDashboardCard")) {
                const card = win.document.createElement("div");
                card.id = "selfRegisterDashboardCard";
                win.document.body.append(card);
            }
            win.CRM.dashboard.loadEventCounters();
            win.CRM.dashboard.loadSelfRegisterPendingCount();
        });
        cy.wait("@badges", { timeout: 15000 });
        cy.get("#BirthdateNumber", { timeout: 10000 }).should("have.text", "3");
        cy.get("#EventsNumber").should("have.text", "5");
        cy.get("#selfRegisterPending").should("have.text", "6").and("not.have.class", "d-none");
    });

    it("redirects to sign-in without showing an AJAX error when the session expires", () => {
        cy.intercept("GET", "**/api/groups/", {
            statusCode: 401,
            body: { message: "Session expired" },
        });
        cy.intercept("GET", "**/session/begin", {
            headers: { "content-type": "text/html" },
            body: "<html><body>Sign in</body></html>",
        });
        cy.window().then((win) => {
            cy.spy(win.CRM, "notify").as("notify");
            win.CRM.groups.get();
        });
        cy.location("pathname").should("match", /\/session\/begin$/);
        cy.get("@notify").should("not.have.been.called");
    });

    it("returns the created group to its caller without refreshing the cart", () => {
        const group = { Id: 12, Name: "Default Name Group" };
        cy.intercept("POST", "**/api/groups/", { body: group }).as("createGroup");
        cy.window().then((win) => {
            cy.spy(win.CRM.cartManager, "refreshCartCount").as("refreshCart");
            const onCreated = cy.stub().as("onCreated");
            win.CRM.groups.addGroup(onCreated);
        });
        cy.contains(".bootbox.show button", "OK").click();
        cy.wait("@createGroup").its("request.body").should("deep.equal", { groupName: group.Name });
        cy.get("@onCreated").should("have.been.calledOnceWithExactly", group);
        cy.get("@refreshCart").should("not.have.been.called");
    });
});
