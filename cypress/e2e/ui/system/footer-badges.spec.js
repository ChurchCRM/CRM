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
