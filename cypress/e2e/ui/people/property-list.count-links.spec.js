/// <reference types="cypress" />

import { absoluteUrl, stripBasePath } from "../../../support/urls";

/**
 * Property list (#12672): each property's assignment count links to the
 * people or family list filtered by that property.
 */
describe("Property list count links", () => {
    const personId = 2;
    const otherPersonId = 3;
    const familyId = 1;

    // [kind, recordId, ProId] triples to remove after each test
    let assignments = [];

    const assign = (kind, recordId, propertyId) => {
        assignments.push([kind, recordId, propertyId]);
        cy.makePrivateAdminAPICall("DELETE", `/api/people/properties/${kind}/${recordId}/${propertyId}`, null, [200, 404]);
        cy.makePrivateAdminAPICall("POST", `/api/people/properties/${kind}/${recordId}/${propertyId}`, { value: "" }, 200);
    };

    const countLink = (propertyId) => cy.get(`a.property-count-link[href*="Property=${propertyId}&"]`);

    // Reads the count and target of a property's count link on the property list.
    const readCountLink = (propertyId) =>
        countLink(propertyId).then(($a) => ({
            count: Number($a.text().trim()),
            href: $a.attr("href"),
        }));

    // Both lists filter on the server and print one <tr> per record in the
    // table body, so the rows in the HTML the server returns are the filtered
    // records, whatever page the table later shows.
    const expectServerRows = (href, tableSelector, count, recordId, absentRecordId) => {
        // The count link already includes the install path. cy.request would resolve that against baseUrl and double it.
        cy.request(absoluteUrl(stripBasePath(href))).then((resp) => {
            const rows = Cypress.$(resp.body).find(`${tableSelector} tbody tr`);
            expect(rows.length, `${tableSelector} rows in the server HTML`).to.equal(count);
            expect(rows.find(`[data-cart-id="${recordId}"]`).length, `record ${recordId} is listed`).to.be.greaterThan(0);
            if (absentRecordId !== undefined) {
                expect(rows.find(`[data-cart-id="${absentRecordId}"]`).length, `record ${absentRecordId} is not listed`).to.equal(0);
            }
        });
    };

    beforeEach(() => {
        assignments = [];
        cy.setupAdminSession();
    });

    afterEach(() => {
        assignments.forEach(([kind, recordId, propertyId]) => {
            cy.makePrivateAdminAPICall("DELETE", `/api/people/properties/${kind}/${recordId}/${propertyId}`, null, [200, 404]);
        });
    });

    it("links a person property count to the people list filtered by that property id", () => {
        // The seed has two person properties with the same name ("Dietary Needs");
        // filtering must follow the id, not the name.
        cy.makePrivateAdminAPICall("GET", "/api/people/properties/person", null, 200).then((response) => {
            const byName = {};
            response.body.forEach((p) => {
                (byName[p.ProName] = byName[p.ProName] || []).push(p);
            });
            const twins = Object.values(byName).find((list) => list.length > 1);
            expect(twins, "two person properties sharing a name").to.exist;
            const [property, twin] = twins;

            assign("person", personId, property.ProId);
            assign("person", otherPersonId, twin.ProId);

            cy.visit("/people/properties/p");
            readCountLink(property.ProId).then(({ count, href }) => {
                expect(count).to.be.greaterThan(0);
                expectServerRows(href, "#members", count, personId, otherPersonId);

                countLink(property.ProId).click();
                cy.url().should("include", `/people/list?Property=${property.ProId}`);
                cy.get("#person-property-filter").should("contain", property.ProName);
            });
        });
    });

    it("counts every filtered person across pages, not only the first page", () => {
        // Seed: "Disabled" (person property 1) is held by 12 people; the
        // admin's table page size is 10.
        cy.makePrivateAdminAPICall("GET", "/api/people/properties/person", null, 200).then((response) => {
            const property = response.body.find((p) => p.ProName === "Disabled");
            expect(property, "seeded Disabled property").to.exist;

            cy.visit("/people/properties/p");
            readCountLink(property.ProId).then(({ count, href }) => {
                // The server sends every filtered person, not one page of them.
                expectServerRows(href, "#members", count, 59);

                countLink(property.ProId).click();
                cy.url().should("include", `/people/list?Property=${property.ProId}`);
                // Once the table is paginated it shows fewer rows than the count.
                cy.get("#members", { timeout: 15000 }).closest(".dt-container").should("exist");
                cy.get("#members tbody tr").its("length").should("be.greaterThan", 0).and("be.lessThan", count);
            });
        });
    });

    it("links a family property count to the family list filtered by it", () => {
        cy.makePrivateAdminAPICall("GET", "/api/people/properties/family", null, 200).then((response) => {
            const property = response.body[0];
            assign("family", familyId, property.ProId);

            cy.visit("/people/properties/f");
            readCountLink(property.ProId).then(({ count, href }) => {
                expect(count).to.be.greaterThan(0);
                expectServerRows(href, "#families", count, familyId);

                countLink(property.ProId).click();
                cy.url().should("include", `/people/family/?Property=${property.ProId}`);
                cy.get("#family-property-filter").should("contain", property.ProName);
            });
        });
    });

    it("ignores an unknown Property value on both lists", () => {
        cy.visit("/people/list?Property=999999&personActiveStatus=all&familyActiveStatus=all");
        cy.get("#members tbody tr", { timeout: 10000 }).should("have.length.greaterThan", 0);
        cy.get("#person-property-filter").should("not.exist");

        cy.visit("/people/family/?Property=abc&familyActiveStatus=all");
        cy.get("#families tbody tr", { timeout: 10000 }).should("have.length.greaterThan", 0);
        cy.get("#family-property-filter").should("not.exist");
    });
});
