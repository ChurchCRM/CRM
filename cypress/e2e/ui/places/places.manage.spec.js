/// <reference types="cypress" />

const NAME = "Places12149 Fellowship Hall";
const placesLink = "#sidebar-menu a[href$='locations/']";

function deleteFixturePlaces() {
    cy.request("/api/locations").then(({ body }) => {
        body.Locations.filter(({ Name }) => Name.startsWith("Places12149 ")).forEach(({ Id }) => {
            cy.request("DELETE", `/api/locations/${Id}`);
        });
    });
}

function rowMenu(id, action) {
    cy.get(`#placesTable tr[data-place-id='${id}'] [data-bs-toggle='dropdown']`).click();
    cy.get(`#placesTable tr[data-place-id='${id}'] .dropdown-menu`).contains(action).click();
}

describe("Places managers keep the list of church places", () => {
    before(() => {
        cy.setupAdminSession();
        deleteFixturePlaces();
    });

    after(() => {
        cy.setupAdminSession();
        deleteFixturePlaces();
    });

    ["church-admin", "places-manager"].forEach((persona) => {
        it(`${persona} adds, edits, deactivates, reactivates, and deletes a place`, () => {
            cy.setupPersonaSession(persona);
            cy.intercept("POST", "**/api/locations").as("create");
            cy.intercept("PUT", "**/api/locations/*").as("update");
            cy.intercept("DELETE", "**/api/locations/*").as("delete");

            cy.visit("/people/dashboard");
            cy.get(placesLink).should("have.length", 1).click();
            cy.location("pathname").should("match", /\/locations\/$/);
            cy.contains(".page-header a", "Add Place").click();
            cy.location("pathname").should("match", /\/locations\/new$/);

            cy.get("#placeName").type(NAME);
            cy.get("#placeAddress").type("12 Chapel Lane");
            cy.get("#placeCity").type("Springfield");
            cy.get("#placeTimezone").select("America/Chicago");
            cy.get("#placeShowAddress").uncheck();
            cy.get("#placeSave").click();

            cy.wait("@create").then(({ response }) => {
                expect(response.statusCode).to.eq(201);
                const id = response.body.Id;
                const row = `#placesTable tr[data-place-id='${id}']`;

                cy.location("pathname").should("match", /\/locations\/$/);
                cy.get(row).should("contain", NAME).and("contain", "12 Chapel Lane").and("contain", "Active");
                cy.get(`${row} .fa-eye-slash`).should("exist");

                cy.get(row).contains("a", NAME).click();
                cy.location("pathname").should("match", new RegExp(`/locations/${id}$`));
                cy.get("#placeShowAddress").should("not.be.checked");
                cy.get("#placeTimezone").should("have.value", "America/Chicago");
                cy.get("#placeCity").clear().type("Shelbyville");
                cy.get("#placePhone").type("555-0142");
                cy.get("#placeShowAddress").check();
                cy.get("#placeSave").click();
                cy.wait("@update").its("response.statusCode").should("eq", 200);
                cy.location("pathname").should("match", /\/locations\/$/);
                cy.get(row).should("contain", "Shelbyville").and("contain", "555-0142");
                cy.get(`${row} .fa-eye-slash`).should("not.exist");

                rowMenu(id, "Deactivate");
                cy.wait("@update").its("response.statusCode").should("eq", 200);
                cy.get(row).should("contain", "Inactive");
                cy.request(`/api/locations/${id}`).its("body.IsActive").should("eq", false);

                rowMenu(id, "Activate");
                cy.wait("@update").its("response.statusCode").should("eq", 200);
                cy.get(row).should("not.contain", "Inactive").and("contain", "Active");
                cy.request(`/api/locations/${id}`).its("body").should("include", {
                    IsActive: true,
                    City: "Shelbyville",
                    Phone: "555-0142",
                    ShowAddress: true,
                    Timezone: "America/Chicago",
                });

                rowMenu(id, "Delete");
                cy.get(".bootbox-confirm").should("be.visible").and("contain", NAME).find(".bootbox-accept").click();
                cy.wait("@delete").its("response.statusCode").should("eq", 204);
                cy.get(row).should("not.exist");
                cy.request({ url: `/api/locations/${id}`, failOnStatusCode: false }).its("status").should("eq", 404);
            });
        });
    });
});

describe("Places menu", () => {
    it("is not offered to staff without Manage places", () => {
        cy.setupStandardSession();
        cy.visit("/people/dashboard");
        cy.get("#sidebar-menu").should("exist");
        cy.get(placesLink).should("not.exist");
    });
});
