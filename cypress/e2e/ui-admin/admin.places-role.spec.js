const staff = "groups-only";
const editor = "/admin/system/users/905/edit";
const places = "/api/locations";
const name = "Places12591 Staff Office";

describe("Manage places role", () => {
    function saveRole(assignment) {
        cy.setupAdminSession();
        cy.intercept("POST", "**/admin/system/users/905/places-role").as("saveRole");
        cy.visit(editor);
        cy.get("#placesRole").select(assignment);
        cy.get("#savePlacesRole").click();
        cy.wait("@saveRole").its("response.statusCode").should("eq", 302);
        cy.get("#placesRole").should("have.value", assignment);
    }

    after(() => {
        saveRole("unassigned");
        cy.makePrivateAdminAPICall("GET", places).then(({ body }) => {
            for (const place of body.Locations.filter((location) => location.Name === name)) {
                cy.makePrivateAdminAPICall("DELETE", `${places}/${place.Id}`, null, 204);
            }
        });
    });

    it("lets an administrator delegate and revoke place management for a staff member", () => {
        cy.personaAPICall(staff, "POST", places, { Name: name }, 403);

        saveRole("assigned");
        cy.visit("/admin/system/users/905");
        cy.get('[data-cy="user-access-level"]').should("have.text", "Custom");
        cy.contains('[data-cy="permission-row"]', "Manage Groups and Roles").should("have.attr", "data-granted", "true");
        cy.contains('[data-cy="permission-row"]', "Manage places").should("have.attr", "data-granted", "true");

        cy.personaAPICall(staff, "POST", places, { Name: name }, 201).then(({ body }) => {
            const path = `${places}/${body.Id}`;
            cy.personaAPICall(staff, "PUT", path, { IsActive: false }).its("body.IsActive").should("eq", false);
            cy.makePrivateAdminAPICall("GET", path).its("body").should("include", { Name: name, IsActive: false });
        });

        saveRole("unassigned");
        cy.personaAPICall(staff, "GET", places, null, 403);
    });
});
