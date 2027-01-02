/// <reference types="cypress" />

import { setNoFinanceAddEvent } from "../../../../support/event-fixtures";

/** An event creator without Finance permission can neither write nor read offering amounts. */
describe("Event offering amount permission", () => {
    const event = {
        Type: 1,
        Title: `OfferingPermission${Date.now()}`,
        Desc: "",
        Text: "",
        Start: "2091-07-01 09:00:00",
        End: "2091-07-01 10:00:00",
        PinnedCalendars: [],
    };
    const eventIds = [];

    const asNoFinance = (method, url, body, status = 200) =>
        cy.readEnv("nofinance.api.key").then((key) => cy.makePrivateAPICall(key, method, url, body, status));

    const createEvent = (request) =>
        request("POST", "/api/events", event).then(({ body }) => {
            eventIds.push(Number(body.eventId));
            return cy.wrap(Number(body.eventId));
        });

    before(() => setNoFinanceAddEvent(true));

    after(() => {
        setNoFinanceAddEvent(false);
        eventIds.forEach((id) => {
            cy.makePrivateAdminAPICall("DELETE", `/api/events/${id}`, null, [200, 404]);
        });
    });

    it("refuses OfferingAmount on create", () => {
        // The same user can create the event without it, so the 403 comes from Finance.
        createEvent(asNoFinance);
        asNoFinance("POST", "/api/events", { ...event, OfferingAmount: "10.00" }, 403);
    });

    it("refuses OfferingAmount on update and omits it on read", () => {
        createEvent((...args) => cy.makePrivateAdminAPICall(...args)).then((id) => {
            cy.makePrivateAdminAPICall("POST", `/api/events/${id}`, { OfferingAmount: "75.00" });
            asNoFinance("POST", `/api/events/${id}`, { OfferingAmount: "10.00" }, 403);
            asNoFinance("GET", `/api/events/${id}`).its("body").should("not.have.property", "OfferingAmount");
            cy.makePrivateAdminAPICall("GET", `/api/events/${id}`).its("body.OfferingAmount").should("eq", "75.00");
        });
    });
});
