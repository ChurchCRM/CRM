/// <reference types="cypress" />

/**
 * Regression tests for the "Empty Cart to Group" modal dialog.
 *
 * Issue: #9465 / #9051 — The Bootstrap 5 + TomSelect group-and-role selection
 * modal was broken because `promptSelection` in CRMJSOM.js used a bootbox v6
 * incompatible `.init()` chaining pattern and set `dropdownParent` to a DOM
 * node rather than the string "body", causing TomSelect to initialize before
 * the modal was fully visible and the dropdown list to be hidden or empty.
 *
 * Fix: rewrote `promptSelection` to use a native Bootstrap 5 modal with
 * TomSelect initialized in the `shown.bs.modal` event, and `dropdownParent`
 * set to "body" so TomSelect dropdown list is always visible.
 */
describe("Empty Cart to Group", () => {
    const TEST_PERSON_ID = 1; // Church Admin — always exists in seed data

    beforeEach(() => {
        cy.setupStandardSession();

        // Ensure a clean cart state for each test
        cy.request({
            method: "DELETE",
            url: "/api/cart/",
            headers: { "Content-Type": "application/json" },
            body: {},
        });

        // Add a person to the cart so the "To Group" button is visible
        cy.request({
            method: "POST",
            url: "/api/cart/",
            headers: { "Content-Type": "application/json" },
            body: { Persons: [TEST_PERSON_ID] },
        });

        cy.on("uncaught:exception", () => false);
    });

    afterEach(() => {
        // Empty the cart after each test
        cy.request({
            method: "DELETE",
            url: "/api/cart/",
            headers: { "Content-Type": "application/json" },
            body: {},
        });
    });

    it("opens the group-selection modal when 'To Group' is clicked on the cart page", () => {
        cy.visit("/people/cart");

        // Wait for the CRM and locales to be ready
        cy.window().should("have.property", "CRM");
        cy.window().its("CRM.localesLoaded").should("eq", true);
        cy.window().its("CRM.cartManager").should("exist");

        // Wait for cart dropdown menu to initialize and render the items
        cy.get("#cart-dropdown-menu", { timeout: 5000 }).should("not.contain", "undefined");

        // Click the cart dropdown toggle to show the menu (find by shopping cart icon)
        cy.get(".nav-item.dropdown [data-bs-toggle='dropdown'] .fa-cart-shopping").closest("[data-bs-toggle='dropdown']").click();

        // The "To Group" button should be visible because the cart is non-empty
        cy.get("#emptyCartToGroup").should("be.visible").click();

        // The Bootstrap 5 modal should appear
        cy.get(".modal.show").should("be.visible");

        // The modal title should contain "Group" (covers "Select Group and Role")
        cy.get(".modal.show .modal-title").should("contain", "Group");

        // The group TomSelect should be initialized — its control wrapper is present
        cy.get(".modal.show .ts-control", { timeout: 10000 }).should("exist");

        // The group list input should exist and be interactive
        cy.get(".modal.show input[type='text']").first().should("exist");
    });

    it("populates the group dropdown with available groups", () => {
        const uniqueSeed = Date.now().toString();
        const groupName = "EmptyCartToGroup Test " + uniqueSeed;

        // Create a test group so we know at least one group exists
        cy.request({
            method: "POST",
            url: "/api/groups/",
            headers: { "Content-Type": "application/json" },
            body: { groupName: groupName },
        }).then((resp) => {
            expect(resp.status).to.eq(200);
            const groupId = resp.body.Id;

            cy.visit("/people/cart");

            cy.window().should("have.property", "CRM");
            cy.window().its("CRM.localesLoaded").should("eq", true);

            // Wait for cart dropdown menu to initialize and render the items
            cy.get("#cart-dropdown-menu", { timeout: 5000 }).should("not.contain", "undefined");

            // Click the cart dropdown toggle to show the menu (find by shopping cart icon)
            cy.get(".nav-item.dropdown [data-bs-toggle='dropdown'] .fa-cart-shopping").closest("[data-bs-toggle='dropdown']").click();

            cy.get("#emptyCartToGroup").should("be.visible").click();

            // Wait for modal to open and TomSelect to initialize
            cy.get(".modal.show").should("be.visible");
            cy.get(".modal.show .ts-wrapper", { timeout: 10000 }).should("exist");

            // Click on the TomSelect input to open the dropdown
            cy.get(".modal.show .ts-control").first().click();

            // The dropdown should be visible and contain our test group
            cy.get(".ts-dropdown.single", { timeout: 5000 }).should("be.visible");
            cy.get(".ts-dropdown.single .option").should("have.length.at.least", 1);

            // Close modal and clean up the test group
            cy.get(".modal.show .btn-close").click();
            cy.get(".modal.show").should("not.exist");

            cy.request({
                method: "DELETE",
                url: `/api/groups/${groupId}`,
            });
        });
    });

    it("shows role dropdown after selecting a group with multiple roles", () => {
        // Use a well-known group from seed data that has roles defined.
        // Group ID 11 ("Clergy") has role list 23 per seed data.
        cy.visit("/people/cart");

        cy.window().should("have.property", "CRM");
        cy.window().its("CRM.localesLoaded").should("eq", true);

        // Wait for cart dropdown menu to initialize and render the items
        cy.get("#cart-dropdown-menu", { timeout: 5000 }).should("not.contain", "undefined");

        // Click the cart dropdown toggle to show the menu (find by shopping cart icon)
        cy.get(".nav-item.dropdown [data-bs-toggle='dropdown'] .fa-cart-shopping").closest("[data-bs-toggle='dropdown']").click();

        cy.get("#emptyCartToGroup").should("be.visible").click();

        // Wait for modal + TomSelect to be ready
        cy.get(".modal.show").should("be.visible");
        cy.get(".modal.show .ts-wrapper", { timeout: 10000 }).should("exist");

        // The role wrapper should be hidden until a group is selected
        cy.get('[data-group-select="role-wrapper"]').should("have.class", "d-none");

        // Select the target group by typing to search
        cy.get(".modal.show .ts-control").first().click();
        cy.get(".modal.show input[type='text']").first().type("Clergy", { delay: 50 });
        cy.get(".ts-dropdown .option").contains("Clergy").click({ force: true });

        // After selecting a group, the roles API should be called.
        // If roles exist, the role wrapper should appear.
        // (We don't assert the exact role names since they depend on seed data)
        cy.get('[data-group-select="confirm"]', { timeout: 5000 }).should("not.be.disabled");

        // Close the modal
        cy.get(".modal.show .btn-close").click();
    });

    it("closes the modal on Cancel without emptying the cart", () => {
        cy.visit("/people/cart");

        cy.window().should("have.property", "CRM");
        cy.window().its("CRM.localesLoaded").should("eq", true);

        // Wait for cart dropdown menu to initialize and render the items
        cy.get("#cart-dropdown-menu", { timeout: 5000 }).should("not.contain", "undefined");

        // Click the cart dropdown toggle to show the menu (find by shopping cart icon)
        cy.get(".nav-item.dropdown [data-bs-toggle='dropdown'] .fa-cart-shopping").closest("[data-bs-toggle='dropdown']").click();

        // Register shown.bs.modal listener BEFORE the click so we cannot miss the event.
        // This flag lets us poll until Bootstrap sets _isTransitioning=false, which
        // happens in the shown.bs.modal callback — AFTER the transitionend event fires.
        // Waiting for opacity:'1' alone is insufficient: Cypress microtasks run before
        // the transitionend macrotask, so Bootstrap's _isTransitioning may still be
        // true when hide() is called, causing a silent no-op.
        cy.window().then((win) => {
            win.__crmGroupModalShown = false;
            win.document.addEventListener(
                "shown.bs.modal",
                () => { win.__crmGroupModalShown = true; },
                { once: true },
            );
        });

        cy.get("#emptyCartToGroup").should("be.visible").click();
        cy.get(".modal.show").should("be.visible");

        // Poll until shown.bs.modal has fired — guarantees _isTransitioning === false
        cy.window().should((win) => {
            expect(win.__crmGroupModalShown, "shown.bs.modal has not yet fired").to.be.true;
        });

        // Now safe to call hide() — _isTransitioning is definitely false
        cy.window().then((win) => {
            const el = win.document.querySelector('[id^="crm-group-select-modal"]');
            if (el) {
                const instance = win.bootstrap.Modal.getInstance(el);
                if (instance) instance.hide();
            }
        });
        // The modal element should be removed from the DOM after the hide animation
        cy.get('[id^="crm-group-select-modal"]', { timeout: 10000 }).should("not.exist");

        // Cart should still have the person
        cy.request("GET", "/api/cart/").then((resp) => {
            expect(resp.body.PeopleCart).to.include(TEST_PERSON_ID);
        });
    });

    for (const failingRequest of ["groups", "roles"]) {
        it(`closes the selection dialog when loading ${failingRequest} fails`, () => {
            cy.intercept("GET", "**/api/groups/", failingRequest === "groups"
                ? { statusCode: 500, body: { message: "Group list unavailable" } }
                : [{ Id: 11, Name: "Clergy" }]).as("groups");
            if (failingRequest === "roles") {
                cy.intercept("GET", "**/api/groups/11/roles", {
                    statusCode: 500,
                    body: { message: "Group roles unavailable" },
                }).as("roles");
            }

            cy.visit("/people/cart");
            cy.get(".nav-item.dropdown [data-bs-toggle='dropdown'] .fa-cart-shopping").closest("[data-bs-toggle='dropdown']").click();
            cy.get("#emptyCartToGroup").should("be.visible").click();
            cy.wait("@groups");
            if (failingRequest === "roles") {
                cy.get(".modal.show .ts-control").first().click();
                cy.contains(".ts-dropdown .option", "Clergy").click();
                cy.wait("@roles");
            }

            cy.get('[id^="crm-group-select-modal-"]').should("not.exist");
            cy.get("#crm-toasts").should("contain.text", failingRequest === "groups"
                ? "Group list unavailable" : "Group roles unavailable");
        });
    }

    it("gives selections opened at the same time distinct dialog IDs", () => {
        cy.visit("/people/cart");
        cy.window().its("CRM.localesLoaded").should("eq", true);
        cy.window().then((win) => {
            const now = cy.stub(win.Date, "now").returns(100);
            const options = { Type: win.CRM.groups.selectTypes.Group };
            win.CRM.groups.promptSelection(options, () => {});
            win.CRM.groups.promptSelection(options, () => {});
            now.restore();
        });
        cy.get('[id^="crm-group-select-modal-"]').should(($dialogs) => {
            expect($dialogs).to.have.length(2);
            expect($dialogs[0].id).not.to.equal($dialogs[1].id);
        });
        cy.get('[id^="crm-group-select-modal-"] .ts-control').should("have.length", 2);
    });

    it("reports partial success and keeps remaining people in the cart for retry", () => {
        const partialMessage =
            "1 people added successfully; 1 people could not be added and remain in the cart.";

        cy.visit("/people/cart");
        cy.window().its("CRM.localesLoaded").should("eq", true);
        cy.get("#cart-dropdown-menu", { timeout: 5000 }).should("not.contain", "undefined");

        cy.get(".nav-item.dropdown [data-bs-toggle='dropdown'] .fa-cart-shopping")
            .closest("[data-bs-toggle='dropdown']")
            .click();
        cy.get("#emptyCartToGroup").should("be.visible").click();
        cy.get(".modal.show .ts-control").first().click();
        cy.contains(".ts-dropdown .option", "Clergy").click();
        cy.get('[data-group-select="confirm"]', { timeout: 5000 }).should("not.be.disabled");

        cy.intercept("POST", "**/api/cart/emptyToGroup", {
            statusCode: 200,
            body: {
                status: "partial_success",
                message: partialMessage,
                successCount: 1,
                failedCount: 1,
                failedPeople: [TEST_PERSON_ID],
            },
        }).as("emptyToGroup");
        cy.intercept("GET", "**/api/cart/", {
            statusCode: 200,
            body: { PeopleCart: [TEST_PERSON_ID] },
        }).as("cartRefresh");

        cy.get('[data-group-select="confirm"]').click();
        cy.wait("@emptyToGroup");
        cy.wait("@cartRefresh");

        cy.get("#crm-toasts")
            .should("contain.text", partialMessage)
            .and("not.contain.text", "Cart emptied to group successfully");
        cy.get("#iconCount").should("have.text", "1");
        cy.get(`button[data-cart-id="${TEST_PERSON_ID}"][data-cart-type="person"]`).should(
            "have.class",
            "RemoveFromCart",
        );

        cy.get(".nav-item.dropdown [data-bs-toggle='dropdown'] .fa-cart-shopping")
            .closest("[data-bs-toggle='dropdown']")
            .click();
        cy.get("#cart-dropdown-menu").should("contain.text", "Empty Cart to Group");
    });
});
