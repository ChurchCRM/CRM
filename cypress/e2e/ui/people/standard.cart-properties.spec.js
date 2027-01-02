/// <reference types="cypress" />

/**
 * Staff task: set and clear a person property for everyone in the cart
 * without opening each record (ChurchCRM/CRM#4355).
 *
 * People are created with the admin API key before login. cy.adminRequestLogin()
 * then starts a browser session, and the cart is filled with cy.request so the
 * page and the API share that session.
 */

describe("Cart person properties", () => {
    const suffix = Cypress._.random(1e5, 1e6);
    const created = [];

    const propertyCard = () => cy.contains("h4", "Properties").closest(".mb-4");

    const chooseProperty = (name, value) => {
        cy.get(".bootbox #cart-property-select").should("be.visible").select(name);
        if (value === undefined) {
            cy.get("#cart-property-value-wrap").should("have.class", "d-none");
        } else {
            cy.get("#cart-property-value-wrap").should("not.have.class", "d-none");
            cy.get("#cart-property-value").clear().type(value);
        }
        cy.get(".bootbox .bootbox-accept").click();
        // The dialog must close before the next cart button is clicked. A confirm
        // during the fade-in used to leave it open and cover that button.
        cy.get(".bootbox").should("not.exist");
    };

    before(() => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/persons",
            { person: { firstName: `CartuiA${suffix}`, lastName: "Tester" } },
            201,
        ).then(({ body }) => {
            created.push(body.person.id);
        });
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/persons",
            { person: { firstName: `CartuiB${suffix}`, lastName: "Tester" } },
            201,
        ).then(({ body }) => {
            created.push(body.person.id);
        });
    });

    after(() => {
        cy.cleanupPeople(created);
    });

    it("assigns and removes a person property for everyone in the cart", () => {
        cy.adminRequestLogin();
        cy.then(() => {
            cy.request("DELETE", "/api/cart/");
            cy.request("POST", "/api/cart/", { Persons: created });
            // A browser session without the CSRF token is refused; the dialog below sends it.
            cy.request({ method: "POST", url: "/api/cart/remove-property", body: { propertyId: 31 }, failOnStatusCode: false })
                .its("status")
                .should("eq", 403);
        });

        cy.intercept("POST", "**/api/cart/assign-property").as("assignProperty");
        cy.intercept("POST", "**/api/cart/remove-property").as("removeProperty");

        cy.visit("/people/cart");
        cy.waitForLocales();
        cy.get("#cart-assign-property").should("be.visible");
        cy.get("#cart-remove-property").should("be.visible");
        cy.get("#cart-dropdown-menu #emptyCartToGroup", { timeout: 10000 }).should("exist");
        cy.get("#cart-dropdown-menu .js-cart-assign-property", { timeout: 10000 }).should("exist");
        cy.get("#cart-dropdown-menu").closest(".nav-item").find("[data-bs-toggle='dropdown']").click();
        cy.get("#cart-dropdown-menu .js-cart-assign-property").should("be.visible").click();
        chooseProperty("Do Not Email");
        cy.wait("@assignProperty").its("response.body").should("include", { assigned: 2, alreadyHad: 0 });
        cy.contains("#crm-toasts .toast", "People updated: 2. Already had it: 0").should("be.visible");

        cy.get("#cart-assign-property").click();
        chooseProperty("Do Not Email");
        cy.wait("@assignProperty").its("response.body").should("include", { assigned: 0, alreadyHad: 2 });
        cy.contains("#crm-toasts .toast", "People updated: 0. Already had it: 2").should("be.visible");

        created.forEach((personId) => {
            cy.visit(`/people/view/${personId}`);
            propertyCard().find("strong").filter(":contains('Do Not Email')").should("have.length", 1);
        });

        cy.visit("/people/cart");
        cy.get("#cart-assign-property").click();
        chooseProperty("Disabled", "Uses a cane");
        cy.wait("@assignProperty").then(({ request, response }) => {
            expect(request.body).to.include({ value: "Uses a cane" });
            expect(response.body).to.include({ assigned: 2, alreadyHad: 0 });
        });
        cy.contains("#crm-toasts .toast", "People updated: 2. Already had it: 0").should("be.visible");

        cy.get("#cart-assign-property").click();
        chooseProperty("Disabled", "Should not replace");
        cy.wait("@assignProperty").its("response.body").should("include", { assigned: 0, alreadyHad: 2 });

        created.forEach((personId) => {
            cy.visit(`/people/view/${personId}`);
            propertyCard().should("contain", "Uses a cane").and("not.contain", "Should not replace");
            propertyCard().find("strong").filter(":contains('Disabled')").should("have.length", 1);
        });

        cy.visit("/people/cart");
        cy.get("#cart-remove-property").click();
        cy.get(".bootbox #cart-property-select").should("be.visible").select("Do Not Email");
        cy.contains(".bootbox", "This removes the property from everyone in the cart.").should("be.visible");
        cy.get(".bootbox .bootbox-accept").click();
        cy.get(".bootbox").should("not.exist");
        cy.wait("@removeProperty").its("response.body").should("include", { removed: 2, didNotHave: 0 });
        cy.contains("#crm-toasts .toast", "People updated: 2. Did not have it: 0").should("be.visible");

        cy.get("#cart-remove-property").click();
        cy.get(".bootbox #cart-property-select").should("be.visible").select("Disabled");
        cy.get(".bootbox .bootbox-accept").click();
        cy.get(".bootbox").should("not.exist");
        cy.wait("@removeProperty").its("response.body").should("include", { removed: 2, didNotHave: 0 });

        created.forEach((personId) => {
            cy.visit(`/people/view/${personId}`);
            propertyCard().should("contain", "No properties assigned.");
        });
    });
});
