/// <reference types="cypress" />

import { storeFamilyAddress } from "../../../support/address-fixtures";

/**
 * Person view — the mailing address is HTML-escaped (#12785).
 *
 * A person without an own address shows the family address. The family view
 * escapes it; the person view must print the same text, so markup characters
 * in the address appear as characters and never become elements.
 *
 * Seeding note: this spec types the markup address into the cart-to-family
 * form. Since #12574 that path strips markup on save
 * (FamilyService::createFamilyFromCartInput uses InputUtils::sanitizeText,
 * like every other family writer), so the address is stored as plain text
 * ("1 Main St & Co") and the person view must show exactly that text with no
 * <b> element. Addresses stored before tags were stripped still hold markup;
 * the "Stored" person's family gets one written directly.
 */
const MARKUP_ADDRESS = "1 <b>Main</b> St & Co";
const STRIPPED_ADDRESS = "1 Main St & Co";
const PLAIN_ADDRESS = "2 Plain Street";
const LAST_NAME = "Cr12785AddrEsc";

const created = { personIds: [], familyIds: [] };

/** Create a person with no family through the legacy editor. */
function createPerson(firstName) {
    cy.visit("/people/person/new");
    cy.get("#FirstName").type(firstName);
    cy.get("#LastName").type(LAST_NAME);
    cy.get("#Gender").select("1");
    cy.get("#Classification").select("1");
    cy.get('button[name="PersonSubmit"]').click();
    return cy
        .location("pathname")
        .should("include", "/people/view/")
        .then((pathname) => {
            const personId = Number(pathname.split("/").pop());
            created.personIds.push(personId);
            return personId;
        });
}

/** Put the person in a new family whose Address1 is `address`; returns nothing, records the family. */
function createFamilyViaCart(personId, address) {
    cy.request({
        method: "POST",
        url: "/api/cart/",
        headers: { "content-type": "application/json" },
        body: JSON.stringify({ Persons: [personId] }),
    }).then((resp) => expect(resp.status).to.equal(200));

    cy.visit("/people/cart/to-family");
    cy.get("#FamilyID").select("0");
    cy.get("#familyNameInput").type(`${LAST_NAME} Family`);
    cy.get("#Address1").type(address, { parseSpecialCharSequences: false });
    cy.get(`#role${personId}`).select("1");
    cy.get("#cartToFamilySubmit").click();
    cy.location("pathname")
        .should("match", /\/people\/family\/\d+/)
        .then((pathname) => {
            created.familyIds.push(Number(pathname.split("/").pop()));
        });
}

describe("Person view — mailing address escaping (#12785)", () => {
    const people = {};

    before(() => {
        cy.freshAdminFormLogin();
        createPerson("Markup").then((id) => {
            people.markup = id;
        });
        cy.then(() => createFamilyViaCart(people.markup, MARKUP_ADDRESS));

        createPerson("Plain").then((id) => {
            people.plain = id;
        });
        cy.then(() => createFamilyViaCart(people.plain, PLAIN_ADDRESS));

        createPerson("Stored").then((id) => {
            people.stored = id;
        });
        cy.then(() => createFamilyViaCart(people.stored, PLAIN_ADDRESS));
        cy.then(() => storeFamilyAddress(created.familyIds.at(-1), MARKUP_ADDRESS));
    });

    after(() => {
        // Deleting a family without deleteMembers unlinks its members first.
        created.familyIds.forEach((id) => {
            cy.makePrivateAdminAPICall("DELETE", `/api/family/${id}`, null, [200, 404]);
        });
        created.personIds.forEach((id) => {
            cy.makePrivateAdminAPICall("DELETE", `/api/person/${id}`, null, [200, 404]);
        });
    });

    beforeEach(() => {
        cy.freshAdminFormLogin();
    });

    it("does not render markup typed into the family address as elements", () => {
        cy.visit(`/people/view/${people.markup}`);
        cy.get("#person-address-card a.fs-3")
            .should("contain.text", STRIPPED_ADDRESS)
            .find("b")
            .should("not.exist");
    });

    it("shows a stored address with markup as text, not elements", () => {
        cy.visit(`/people/view/${people.stored}`);
        cy.get("#person-address-card a.fs-3")
            .should("contain.text", MARKUP_ADDRESS)
            .find("b")
            .should("not.exist");
    });

    it("keeps a plain address unchanged inside the maps link", () => {
        cy.visit(`/people/view/${people.plain}`);
        cy.get("#person-address-card a.fs-3")
            .should("contain.text", PLAIN_ADDRESS)
            .and("have.attr", "href")
            .and("match", /^https:\/\/maps\.google\.com\/\?q=/);
    });
});
