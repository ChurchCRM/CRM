/// <reference types="cypress" />

describe("Money custom fields in a locale that groups thousands with dots", () => {
    const setLanguage = (value) =>
        cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value }, 200);

    const save = (path, button, destination) => {
        cy.intercept({ method: "POST", pathname: `**${path.split("?")[0]}` }).as("saveMoney");
        cy.get(`[name="${button}"]`).click();
        cy.wait("@saveMoney");
        cy.location("pathname").should("include", destination);
    };

    const checkAmounts = (path, field, button, destination) => {
        const input = `input[name="${field}"]`;
        cy.visit(path);
        cy.get(input).clear().type("12,50");
        save(path, button, destination);

        cy.visit(path);
        cy.get(input).should("have.value", "12.50");
        save(path, button, destination);

        cy.visit(path);
        cy.get(input).should("have.value", "12.50").clear().type("1.234,50");
        save(path, button, destination);

        cy.visit(path);
        cy.get(input).should("have.value", "1234.50");
    };

    before(() => setLanguage("de_DE"));
    beforeEach(() => cy.setupAdminSession({ forceLogin: true }));
    after(() => setLanguage(""));

    [
        ["Person editor", "/people/person/2/edit", "c12", "PersonSubmit", "/people/view/2", "1250.00"],
        // The Family editor round trip is left out until #13245: with it, person.properties-address.spec.js
        // (a few specs later) stopped finding the map for seed person 2 in family 1. Cause not yet found.
    ].forEach(([editor, path, field, button, destination, seededAmount]) => {
        context(editor, () => {
            afterEach(() => {
                cy.visit(path);
                cy.get(`input[name="${field}"]`).clear().type(seededAmount);
                save(path, button, destination);
            });

            it("stores localized amounts and preserves cents on an unchanged save", () => {
                checkAmounts(path, field, button, destination);
            });
        });
    });

    context("Group member properties", () => {
        let groupId;

        afterEach(() => {
            if (groupId) {
                cy.request("POST", `/api/groups/${groupId}/setGroupSpecificPropertyStatus`, {
                    GroupSpecificPropertyStatus: false,
                });
                cy.request("DELETE", `/api/groups/${groupId}`);
            }
        });

        it("stores localized amounts and preserves cents on an unchanged save", () => {
            cy.request("POST", "/api/groups/", { groupName: `Money properties ${Date.now()}` }).then(({ body }) => {
                groupId = body.Id;
                cy.request("POST", `/api/groups/${groupId}/addperson/2`, { RoleID: 1 });
                cy.request("POST", `/api/groups/${groupId}/setGroupSpecificPropertyStatus`, {
                    GroupSpecificPropertyStatus: true,
                });

                cy.visit(`/groups/${groupId}/properties/form`);
                cy.get("#newFieldType").select("10");
                cy.get("#newFieldName").type("Member amount");
                cy.intercept("POST", `**/groups/${groupId}/properties/form`).as("addField");
                cy.get('button[name="AddField"]').click();
                cy.wait("@addField");

                checkAmounts(`/groups/${groupId}/members/2/properties`, "c1", "GroupPropSubmit", "/people/view/2");
            });
        });
    });
});
