/// <reference types="cypress" />

describe("Staff shell requests", () => {
    beforeEach(() => {
        cy.setupAdminSession();
        cy.visit("/people/dashboard");
        cy.waitForLocales();
    });

    it("updates the badges that exist when a dashboard omits other counters", () => {
        cy.intercept({ method: "GET", pathname: "**/api/calendar/events-counters" }, {
            body: { Birthdays: 3, Anniversaries: 4, Events: 5 },
        }).as("events");
        cy.intercept("GET", "**/api/persons/self-register/count", {
            body: { count: 6 },
        }).as("selfRegistrations");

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
        cy.wait(["@events", "@selfRegistrations"]);
        cy.get("#BirthdateNumber").should("have.text", "3");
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
});
