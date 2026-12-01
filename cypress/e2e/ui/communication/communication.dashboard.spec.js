/// <reference types="cypress" />

describe("Communication Menu and Dashboards", () => {
    beforeEach(() => cy.setupAdminSession());

    it("Communication menu opens to Email and Text", () => {
        cy.visit("people/dashboard");
        cy.get("#sidebar-menu").contains("Communication").click();
        cy.get("#sidebar-menu").contains("Email").should("be.visible");
        cy.get("#sidebar-menu").contains("Text").should("be.visible");
    });

    it("keeps the People cleanup links below Email History", () => {
        cy.visit("/people/email");
        cy.get("#email-log-card").nextAll("#email-tools-card").within(() => {
            cy.contains("h3", "Email Tools");
            cy.contains("a", "Duplicates").should("have.attr", "href").and("match", /\/people\/email\/duplicate$/);
            cy.contains("a", "People Without Emails").should("have.attr", "href").and("match", /\/people\/email\/missing$/);
        });
    });

    it("Email Settings shows the integrations and the settings form", () => {
        cy.visit("admin/email");
        cy.contains("Email Integrations");
        cy.contains("SMTP");
        cy.contains("Mailchimp");
        cy.get("#email-settings-form").within(() => {
            cy.contains("Enable Email");
            cy.contains("SMTP Host");
        });
        cy.get("#iDoNotEmailPropertyId").should("exist");
        cy.contains("label", "Do Not Email Property");
    });

    it("Text page shows the SMS status and links an admin to its setting", () => {
        cy.visit("people/text");
        cy.contains("h2", "Text");
        cy.contains("SMS Integration");
        cy.get(".alert").should("exist");
        cy.contains("Text Tools");
        cy.get(".page-header a[href$='/admin/settings#textMessageSettings']").should("contain", "Text Settings");
    });
});

describe("Email dashboard operations", () => {
    it("lets an administrator search and narrow another sender's history", () => {
        cy.setupPersonaSession("admin-finance-disabled");
        cy.intercept("GET", "**/api/email/log?*").as("emailLog");
        cy.visit("/people/email");
        cy.wait("@emailLog");

        cy.get("#email-disabled-banner").should("not.exist");
        cy.get("#main-content .card").first().should("have.id", "email-log-card");
        cy.get(".page-header").within(() => {
            cy.contains("a", "Email Settings").should("have.attr", "href").and("match", /\/admin\/email$/);
            cy.contains("a", "Email Debug").should("have.attr", "href").and("match", /\/admin\/email\/debug$/);
        });
        cy.contains("#email-log-table tbody tr", "Welcome to the choir").should("be.visible");

        cy.get("#email-log-sent-by").select("1");
        cy.wait("@emailLog").its("request.query.sentBy").should("eq", "1");
        cy.get("#email-log-table tbody").should("not.contain.text", "Happy Birthday from Main St. Cathedral");

        cy.get("#email-log-status").select("failed");
        cy.wait("@emailLog").its("request.query.status").should("eq", "failed");
        cy.contains("#email-log-table tbody tr", "Potluck this Sunday").should("have.attr", "data-email-status", "failed");
        cy.get("#email-log-table tbody").should("not.contain.text", "Welcome to the choir");

        cy.get("#email-log-kind").select("birthday");
        cy.wait("@emailLog").its("response.body.total").should("eq", 0);
        cy.get("#email-log-table tbody .dt-empty").should("be.visible");
        cy.get("#email-log-kind").select("composer");
        cy.wait("@emailLog").its("request.query.kind").should("eq", "composer");

        cy.get("#email-log-card .dt-search input").type("Potluck this Sunday");
        cy.contains("#email-log-table tbody tr", "Potluck this Sunday").should("be.visible");
        cy.get("#email-log-table tbody tr[data-email-log-row]").should("have.length", 1);
    });

    it("guides a staff member with no sends to the composer", () => {
        cy.setupPersonaSession("office-staff");
        cy.intercept("GET", "**/api/people/emails").as("peopleEmails");
        cy.visit("/people/email");
        cy.get("#email-log-empty").should("contain.text", "No emails have been sent yet.")
            .and("contain.text", "Use Email All to compose your first message.");
        cy.get("#email-log-facets").should("not.exist");

        cy.get(".page-header [data-email-endpoint='people/emails']").click();
        cy.wait("@peopleEmails").its("response.statusCode").should("eq", 200);
        cy.get("#crm-email-composer-modal").should("be.visible");
    });
});

