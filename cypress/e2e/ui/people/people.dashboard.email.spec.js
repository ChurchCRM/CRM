/// <reference types="cypress" />

import { createPersonInEditor } from "../../../support/person-editor";

/**
 * People Dashboard — email composer button integration tests.
 *
 * The old mailto: dropdown links have been replaced by a single
 * "Email All" button that opens the in-app email composer modal.
 * This spec verifies the new behavior:
 *  - The composer button is rendered when email is enabled.
 *  - Clicking it opens the modal (waits for the /api/people/emails fetch).
 *  - The modal shows a recipient count and action buttons.
 *  - The church default address (sToEmailAddress) is exposed once via
 *    window.CRM.comm.defaultEmailToAddress and offered by the composer as a removable
 *    recipient (see private.email-endpoints.spec.js for the API spec).
 */

describe("People Dashboard — email composer button", () => {
    let optOutPersonId;

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        if (optOutPersonId) {
            cy.cleanupPeople([optOutPersonId]);
        }
    });

    it("shows a single 'Email All' button (not a dropdown) when email is enabled", () => {
        cy.visit("/people/dashboard");
        // The button has the data-email-composer attribute
        cy.get("[data-email-composer][data-email-endpoint='people/emails']").should("be.visible");
        // No old-style dropdown toggles for email
        cy.contains(".dropdown-toggle", "Email All").should("not.exist");
        cy.contains(".dropdown-toggle", "Email BCC").should("not.exist");
    });

    it("clicking Email All opens the composer modal with recipients", () => {
        cy.visit("/people/dashboard");

        // Intercept the API call
        cy.intercept("GET", "**/api/people/emails").as("emailsApi");

        cy.get("[data-email-composer][data-email-endpoint='people/emails']").click();

        cy.wait("@emailsApi").its("response.statusCode").should("eq", 200);

        // Modal should appear
        cy.get("#crm-email-composer-modal").should("be.visible");

        // Should show the modal title and action buttons
        cy.get("#crm-email-composer-modal .modal-title").should("contain.text", "Email");
        cy.get("#crm-email-copy-btn").should("be.visible");
        cy.get("#crm-email-client-btn").should("be.visible");
    });

    it("modal shows a recipient count badge when people have emails", () => {
        cy.visit("/people/dashboard");
        cy.intercept("GET", "**/api/people/emails").as("emailsApi");

        cy.get("[data-email-composer][data-email-endpoint='people/emails']").click();
        cy.wait("@emailsApi");

        // The badge should show a positive number
        cy.get("#crm-email-composer-modal .modal-title .badge")
            .invoke("text")
            .then((text) => {
                expect(parseInt(text.trim(), 10)).to.be.at.least(1);
            });
    });

    it("excludes a person with the seeded Do Not Email property from Email All", () => {
        const email = `opt-out-${Date.now()}@example.com`;
        createPersonInEditor({
            FirstName: "Email",
            LastName: "OptOut",
            Email: email,
            Gender: 1,
            Classification: 1,
            Family: 1,
        }).then((personId) => {
            optOutPersonId = personId;
            cy.request("/api/people/emails").its("body.emails").should("include", email);

            cy.intercept("POST", `**/api/people/properties/person/${personId}/*`).as("assignProperty");
            cy.visit(`/people/view/${personId}`);
            cy.get("#add-person-property-btn").click();
            cy.focused().should("have.id", "add-person-property-modal");
            cy.get("#input-person-properties").select("Do Not Email");
            cy.get("#assign-property-btn").click();
            cy.wait("@assignProperty").its("response.body.success").should("eq", true);
            cy.contains(".list-group-item", "Do Not Email").should("be.visible");

            cy.intercept("GET", "**/api/people/emails").as("optOutMailingList");
            cy.visit("/people/dashboard");
            cy.get("[data-email-composer][data-email-endpoint='people/emails']").click();
            cy.wait("@optOutMailingList").its("response.body.emails").should("not.include", email);
            cy.get("#crm-email-composer-modal details summary").click();
            cy.get("#crm-email-composer-modal .email-recipient-list")
                .should("be.visible")
                .and("not.contain.text", email);
        });
    });
});

describe("People Dashboard — age distribution chart", () => {
    beforeEach(() => cy.setupAdminSession());

    it("renders the age distribution chart via ApexCharts", () => {
        cy.visit("/people/dashboard");

        cy.contains("Age Distribution").should("be.visible");

        // The #age-stats-bar container is always present; ApexCharts must
        // actually draw into it (SVG/canvas), not just leave it empty —
        // catches chart-library regressions (e.g. major version bumps)
        // that a container-existence check alone would miss.
        cy.get("#age-stats-bar").should("exist");
        cy.get("#age-stats-bar .apexcharts-canvas").should("exist");
        cy.get("#age-stats-bar svg.apexcharts-svg").should("exist");
    });
});
