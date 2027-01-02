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
            expect(rows[0]).to.include({ familyId: parent, type: "parent", typeLabel: "Parent Family", active: true, nextOfKin: false });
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

describe("API: next of kin on a family relationship", () => {
    const household = 16;
    const sister = 17;
    const parents = 18;
    let sisterLink;
    let parentLink;

    const relationships = (familyId) =>
        cy.makePrivateAdminAPICall("GET", `/api/family/${familyId}/relationships`, null, 200).its("body.relationships");

    const rowFor = (rows, familyId) => rows.find((row) => row.familyId === familyId);

    after(() => {
        relationships(household).then((rows) => {
            rows.forEach((row) => cy.makePrivateAdminAPICall("DELETE", `/api/family/${household}/relationships/${row.id}`, null, 204));
        });
    });

    it("marks one or more related families as next of kin for this family only", () => {
        // A retry must not meet the links this test already created.
        relationships(household).then((rows) => {
            rows.forEach((row) => cy.makePrivateAdminAPICall("DELETE", `/api/family/${household}/relationships/${row.id}`, null, 204));
        });
        cy.makePrivateAdminAPICall("POST", `/api/family/${household}/relationships`, { relatedFamilyId: sister, type: "sibling", nextOfKin: true }, 201)
            .then(({ body }) => {
                sisterLink = body.id;
            });
        cy.makePrivateAdminAPICall("POST", `/api/family/${household}/relationships`, { relatedFamilyId: parents, type: "parent", nextOfKin: true }, 201)
            .then(({ body }) => {
                parentLink = body.id;
            });

        relationships(household).then((rows) => {
            expect(rows).to.have.length(2);
            expect(rowFor(rows, sister)).to.include({ id: sisterLink, type: "sibling", nextOfKin: true });
            expect(rowFor(rows, parents)).to.include({ id: parentLink, type: "parent", nextOfKin: true });
        });
        relationships(sister).then((rows) => {
            expect(rowFor(rows, household)).to.include({ id: sisterLink, type: "sibling", nextOfKin: false });
        });

        // The id is known only after the create command runs, so the URL is built here.
        cy.then(() => {
            cy.makePrivateAdminAPICall("PATCH", `/api/family/${sister}/relationships/${sisterLink}`, { nextOfKin: true }, 200)
                .its("body")
                .should("deep.equal", { nextOfKin: true });
        });
        relationships(sister).then((rows) => {
            expect(rowFor(rows, household).nextOfKin).to.eq(true);
        });
        relationships(household).then((rows) => {
            expect(rowFor(rows, sister).nextOfKin).to.eq(true);
            expect(rowFor(rows, parents).nextOfKin).to.eq(true);
        });

        cy.then(() => {
            cy.makePrivateAdminAPICall("PATCH", `/api/family/${household}/relationships/${sisterLink}`, { nextOfKin: false }, 200);
        });
        relationships(household).then((rows) => {
            expect(rowFor(rows, sister).nextOfKin).to.eq(false);
            expect(rowFor(rows, parents).nextOfKin).to.eq(true);
        });
        relationships(sister).then((rows) => {
            expect(rowFor(rows, household).nextOfKin).to.eq(true);
        });
    });

    it("rejects a next-of-kin value that is not true or false, and a link on another family", () => {
        cy.makePrivateAdminAPICall("POST", `/api/family/${household}/relationships`, { relatedFamilyId: sister, type: "sibling", nextOfKin: "yes" }, 400);
        cy.makePrivateAdminAPICall("PATCH", `/api/family/${household}/relationships/${sisterLink}`, {}, 400);
        cy.makePrivateAdminAPICall("PATCH", `/api/family/${household}/relationships/${sisterLink}`, { nextOfKin: "cousin" }, 400);
        cy.makePrivateAdminAPICall("PATCH", `/api/family/2/relationships/${sisterLink}`, { nextOfKin: true }, 404);
    });
});
