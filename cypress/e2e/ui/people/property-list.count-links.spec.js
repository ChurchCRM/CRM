/// <reference types="cypress" />

/**
 * Property list (#12672): each property's assignment count links to the
 * people or family list filtered by that property.
 */
describe("Property list count links", () => {
    const personId = 2;
    const familyId = 1;

    const assigned = { person: null, family: null };

    const unassign = (kind, recordId) => {
        if (assigned[kind] !== null) {
            cy.makePrivateAdminAPICall("DELETE", `/api/people/properties/${kind}/${recordId}/${assigned[kind].ProId}`, null, [200, 404]);
        }
    };

    const assignFirstProperty = (kind, recordId) =>
        cy.makePrivateAdminAPICall("GET", `/api/people/properties/${kind}`, null, 200).then((response) => {
            const property = response.body[0];
            assigned[kind] = property;
            cy.makePrivateAdminAPICall("DELETE", `/api/people/properties/${kind}/${recordId}/${property.ProId}`, null, [200, 404]);
            cy.makePrivateAdminAPICall("POST", `/api/people/properties/${kind}/${recordId}/${property.ProId}`, { value: "" }, 200);
        });

    const countFor = (propertyId) =>
        cy.get(`a.property-count-link[href*="Property=${propertyId}&"]`).invoke("text").then((text) => Number(text.trim()));

    // Both tables are paginated, so count rows through the DataTables API
    // (all rows matching the applied filters), not the visible <tr> elements.
    const expectFilteredRows = (tableSelector, count, recordId) => {
        cy.get(`${tableSelector} tbody tr`, { timeout: 10000 }).should("exist");
        cy.window().should((win) => {
            const rows = win.$(tableSelector).DataTable().rows({ search: "applied" });
            expect(rows.count()).to.equal(count);
            expect(win.$(rows.nodes()).find(`[data-cart-id="${recordId}"]`).length).to.be.greaterThan(0);
        });
    };

    beforeEach(() => {
        cy.setupAdminSession();
    });

    afterEach(() => {
        unassign("person", personId);
        unassign("family", familyId);
    });

    it("links a person property count to the people list filtered by it", () => {
        assignFirstProperty("person", personId).then(() => {
            const property = assigned.person;
            cy.visit("/people/properties/p");
            countFor(property.ProId).then((count) => {
                expect(count).to.be.greaterThan(0);
                cy.get(`a.property-count-link[href*="Property=${property.ProId}&"]`).click();

                cy.url().should("include", `/people/list?Property=${property.ProId}`);
                cy.get(".filter-Properties")
                    .siblings(".ts-wrapper")
                    .find(".ts-control .item")
                    .should("contain", property.ProName);
                expectFilteredRows("#members", count, personId);
            });
        });
    });

    it("links a family property count to the family list filtered by it", () => {
        assignFirstProperty("family", familyId).then(() => {
            const property = assigned.family;
            cy.visit("/people/properties/f");
            countFor(property.ProId).then((count) => {
                expect(count).to.be.greaterThan(0);
                cy.get(`a.property-count-link[href*="Property=${property.ProId}&"]`).click();

                cy.url().should("include", `/people/family/?Property=${property.ProId}`);
                cy.get("#family-property-filter").should("contain", property.ProName);
                expectFilteredRows("#families", count, familyId);
            });
        });
    });

    it("ignores an unknown Property value on both lists", () => {
        cy.visit("/people/list?Property=999999&personActiveStatus=all&familyActiveStatus=all");
        cy.get("#members tbody tr", { timeout: 10000 }).should("have.length.greaterThan", 0);

        cy.visit("/people/family/?Property=abc&familyActiveStatus=all");
        cy.get("#families tbody tr", { timeout: 10000 }).should("have.length.greaterThan", 0);
    });
});
