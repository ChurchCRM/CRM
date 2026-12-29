/// <reference types="cypress" />

import { absoluteUrl } from "../../../support/urls";

describe("Cart to Event (MVC)", () => {
    beforeEach(() => cy.setupAdminSession());

    it("should show empty state when cart is empty", () => {
        cy.visit("event/cart-to-event");
        cy.contains("Your cart is empty").should("be.visible");
    });

    it("should show cart contents after adding a person via the UI", () => {
        // Add a person to the cart from PersonView (same PHP session as /event/)
        cy.intercept("POST", "**/api/cart/").as("addToCart");
        cy.visit("/people/view/3");
        cy.get(".AddToCart[data-cart-id='3']", { timeout: 10000 }).first().click();
        cy.wait("@addToCart").its("response.statusCode").should("eq", 200);

        // Navigate to cart-to-event — should show the person, not the empty state
        cy.visit("event/cart-to-event");
        cy.contains("Check In to Event").should("exist");
        cy.get("#eventId").should("exist");
    });

    it("should report why a check-in was refused instead of failing silently", () => {
        cy.request({
            method: "POST",
            url: absoluteUrl("/event/cart-to-event"),
            form: true,
            body: { eventId: "" },
            followRedirect: false,
        }).its("status").should("eq", 302);
        cy.visit("/event/cart-to-event");
        cy.get("[data-message]").should("have.attr", "data-type", "danger");
    });

    // Note: the #eventId dropdown and submit form only render when the cart
    // is non-empty (the view gates the entire form behind `if ($cartCount > 0)`).
    // Testing event selection + form submission requires the cart to be populated
    // in the same PHP session as the /event/ entry point, which is not reliably
    // achievable from Cypress (the /api/ and /event/ entry points may use
    // different PHP sessions). The POST → redirect → /event/checkin/{id} path
    // is covered by the API tests (private.calendar.events-checkin.spec.js).
});
