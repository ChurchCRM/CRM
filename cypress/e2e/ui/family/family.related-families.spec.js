/// <reference types="cypress" />

describe("Secretary links a married son's household to his parents' family", () => {
    const parents = { id: 10, name: "Gordon" };
    const son = { id: 11, name: "Newman" };

    const relationships = (familyId) => cy.request(`/api/family/${familyId}/relationships`).its("body.relationships");

    after(() => {
        cy.makePrivateAdminAPICall("GET", `/api/family/${parents.id}/relationships`, null, 200).then(({ body }) => {
            body.relationships.forEach((row) =>
                cy.makePrivateAdminAPICall("DELETE", `/api/family/${parents.id}/relationships/${row.id}`, null, 204),
            );
        });
    });

    // Bootstrap moves focus into the modal once it has faded in; typing earlier loses the text.
    const pickFamily = (family) => {
        cy.focused().should("have.id", "related-family-select-ts-control");
        cy.get("#related-family-select-ts-control").type(family.name);
        cy.get("#related-family-select-ts-dropdown .option", { timeout: 10000 }).contains(`#${family.id})`).click();
        cy.focused().should("have.id", "related-family-type");
    };

    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("links the son's family as a child family, shows it on both families, then removes the link", () => {
        cy.intercept("POST", `**/api/family/${parents.id}/relationships`).as("link");
        cy.visit(`/people/family/${parents.id}`);
        cy.get("#related-families-empty").should("be.visible");

        cy.get("#add-related-family-btn").click();
        cy.get("#add-related-family-modal").should("be.visible");
        cy.get("#save-related-family-btn").should("be.disabled");
        pickFamily(son);
        cy.get("#related-family-type").select("child");
        cy.get("#save-related-family-btn").should("be.enabled").click();
        cy.wait("@link").its("response.statusCode").should("eq", 201);

        cy.get("#next-of-kin").should("not.exist");
        cy.get(`#related-families-list [data-related-family-id="${son.id}"]`)
            .should("contain", son.name)
            .and("contain", "Child Family")
            .find("a")
            .should("have.attr", "href")
            .and("match", new RegExp(`/people/family/${son.id}$`));
        relationships(son.id).then((rows) => {
            expect(rows).to.have.length(1);
            expect(rows[0]).to.include({ familyId: parents.id, type: "parent" });
        });

        cy.intercept("DELETE", `**/api/family/${son.id}/relationships/*`).as("unlink");
        cy.visit(`/people/family/${son.id}`);
        cy.get(`#related-families-list [data-related-family-id="${parents.id}"]`)
            .should("contain", parents.name)
            .and("contain", "Parent Family")
            .find(".remove-related-family-btn")
            .click();
        cy.get(".bootbox-confirm").should("be.visible").and("contain", parents.name).find(".bootbox-accept").click();
        cy.wait("@unlink").its("response.statusCode").should("eq", 204);

        cy.get("#related-families-empty").should("be.visible");
        relationships(parents.id).should("have.length", 0);
    });

    it("refuses to link the family a second time and says why", () => {
        cy.request("POST", `/api/family/${son.id}/relationships`, { relatedFamilyId: parents.id, type: "sibling" }).its("status").should("eq", 201);
        cy.intercept("POST", `**/api/family/${parents.id}/relationships`).as("link");
        cy.visit(`/people/family/${parents.id}`);
        cy.get("#add-related-family-btn").click();
        pickFamily(son);
        cy.get("#save-related-family-btn").should("be.enabled").click();
        cy.wait("@link").its("response.statusCode").should("eq", 409);
        cy.get("#related-family-error").should("be.visible").and("contain", "already related");
        cy.get(`#related-families-list [data-related-family-id="${son.id}"]`).should("contain", "Sibling Family");
    });

    it("marks the son's household as next of kin and shows it on Sherri Gordon's record", () => {
        cy.request(`/api/family/${parents.id}/relationships`).then(({ body }) => {
            body.relationships.forEach((row) => {
                cy.request("DELETE", `/api/family/${parents.id}/relationships/${row.id}`);
            });
        });
        cy.intercept("POST", `**/api/family/${parents.id}/relationships`).as("link");
        cy.visit(`/people/family/${parents.id}`);
        cy.get("#add-related-family-btn").click();
        pickFamily(son);
        cy.get("#related-family-type").select("child");
        cy.get("#related-family-next-of-kin").check();
        cy.get("#save-related-family-btn").should("be.enabled").click();
        cy.wait("@link").its("response.statusCode").should("eq", 201);

        cy.get("#next-of-kin").should("be.visible").and("contain", son.name).and("contain", "Child Family");
        cy.get(`#related-families-list [data-related-family-id="${son.id}"]`).find("[data-next-of-kin='1']").should("contain", "Next of Kin");

        cy.visit("/people/view/50");
        cy.get("#next-of-kin").should("be.visible").and("contain", son.name).and("contain", "Child Family");

        cy.visit(`/people/family/${son.id}`);
        cy.get("#next-of-kin").should("not.exist");
        cy.intercept("PATCH", `**/api/family/${son.id}/relationships/*`).as("mark");
        cy.get(`#related-families-list [data-related-family-id="${parents.id}"]`).find("[data-next-of-kin='0']").click();
        cy.wait("@mark").its("response.statusCode").should("eq", 200);
        cy.get("#next-of-kin").should("be.visible").and("contain", parents.name).and("contain", "Parent Family");

        cy.visit(`/people/family/${parents.id}`);
        cy.get("#next-of-kin").should("contain", son.name);
        cy.intercept("PATCH", `**/api/family/${parents.id}/relationships/*`).as("clear");
        cy.get(`#related-families-list [data-related-family-id="${son.id}"]`).find("[data-next-of-kin='1']").click();
        cy.wait("@clear").its("response.statusCode").should("eq", 200);
        cy.get("#next-of-kin").should("not.exist");

        cy.visit(`/people/family/${son.id}`);
        cy.get("#next-of-kin").should("contain", parents.name);
        cy.intercept("DELETE", `**/api/family/${son.id}/relationships/*`).as("unlink");
        cy.get(`#related-families-list [data-related-family-id="${parents.id}"]`).find(".remove-related-family-btn").click();
        cy.get(".bootbox-confirm").should("be.visible").find(".bootbox-accept").click();
        cy.wait("@unlink").its("response.statusCode").should("eq", 204);
        cy.get("#related-families-empty").should("be.visible");
    });
});