describe("Email dashboard with sending disabled", () => {
    let originalEmailSetting;

    before(() => {
        cy.getSystemConfig("bEnabledEmail").then((value) => { originalEmailSetting = value; });
        cy.setSystemConfig("bEnabledEmail", "0");
    });

    after(() => cy.restoreSystemConfig("bEnabledEmail", originalEmailSetting));

    it("shows the warning above history and lets staff read a previous message", () => {
        cy.setupAdminSession();
        cy.visit("/people/email");
        cy.get("#email-disabled-banner").should("contain.text", "Email is Disabled");
        cy.get("#email-disabled-banner").next().should("have.id", "email-log-card");
        cy.get(".page-header [data-email-composer]").should("not.exist");
        cy.contains("#email-log-table a", "Welcome to the choir").click();
        cy.get("#email-history-modal").should("be.visible").and("contain.text", "Welcome to the choir");
    });
});

describe("Group Contact Dropdowns", () => {
    beforeEach(() => cy.setupAdminSession());

    it("Email composer button opens modal with Copy and Client actions", () => {
        cy.visit("/groups/view/9");
        cy.intercept("GET", "**/api/groups/9/emails").as("groupEmails");
        // Click the email composer button (replaces old dropdown)
        cy.get("[data-email-composer]").click();
        cy.wait("@groupEmails");
        // Modal should appear with Copy Addresses and Open in Email Client buttons
        cy.get("#crm-email-composer-modal").should("be.visible");
        cy.get("#crm-email-copy-btn").should("exist");
        cy.get("#crm-email-client-btn").should("exist");
    });

    it("Text dropdown populates on click", () => {
        cy.visit("/groups/view/9");
        cy.get("#textDropdownBtn").click();
        cy.get("#textDropdownMenu", { timeout: 10000 }).within(() => {
            // Either shows phone options or "No phone numbers"
            cy.get(".dropdown-item").should("have.length.at.least", 1);
        });
    });
});

describe("Photo Gallery Action Icons", () => {
    beforeEach(() => cy.setupStandardSession());

    it("shows the contact icons on each card and Not Classified for unclassified people", () => {
        cy.visit("people/photos?photosOnly=0");
        cy.get("#photo-grid .card", { timeout: 10000 }).first().within(() => {
            // Icons stay on the card even when disabled
            cy.get(".fa-phone").should("exist");
            cy.get(".fa-envelope").should("exist");
        });
        cy.contains("Not Classified").should("exist");
    });
});

describe("Text page auto-save", () => {
    beforeEach(() => cy.setupAdminSession());

    let originalProperty;

    before(() => {
        cy.getSystemConfig("iDoNotSmsPropertyId").then((value) => { originalProperty = value; });
    });

    after(() => cy.restoreSystemConfig("iDoNotSmsPropertyId", originalProperty));

    it("an administrator auto-saves the Do Not SMS property", () => {
        cy.intercept("POST", "**/admin/api/system/config/iDoNotSmsPropertyId").as("saveProperty");
        cy.visit("/admin/settings");
        cy.get("#textMessageSettings").contains("Do Not SMS Property");
        cy.get("#textMessageSettings .settings-panel-save").should("not.exist");
        cy.get("#textMessageSettings .settings-panel-fields").should("not.be.disabled");
        cy.get("#textMessageSettings select[name='iDoNotSmsPropertyId'] option").then(($options) => {
            const next = [...$options].find((option) => option.value !== originalProperty && option.value !== "").value;
            cy.get("#textMessageSettings select[name='iDoNotSmsPropertyId']").select(next);
            cy.wait("@saveProperty").then(({ request, response }) => {
                expect(request.body.value).to.eq(next);
                expect(response.statusCode).to.eq(200);
            });
            cy.request("/admin/api/system/config/iDoNotSmsPropertyId").its("body.value").should("eq", next);
            cy.reload();
            cy.get("#textMessageSettings .settings-panel-fields").should("not.be.disabled");
            cy.get("#textMessageSettings select[name='iDoNotSmsPropertyId']").should("have.value", next);
        });
    });
});
