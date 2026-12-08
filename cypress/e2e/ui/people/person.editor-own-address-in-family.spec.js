/// <reference types="cypress" />

describe("Staff correct the own address of a person who joined a family", () => {
    const createdPersonIds = [];
    let originalHideAddress;

    before(() => {
        cy.setupAdminSession();
        cy.getSystemConfig("bHidePersonAddress").then((value) => {
            originalHideAddress = value;
        });
    });

    const hidePersonAddress = (value) => cy.makePrivateAdminAPICall("POST", "admin/api/system/config/bHidePersonAddress", { value }, 200);

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        cy.cleanupPeople(createdPersonIds);
        cy.setupAdminSession();
        cy.restoreSystemConfig("bHidePersonAddress", originalHideAddress);
    });

    const createUnassignedPersonWithAddress = () => {
        cy.visit("/PersonEditor.php");
        return cy.get("#personEditor").then(($form) => {
            const body = new URLSearchParams(new FormData($form[0]));
            Object.entries({
                FirstName: `OwnAddress${Cypress._.random(0, 1e6)}`,
                LastName: "Person12888",
                Gender: "2",
                Family: "0",
                Address1: "12888 Old Apartment Rd",
                City: "Kansas City",
                State: "MO",
                Zip: "64111",
                Country: "United States",
                PersonSubmit: "",
            }).forEach(([key, value]) => body.set(key, value));
            return cy
                .request({
                    method: "POST",
                    url: $form.attr("action"),
                    headers: { "content-type": "application/x-www-form-urlencoded" },
                    body: body.toString(),
                })
                .then((response) => {
                    const personId = Number(response.redirects.pop().split("/").pop());
                    createdPersonIds.push(personId);
                    return personId;
                });
        });
    };

    const save = (personId) => {
        cy.get('button[name="PersonSubmit"]').click();
        cy.location("pathname").should("match", new RegExp(`/people/view/${personId}$`));
    };

    it("shows the kept address after the person joins a family, with person addresses hidden, and hides the card once it is cleared", () => {
        hidePersonAddress("0");
        createUnassignedPersonWithAddress().then((personId) => {
            hidePersonAddress("1");
            cy.visit(`/PersonEditor.php?PersonID=${personId}`);
            cy.get("#familyId").select("1", { force: true });
            save(personId);
            cy.request(`/api/person/${personId}`).its("body.Address1").should("equal", "12888 Old Apartment Rd");

            cy.visit(`/PersonEditor.php?PersonID=${personId}`);
            cy.get('[data-cy="own-address-in-family"]').should("be.visible");
            cy.get("#Address1").should("have.value", "12888 Old Apartment Rd").clear();
            save(personId);
            cy.request(`/api/person/${personId}`).its("body.Address1").should("be.oneOf", ["", null]);

            cy.visit(`/PersonEditor.php?PersonID=${personId}`);
            cy.get("#person-editor-address-card").should("not.exist");
            cy.get('input[type="hidden"][name="Address1"]').should("have.value", "");
        });
    });

    it("keeps the Address card for a person without a family", () => {
        hidePersonAddress("0");
        createUnassignedPersonWithAddress().then((personId) => {
            cy.visit(`/PersonEditor.php?PersonID=${personId}`);
            cy.get("#person-editor-address-card").should("be.visible");
            cy.get('[data-cy="own-address-in-family"]').should("not.exist");
        });
    });
});
