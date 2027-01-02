/// <reference types="cypress" />

// Seeded data: person 1 is an administrator and person 95 (Judith Kennedy) has
// a staff account; person 10 has no account. Person 3 (tony.wade) is a
// non-admin with Edit Records. Members have no account, so the portal side of
// this rule is member.portal-profile.spec.js.
describe("Email of a person who has a staff account", () => {
    const stamp = Cypress._.random(0, 1e6);
    const changed = `locked.${stamp}@example.com`;
    let original = "";

    const saveEmail = (id, email) => {
        cy.visit(`/people/person/${id}/edit`);
        cy.get("#Email").clear();
        if (email) {
            cy.get("#Email").type(email);
        }
        cy.get('button[name="PersonSubmit"]').click();
    };

    describe("standard user", () => {
        beforeEach(() => cy.setupStandardSession());

        it("sees the email read-only on an account holder", () => {
            cy.visit("/people/person/1/edit");
            cy.get("#Email").should("have.attr", "readonly");
            cy.get("#EmailHint").should("contain", "Only an administrator can change the email");
        });

        it("keeps the stored email when a posted change is forced through", () => {
            cy.visit("/people/person/95/edit");
            cy.get("#Email")
                .invoke("val")
                .then((before) => {
                    cy.get("#Email").invoke("removeAttr", "readonly").clear().type(changed);
                    cy.get('button[name="PersonSubmit"]').click();
                    cy.contains("Only an administrator can change the email").should("exist");
                    cy.visit("/people/person/95/edit");
                    cy.get("#Email").should("have.value", before);
                });
        });

        describe("person without an account", () => {
            let memberOriginal = "";

            it("can still edit the email of a person without an account, and the timeline records it", () => {
                const memberChanged = `member.${stamp}@example.com`;
                cy.visit("/people/person/10/edit");
                cy.get("#Email").should("not.have.attr", "readonly");
                cy.get("#Email")
                    .invoke("val")
                    .then((before) => {
                        memberOriginal = before;
                        saveEmail(10, memberChanged);
                        cy.visit("/people/view/10");
                        cy.contains(`Email changed from ${before} to ${memberChanged}`).should("exist");
                    });
            });

            after(() => {
                if (memberOriginal) {
                    cy.setupStandardSession();
                    saveEmail(10, memberOriginal);
                }
            });
        });
    });

    describe("administrator", () => {
        beforeEach(() => cy.setupAdminSession());

        it("changes the email and the person's timeline records it", () => {
            cy.visit("/people/person/95/edit");
            cy.get("#Email").should("not.have.attr", "readonly");
            cy.get("#Email")
                .invoke("val")
                .then((val) => {
                    original = val;
                });

            saveEmail(95, changed);

            cy.visit("/people/person/95/edit");
            cy.get("#Email").should("have.value", changed);
            cy.visit("/people/view/95");
            cy.contains("Email changed by an administrator").should("exist");
            cy.contains(changed).should("exist");
        });

        after(() => {
            cy.setupAdminSession();
            saveEmail(95, original);
        });
    });
});
