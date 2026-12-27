/// <reference types="cypress" />

describe("API: related families", () => {
    const parent = 13;
    const child = 14;
    let relationshipId;

    const relationships = (familyId) =>
        cy.makePrivateAdminAPICall("GET", `/api/family/${familyId}/relationships`, null, 200).its("body.relationships");

    after(() => {
        relationships(parent).then((rows) => {
            rows.forEach((row) => cy.makePrivateAdminAPICall("DELETE", `/api/family/${parent}/relationships/${row.id}`, null, 204));
        });
    });

    it("links two families once and shows the reverse type on the other family", () => {
        cy.makePrivateAdminAPICall("POST", `/api/family/${child}/relationships`, { relatedFamilyId: parent, type: "parent" }, 201)
            .then(({ body }) => {
                expect(body.id).to.be.a("number");
                relationshipId = body.id;
            });

        relationships(child).then((rows) => {
            expect(rows).to.have.length(1);
            expect(rows[0]).to.include({ familyId: parent, type: "parent", typeLabel: "Parent Family", active: true });
            expect(rows[0].uri).to.match(new RegExp(`/people/family/${parent}$`));
        });
        relationships(parent).then((rows) => {
            expect(rows).to.have.length(1);
            expect(rows[0]).to.include({ id: relationshipId, familyId: child, type: "child", typeLabel: "Child Family" });
        });

        cy.makePrivateAdminAPICall("POST", `/api/family/${parent}/relationships`, { relatedFamilyId: child, type: "sibling" }, 409);
        cy.makePrivateAdminAPICall("POST", `/api/family/${child}/relationships`, { relatedFamilyId: parent, type: "other" }, 409);
    });

    it("rejects a link to the same family, an unknown type and a missing family", () => {
        cy.makePrivateAdminAPICall("POST", `/api/family/${parent}/relationships`, { relatedFamilyId: parent, type: "sibling" }, 400);
        cy.makePrivateAdminAPICall("POST", `/api/family/${parent}/relationships`, { relatedFamilyId: child, type: "cousin" }, 400);
        cy.makePrivateAdminAPICall("POST", `/api/family/${parent}/relationships`, { relatedFamilyId: 999999, type: "sibling" }, 404);
    });

    it("removes the link only through one of its two families", () => {
        cy.makePrivateAdminAPICall("DELETE", `/api/family/2/relationships/${relationshipId}`, null, 404);
        cy.makePrivateAdminAPICall("DELETE", `/api/family/${parent}/relationships/${relationshipId}`, null, 204);
        relationships(child).should("have.length", 0);
        relationships(parent).should("have.length", 0);
        cy.makePrivateAdminAPICall("DELETE", `/api/family/${child}/relationships/${relationshipId}`, null, 404);
    });
});
