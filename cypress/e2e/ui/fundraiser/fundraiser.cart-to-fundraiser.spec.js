/// <reference types="cypress" />

import { createPersonInEditor } from "../../../support/person-editor";
import { deactivateFamilyOnly, deactivatePersonOnly } from "../../../support/people-status-fixtures";

const PAGE = "/fundraiser/cart-to-fundraiser";

// Seed people: 2 Mathew Campbell, 4 Darren Campbell, 6 Constance Hart.
const MATHEW = 2;
const DARREN = 4;
const CONSTANCE = 6;

const extractCsrf = (html) => html.match(/name="csrf_token"\s+value="([a-f0-9]+)"/i)[1];

const postForm = (url, body, formPage = url) =>
    cy.request(formPage).then((page) =>
        cy.request({
            method: "POST",
            url,
            form: true,
            followRedirect: false,
            body: { csrf_token: extractCsrf(page.body), ...body },
        }),
    );

const cartRequest = (method, body) =>
    cy.request({ method, url: "/api/cart/", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });

const fillCart = (...people) => {
    cartRequest("DELETE", {});
    cartRequest("POST", { Persons: people });
};

const cartShouldHold = (people) => cy.request("/api/cart/").its("body.PeopleCart").should("deep.eq", people);

describe("Fundraiser chair adds the cart to a fundraiser's buyer list", () => {
    const fundraisers = [];
    const people = [];
    const families = [];

    const createFundraiser = (label) => {
        const title = `${label} ${Date.now()}`;
        return cy.request("POST", "/api/fundraisers", { title, goalAmount: 500 }).then((res) => {
            const id = res.body.fundraiser.id;
            fundraisers.push(id);
            return { id, title };
        });
    };

    const addCartTo = (title) => {
        cy.visit(PAGE);
        cy.get("#fundraiserId").select(title);
        cy.contains("button", "Add to Buyer List").click();
    };

    beforeEach(() => cy.setupStandardSession());

    after(() => {
        cy.setupStandardSession();
        cartRequest("DELETE", {});
        fundraisers.forEach((id) => {
            const list = `/fundraiser/${id}/paddle-numbers`;
            cy.request(list).then((res) =>
                [...res.body.matchAll(/paddle-numbers\/(\d+)\/delete/g)].forEach(([, paddleId]) =>
                    postForm(`${list}/${paddleId}/delete`, {}, list),
                ),
            );
            cy.request({ method: "DELETE", url: `/api/fundraisers/${id}` });
        });
        cy.setupAdminSession();
        cy.cleanupPeople(people);
        cy.cleanupFamilies(families);
    });

    it("gives the next numbers to new buyers, keeps an existing buyer's number, and empties the cart", () => {
        createFundraiser("Cart buyers").then(({ id, title }) => {
            postForm(`/fundraiser/${id}/paddle-numbers/editor`, { Num: "7", PerID: CONSTANCE, PaddleNumSubmit: "Save" });
            fillCart(MATHEW, CONSTANCE, DARREN);

            cy.visit("/people/cart");
            cy.get("#cartToFundraiser").click();
            cy.location("pathname").should("match", /\/fundraiser\/cart-to-fundraiser$/);
            cy.get("#cartToFundraiserCount").should("have.text", "3");
            cy.get("#cartToFundraiserPeople").should("contain.text", "Mathew Campbell").and("contain.text", "Constance Hart");
            cy.get("#fundraiserId").select(title);
            cy.contains("button", "Add to Buyer List").click();

            cy.location("pathname").should("match", new RegExp(`/fundraiser/${id}/paddle-numbers$`));
            cy.get("[data-message]")
                .should("have.attr", "data-type", "success")
                .and("have.attr", "data-message", "Buyers added: 2. Already on the buyer list: 1.");
            cy.get("table tbody tr").should("have.length", 3);
            cy.contains("tr", "Constance Hart").find("td").eq(1).should("contain.text", "7");
            cy.contains("tr", "Mathew Campbell").find("td").eq(1).should("contain.text", "8");
            cy.contains("tr", "Darren Campbell").find("td").eq(1).should("contain.text", "9");
            cartShouldHold([]);

            // Adding the same person again changes nothing.
            fillCart(MATHEW);
            addCartTo(title);
            cy.get("[data-message]").should("have.attr", "data-message", "Buyers added: 0. Already on the buyer list: 1.");
            cy.get("table tbody tr").should("have.length", 3);
        });
    });

    it("keeps the cart when no fundraiser, or one that does not exist, is chosen", () => {
        fillCart(MATHEW);
        ["", "8388607"].forEach((fundraiserId) => {
            postForm(PAGE, { fundraiserId }).then((res) => {
                expect(res.status).to.eq(302);
                expect(res.headers.location).to.match(/\/fundraiser\/cart-to-fundraiser$/);
            });
            cy.visit(PAGE);
            cy.get("[data-message]")
                .should("have.attr", "data-type", "danger")
                .and("have.attr", "data-message", "Select a fundraiser to add the cart to.");
        });
        cartShouldHold([MATHEW]);
    });

    it("marks deceased people, inactive people and members of inactive families before they are added", () => {
        const lastName = `Status${Date.now()}`;
        const addPerson = (FirstName, fields = {}) =>
            createPersonInEditor({ FirstName, LastName: lastName, Gender: 1, ...fields }).then((id) => {
                people.push(id);
            });
        addPerson("Late", { IsDeceased: true });
        addPerson("Away").then(() => deactivatePersonOnly(people[1]));
        cy.request("POST", "/api/public/register/family", {
            Name: lastName,
            Address1: "1 Buyer Way",
            City: "Testville",
            State: "MI",
            Country: "US",
            Zip: "48201",
            people: [{ firstName: "Bea", lastName, gender: 2, role: 1, birthday: "01/15/1980" }],
        }).then(({ body }) => {
            families.push(body.Id);
            cy.setupAdminSession();
            cy.request("POST", `/api/family/${body.Id}/approve-review`);
            deactivateFamilyOnly(body.Id);
        });
        cy.request(`/api/persons/search/${lastName}`).then(({ body }) => {
            const bea = body.find((person) => String(person.text).includes("Bea")).objid;
            cy.setupStandardSession();
            fillCart(people[0], people[1], bea, MATHEW);
        });

        cy.visit(PAGE);
        const status = (name) => cy.contains("#cartToFundraiserPeople tr", name).find(".badge");
        status(`Late ${lastName}`).should("have.text", "Deceased");
        status(`Away ${lastName}`).should("have.text", "Inactive");
        status(`Bea ${lastName}`).should("have.text", "This Family is Inactive");
        status("Mathew Campbell").should("not.exist");
        cartRequest("DELETE", {});
    });

    it("explains an empty cart instead of showing the form", () => {
        cartRequest("DELETE", {});
        cy.visit(PAGE);
        cy.contains("Your cart is empty").should("be.visible");
        cy.get("#fundraiserId").should("not.exist");
    });
});

describe("Staff without the fundraiser permission", () => {
    it("see no fundraiser action on the cart and cannot open the page", () => {
        cy.setupNoManageFundraisersSession();
        fillCart(MATHEW);
        cy.visit("/people/cart");
        cy.get("#emptyCart").should("exist");
        cy.get("#cartToFundraiser").should("not.exist");
        cy.request({ url: PAGE, followRedirect: false }).then((res) => {
            expect(res.status).to.eq(302);
            expect(res.headers.location).to.include("access-denied");
        });
        cartRequest("DELETE", {});
    });
});
