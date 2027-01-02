/// <reference types="cypress" />
import { ALL_EVENTS } from "../../../support/event-list";

describe("Event offering amount (#261)", () => {
    const runId = Date.now();
    const title = `OfferingEvent${runId}`;
    const eventIds = [];

    const api = (method, url, body, status = 200) =>
        cy.makePrivateAdminAPICall(method, url, body, status);

    after(() => {
        cy.setupAdminSession();
        eventIds.forEach((eid) => {
            api("DELETE", `/api/events/${eid}`, null, [200, 404]);
        });
    });

    it("enters, displays formatted offering amount, clears it, and rejects negative values", () => {
        const curTitle = `${title}-${Cypress.currentRetry || 0}`;
        let eventId = null;
        cy.setupAdminSession();

        // Create an isolated test event and open the editor
        api("POST", "/api/events", {
            Type: 1,
            Title: curTitle,
            Desc: "",
            Text: "",
            Start: "2091-06-01 09:00:00",
            End: "2091-06-01 10:00:00",
            PinnedCalendars: [],
        }).then(({ body }) => {
            eventId = Number(body.eventId);
            eventIds.push(eventId);
        });

        cy.then(() => {
            cy.visit(`/event/editor/${eventId}`);
            cy.contains("button", "Show more options", { timeout: 20000 }).click();
            cy.get("#eventOfferingAmountInput").closest(".input-group").find(".input-group-text").should("contain.text", "$");
            cy.get("#eventOfferingAmountInput").clear().type("125.5");
            cy.get("#event-editor-save").click();
            cy.location("pathname", { timeout: 20000 }).should("include", "/event/dashboard");
        });

        // View displays formatted offering amount
        cy.then(() => {
            cy.visit(`/event/view/${eventId}`);
            cy.contains("dt", "Offering").next("dd").should("contain.text", "125.50");
        });

        // Shared event list API must omit OfferingAmount
        cy.then(() => {
            api("GET", ALL_EVENTS).then(({ body }) => {
                const list = body.Events || body;
                const row = Array.isArray(list) ? list.find((e) => Number(e.Id) === eventId) : undefined;
                expect(row, "created event is listed").to.exist;
                expect(row).to.not.have.property("OfferingAmount");
            });
        });

        // Ordinary title-only edit must not overwrite a concurrent offering update
        cy.then(() => {
            cy.visit(`/event/editor/${eventId}`);
            cy.get("#event-title-input", { timeout: 20000 }).clear().type(`${curTitle}Renamed`);
            api("POST", `/api/events/${eventId}`, { OfferingAmount: "250.00" });
            cy.get("#event-editor-save").click();
            cy.location("pathname", { timeout: 20000 }).should("include", "/event/dashboard");
            cy.visit(`/event/view/${eventId}`);
            cy.contains("dt", "Offering").next("dd").should("contain.text", "250.00");
        });

        // Negative value is rejected with 400
        cy.then(() => {
            api("POST", `/api/events/${eventId}`, { OfferingAmount: "-10" }, 400);
        });

        // Clearing removes the Offering row from the event view
        cy.then(() => {
            cy.visit(`/event/editor/${eventId}`);
            cy.contains("button", "Show more options", { timeout: 20000 }).click();
            cy.get("#eventOfferingAmountInput").clear();
            cy.get("#event-editor-save").click();
            cy.location("pathname", { timeout: 20000 }).should("include", "/event/dashboard");
        });

        cy.then(() => {
            cy.visit(`/event/view/${eventId}`);
            cy.contains("dt", "Offering").should("not.exist");
        });
    });
});
