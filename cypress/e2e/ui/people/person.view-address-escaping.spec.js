/// <reference types="cypress" />

/**
 * Person view — the mailing address is shown as text, never as markup (#12785).
 *
 * A person without an own address shows the family address. The person view
 * escapes it on render (InputUtils::escapeHTML in person-view.php), and since
 * #12574 the cart-to-family writer also strips markup on save
 * (FamilyService::createFamilyFromCartInput uses InputUtils::sanitizeText,
 * the same as every other family writer), so an address typed with markup
 * characters is stored as plain text. Either way the address on the person
 * view is text: the typed markup never becomes an element.
 *
 * Note: this spec's fixture goes through cart-to-family, so it can no longer
 * store a markup-bearing address; render-escaping of markup that is already
 * stored (legacy or imported data) is not covered here.
 */
const MARKUP_ADDRESS = "1 <b>Main</b> St & Co";
// What cart-to-family stores for MARKUP_ADDRESS since #12574: tags stripped.
const STRIPPED_ADDRESS = "1 Main St & Co";
const PLAIN_ADDRESS = "2 Plain Street";
const LAST_NAME = "Cr12785AddrEsc";

const created = { personIds: [], familyIds: [] };

/** Create a person with no family through the legacy editor. */
function createPerson(firstName) {
    cy.visit("/PersonEditor.php");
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

    it("shows the family address as text, never as markup", () => {
        cy.visit(`/people/view/${people.markup}`);
        cy.get("#person-address-card a.fs-3")
            .should("contain.text", STRIPPED_ADDRESS)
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
