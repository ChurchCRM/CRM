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

    const createPersonWithAddress = (fields = {}) => {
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
                ...fields,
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
        createPersonWithAddress({ Address2: "Apt 4B" }).then((personId) => {
            hidePersonAddress("1");
            cy.visit(`/PersonEditor.php?PersonID=${personId}`);
            cy.get("#familyId").select("1", { force: true });
            save(personId);
            cy.request(`/api/person/${personId}`).its("body.Address1").should("equal", "12888 Old Apartment Rd");

            cy.visit(`/PersonEditor.php?PersonID=${personId}`);
            cy.get('[data-cy="own-address-in-family"]').should("be.visible");
            cy.get("#Address1").should("have.value", "12888 Old Apartment Rd").clear();
            save(personId);
            cy.request(`/api/person/${personId}`)
                .its("body")
                .then((person) => {
                    ["Address1", "Address2", "City", "State", "Zip", "Country"].forEach((field) => {
                        expect(person[field]).to.be.oneOf(["", null]);
                    });
                });

            cy.visit(`/PersonEditor.php?PersonID=${personId}`);
            cy.get("#person-editor-address-card").should("not.exist");
            ["Address1", "Address2", "City", "State", "Zip", "Country"].forEach((field) => {
                cy.get(`input[type="hidden"][name="${field}"]`).should("have.value", "");
            });
        });
    });

    it("keeps the Address card for a person without a family", () => {
        hidePersonAddress("0");
        createPersonWithAddress().then((personId) => {
            cy.visit(`/PersonEditor.php?PersonID=${personId}`);
            cy.get("#person-editor-address-card").should("be.visible");
            cy.get('[data-cy="own-address-in-family"]').should("not.exist");
        });
    });

    it("keeps a family member's blank State on an unchanged save while a default state is set", () => {
        createPersonWithAddress({ Family: "1", State: "" }).then((personId) => {
            cy.visit(`/PersonEditor.php?PersonID=${personId}`);
            cy.get("#Country", { timeout: 10000 }).should("have.value", "US");
            cy.get("#State option", { timeout: 10000 }).should("have.length.greaterThan", 1);
            cy.get("#State").should("have.value", "");
            save(personId);
            cy.request(`/api/person/${personId}`)
                .its("body")
                .then((person) => {
                    expect(person.State).to.be.oneOf(["", null]);
                    expect(person.Country).to.equal("United States");
                });
        });
    });

    it("keeps a family member's blank Country on an unchanged save while a default country is set", () => {
        createPersonWithAddress({ Family: "1", State: "", Country: "" }).then((personId) => {
            cy.visit(`/PersonEditor.php?PersonID=${personId}`);
            cy.get("#Country option", { timeout: 10000 }).should("have.length.greaterThan", 1);
            cy.get("#Country").should("have.value", "");
            save(personId);
            cy.request(`/api/person/${personId}`)
                .its("body")
                .then((person) => {
                    expect(person.Country).to.be.oneOf(["", null]);
                    expect(person.State).to.be.oneOf(["", null]);
                });
        });
    });

    it("keeps the stored country when the form posts no Country", () => {
        createPersonWithAddress({ Family: "1" }).then((personId) => {
            cy.request(`/PersonEditor.php?PersonID=${personId}`).then((page) => {
                const form = Cypress.$(new DOMParser().parseFromString(page.body, "text/html")).find("#personEditor");
                const body = {};
                form.serializeArray().forEach(({ name, value }) => {
                    body[name] = value;
                });
                expect(body).not.to.have.property("Country");
                cy.request({ method: "POST", url: `/PersonEditor.php?PersonID=${personId}`, form: true, body: { ...body, PersonSubmit: "" } });
            });
            cy.request(`/api/person/${personId}`).its("body.Country").should("equal", "United States");
        });
    });

    it("starts a new person on the default state and country", () => {
        hidePersonAddress("0");
        cy.visit("/PersonEditor.php");
        cy.get("#Country", { timeout: 10000 }).should("have.value", "US");
        cy.get("#State", { timeout: 10000 }).should("have.value", "MO");
    });

    it("clears a partial own address when saving a family member with blank Address 1", () => {
        createPersonWithAddress({ Family: "1", Address1: "", Address2: "Apt 9" }).then((personId) => {
            cy.visit(`/PersonEditor.php?PersonID=${personId}`);
            cy.get("#person-editor-address-card").should("not.exist");
            save(personId);
            cy.request(`/api/person/${personId}`)
                .its("body")
                .then((person) => {
                    ["Address1", "Address2", "City", "State", "Zip", "Country"].forEach((field) => {
                        expect(person[field]).to.be.oneOf(["", null]);
                    });
                });
        });
    });
});
