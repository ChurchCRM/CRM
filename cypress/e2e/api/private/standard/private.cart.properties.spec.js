/// <reference types="cypress" />

/**
 * Cart-wide person properties (ChurchCRM/CRM#4355).
 * Seed properties: 31 Do Not Email (no prompt), 1 Disabled (prompt), 2 Single Parent (family).
 * People are created for the spec and removed afterward. The Edit Records API user
 * fills the cart, so the action is not admin-only.
 */

describe("API Private Cart - person properties", () => {
    const suffix = Cypress._.random(1e5, 1e6);
    const created = [];
    const NO_PROMPT = 31;
    const WITH_PROMPT = 1;
    const FAMILY_PROPERTY = 2;

    const assignments = (personId) =>
        cy.makePrivateEditRecordsAPICall("GET", `/api/people/properties/person/${personId}`, null, 200).its("body");

    const useCart = (personIds) => {
        cy.makePrivateEditRecordsAPICall("DELETE", "/api/cart/", null, 200);
        if (personIds.length > 0) {
            cy.makePrivateEditRecordsAPICall("POST", "/api/cart/", { Persons: personIds }, 200);
        }
    };

    before(() => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/persons",
            { person: { firstName: `CartpropA${suffix}`, lastName: "Tester" } },
            201,
        ).then(({ body }) => {
            created.push(body.person.id);
        });
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/persons",
            { person: { firstName: `CartpropB${suffix}`, lastName: "Tester" } },
            201,
        ).then(({ body }) => {
            created.push(body.person.id);
        });
    });

    after(() => {
        cy.cleanupPeople(created);
        cy.makePrivateEditRecordsAPICall("DELETE", "/api/cart/", null, 200);
    });

    it("assigns a property with no prompt, stores an empty value, and does not assign it twice", () => {
        useCart(created);

        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/assign-property", { propertyId: NO_PROMPT, value: "ignored" }, 200).then(
            ({ body }) => {
                expect(body).to.include({
                    status: "success",
                    assigned: 2,
                    alreadyHad: 0,
                    message: "People updated: 2. Already had it: 0",
                });
            },
        );

        created.forEach((personId) => {
            assignments(personId).then((rows) => {
                const matches = rows.filter((row) => row.id === NO_PROMPT);
                expect(matches).to.have.length(1);
                expect(matches[0].value).to.eq("");
            });
        });

        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/assign-property", { propertyId: NO_PROMPT }, 200).then(({ body }) => {
            expect(body).to.include({ assigned: 0, alreadyHad: 2, message: "People updated: 0. Already had it: 2" });
        });

        created.forEach((personId) => {
            assignments(personId).then((rows) => {
                expect(rows.filter((row) => row.id === NO_PROMPT)).to.have.length(1);
            });
        });
    });

    it("asks once for a prompted value, skips someone who already has it, and stores N/A for a blank value", () => {
        cy.makePrivateEditRecordsAPICall(
            "POST",
            `/api/people/properties/person/${created[0]}/${WITH_PROMPT}`,
            { value: "Original" },
            200,
        );
        useCart(created);

        cy.makePrivateEditRecordsAPICall(
            "POST",
            "/api/cart/assign-property",
            { propertyId: WITH_PROMPT, value: "New value" },
            200,
        ).then(({ body }) => {
            expect(body).to.include({ assigned: 1, alreadyHad: 1, message: "People updated: 1. Already had it: 1" });
        });

        assignments(created[0]).then((rows) => {
            expect(rows.find((row) => row.id === WITH_PROMPT).value).to.eq("Original");
        });
        assignments(created[1]).then((rows) => {
            expect(rows.find((row) => row.id === WITH_PROMPT).value).to.eq("New value");
        });

        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/remove-property", { propertyId: WITH_PROMPT }, 200);
        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/assign-property", { propertyId: WITH_PROMPT, value: "" }, 200).then(
            ({ body }) => {
                expect(body.assigned).to.eq(2);
            },
        );
        created.forEach((personId) => {
            assignments(personId).then((rows) => {
                expect(rows.find((row) => row.id === WITH_PROMPT).value).to.eq("N/A");
            });
        });
    });

    it("removes a person property from everyone in the cart and reports who did not have it", () => {
        useCart(created);
        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/remove-property", { propertyId: NO_PROMPT }, 200);

        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/assign-property", { propertyId: NO_PROMPT }, 200);
        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/remove-property", { propertyId: NO_PROMPT }, 200).then(({ body }) => {
            expect(body).to.include({
                status: "success",
                removed: 2,
                didNotHave: 0,
                message: "People updated: 2. Did not have it: 0",
            });
        });
        created.forEach((personId) => {
            assignments(personId).then((rows) => {
                expect(rows.filter((row) => row.id === NO_PROMPT)).to.have.length(0);
            });
        });

        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/remove-property", { propertyId: NO_PROMPT }, 200).then(({ body }) => {
            expect(body).to.include({ removed: 0, didNotHave: 2, message: "People updated: 0. Did not have it: 2" });
        });
    });

    it("rejects an empty cart, a bad property id, a missing property, and a family property", () => {
        useCart([]);
        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/assign-property", { propertyId: NO_PROMPT }, 400)
            .its("body.message")
            .should("eq", "Your cart is empty");
        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/remove-property", { propertyId: NO_PROMPT }, 400)
            .its("body.message")
            .should("eq", "Your cart is empty");

        useCart(created);
        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/assign-property", {}, 400)
            .its("body.message")
            .should("eq", "Invalid request data");
        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/assign-property", { propertyId: "nope" }, 400)
            .its("body.message")
            .should("eq", "Invalid request data");
        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/remove-property", { propertyId: 0 }, 400)
            .its("body.message")
            .should("eq", "Invalid request data");
        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/assign-property", { propertyId: 999999 }, 400)
            .its("body.message")
            .should("eq", "Choose a person property");
        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/assign-property", { propertyId: FAMILY_PROPERTY }, 400)
            .its("body.message")
            .should("eq", "Choose a person property");
        cy.makePrivateEditRecordsAPICall("POST", "/api/cart/remove-property", { propertyId: FAMILY_PROPERTY }, 400)
            .its("body.message")
            .should("eq", "Choose a person property");
    });

    it("requires a signed-in user with Edit Records", () => {
        cy.clearCookies();
        cy.apiRequest({
            method: "POST",
            url: "/api/cart/assign-property",
            body: { propertyId: NO_PROMPT },
            headers: { "content-type": "application/json" },
        })
            .its("status")
            .should("eq", 401);
        cy.apiRequest({
            method: "POST",
            url: "/api/cart/remove-property",
            body: { propertyId: NO_PROMPT },
            headers: { "content-type": "application/json" },
        })
            .its("status")
            .should("eq", 401);

        cy.makePrivateNoPermAPICall("POST", "/api/cart/assign-property", {}, 403);
        cy.makePrivateNoPermAPICall("POST", "/api/cart/remove-property", {}, 403);
    });
});
