/// <reference types="cypress" />

describe("Staff dashboard badges", () => {
    it("shows the current Calendar, Finance, Fundraiser, and Self Registration counts", () => {
        cy.setupAdminSession();
        cy.intercept({ method: "GET", pathname: "**/api/calendar/events-counters" }, {
            body: { Birthdays: 3, Anniversaries: 4, Events: 5 },
        });
        cy.intercept("GET", "**/api/deposits/open-count", { body: { count: 2 } });
        cy.intercept("GET", "**/api/fundraisers/active-count", { body: { count: 1 } });
        cy.intercept("GET", "**/api/persons/self-register/count", { body: { count: 6 } });
        cy.intercept("POST", "**/api/background/timerjobs", { body: { ran: false } }).as("timerJobs");

        cy.visit("/people/dashboard");

        cy.get("#BirthdateNumber").should("have.text", "3");
        cy.get("#AnniversaryNumber").should("have.text", "4");
        cy.get("#EventsNumber").should("have.text", "5");
        cy.get("#openDeposits").should("have.text", "2");
        cy.get("#activeFundraisers").should("have.text", "1");
        cy.get("#selfRegisterPending").should("have.text", "6").and("not.have.class", "d-none");
        cy.get("#selfRegisterDashboardCount").should("have.text", "6");
        cy.wait("@timerJobs");
    });
});
