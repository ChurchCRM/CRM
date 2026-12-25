const staff = "groups-only";
const editor = "/admin/system/users/905/edit";
const places = "/api/locations";
const name = "Places12591 Staff Office";

describe("Manage places role", () => {
    function saveRole(assigned) {
        cy.setupAdminSession();
        cy.intercept("POST", `**${editor}`).as("saveUser");
        cy.visit(editor);
        cy.get("#role-places-manager").then(($role) => {
            const removing = $role.prop("checked") && !assigned;
            if ($role.prop("checked") !== assigned) {
                cy.get('[data-cy="role-card"][data-role="places-manager"]').click();
            }
            cy.get("#SaveButton").click();
            // Manage places is this person's only role, so removing it asks first.
            if (removing) {
                cy.get(".bootbox").should("contain", "Remove every role?").find(".btn-warning").click();
            }
        });
        cy.wait("@saveUser").its("response.statusCode").should("eq", 302);
        cy.visit(editor);
        cy.get("#role-places-manager").should(assigned ? "be.checked" : "not.be.checked");
    }

    after(() => {
        saveRole(false);
        cy.makePrivateAdminAPICall("GET", places).then(({ body }) => {
            for (const place of body.Locations.filter((location) => location.Name === name)) {
                cy.makePrivateAdminAPICall("DELETE", `${places}/${place.Id}`, null, 204);
            }
        });
    });

    it("lets an administrator delegate and revoke place management for a staff member", () => {
        cy.personaAPICall(staff, "POST", places, { Name: name }, 403);

        saveRole(true);
        cy.visit("/admin/system/users/905");
        cy.get('[data-cy="user-access-level"]').should("have.text", "Custom");
        cy.contains('[data-cy="permission-row"]', "Manage Groups and Roles").should("have.attr", "data-granted", "true");
        cy.contains('[data-cy="permission-row"]', "Manage places").should("have.attr", "data-granted", "true");

        cy.personaAPICall(staff, "POST", places, { Name: name }, 201).then(({ body }) => {
            const path = `${places}/${body.Id}`;
            cy.personaAPICall(staff, "PUT", path, { IsActive: false }).its("body.IsActive").should("eq", false);
            cy.makePrivateAdminAPICall("GET", path).its("body").should("include", { Name: name, IsActive: false });
        });

        saveRole(false);
        cy.personaAPICall(staff, "GET", places, null, 403);
    });

    it("assigns the role while creating the account", () => {
        const personId = 12;
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${personId}/`, null, [200, 404]);
        cy.then(() => Cypress.session.clearAllSavedSessions());
        cy.setupAdminSession();
        cy.visit(`/admin/system/users/new?personId=${personId}`);
        cy.get("#role-places-manager").should("not.be.checked");
        cy.get('[data-cy="role-card"][data-role="places-manager"]').click();
        cy.get("#SaveButton").click();
        cy.location("pathname").should("match", /\/admin\/system\/users$/);
        cy.visit(`/admin/system/users/${personId}/edit`);
        cy.get("#role-places-manager").should("be.checked");
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${personId}/`, null, 200);
        cy.then(() => Cypress.session.clearAllSavedSessions());
    });
});
