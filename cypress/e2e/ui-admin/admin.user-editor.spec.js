import { editorAccess, saveEditorRoles } from "../../support/user-access";

describe("User Editor - ORM Migration Tests", () => {
    // Throwaway persons — not seeded users, safe to create/delete here.
    // Each test uses a DIFFERENT person ID so parallel CI workers (test-root
    // and test-subdir) never race on the same DB row.
    // Test 1: PersonID=6 (Constance Hart, constance.hart@example.com, family 2)
    // Test 2: PersonID=5 (Albert Campbell, albert.garcia@example.com, family 1)
    const throwawayPersonId = 6;
    const throwawayPersonId2 = 5;

    beforeEach(() => {
        cy.setupAdminSession();
    });

    // The trailing slash matters: without it the route 404s and the account leaks (#9782).
    // An API call's Set-Cookie replaces the browser session, so saved sessions are cleared after it.
    function deleteUser(personId, expected) {
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${personId}/`, null, expected);
        cy.then(() => Cypress.session.clearAllSavedSessions());
    }

    function openNewUser(personId) {
        deleteUser(personId, [200, 404]);
        cy.setupAdminSession();
        cy.intercept("POST", `**/admin/system/users/new*`).as("saveUser");
        cy.visit(`admin/system/users/new?personId=${personId}`);
        cy.contains("User Editor");
        cy.get("#roleCard").should("be.visible");
    }

    it("Should give roles to a new user and write no permission switches", () => {
        openNewUser(throwawayPersonId);
        cy.get('[data-cy="role-card"][data-role="people.edit"]').click();
        cy.get('[data-cy="role-card"][data-role="events.add"]').click();
        cy.get("#SaveButton").click();
        cy.wait("@saveUser").its("response.statusCode").should("eq", 302);

        editorAccess(throwawayPersonId).should((access) => {
            expect(access.roles).to.deep.equal(["events.add", "people.edit"]);
            expect(access.legacy, "no permission switch is written").to.deep.equal([]);
        });

        cy.visit(`admin/system/users/${throwawayPersonId}/edit`);
        cy.get("#role-people-edit").should("be.checked");
        cy.get("#role-events-add").should("be.checked");
        cy.get("#role-people-add").should("not.be.checked");
        cy.get('input[name="legacy[]"]').should("not.exist");
        deleteUser(throwawayPersonId, 200);
    });

    it("Should give Ministries: Manage Mine without Ministries: Manage All, and show it on the user page", () => {
        openNewUser(throwawayPersonId2);
        cy.get('[data-cy="role-card"][data-role="ministries.manage-mine"]').click();
        cy.get("#SaveButton").click();
        cy.wait("@saveUser").its("response.statusCode").should("eq", 302);

        cy.visit(`admin/system/users/${throwawayPersonId2}/edit`);
        cy.get("#role-ministries-manage-mine").should("be.checked");
        cy.get("#role-ministries-manage-all").should("not.be.checked");
        cy.get('#accessPreviewBody [data-permission="ministries.manage"]')
            .should("have.attr", "data-allowed", "false")
            .and("contain", "Only in the ministries they coordinate");

        cy.visit(`admin/system/users/${throwawayPersonId2}`);
        cy.contains('[data-cy="permission-row"]', "Manage My Ministries").should("have.attr", "data-granted", "true");
        cy.contains('[data-cy="permission-row"]', "Manage all ministries").should("have.attr", "data-granted", "false");
        deleteUser(throwawayPersonId2, 200);
    });

    it("Should update username via ORM", () => {
        // The username field is independent of access level, so exercising it on
        // the admin user (PersonID 1) is safe — its mode/permissions are untouched.
        //
        // Reset to canonical username first in case a prior run was interrupted
        // after mutating to 'admin_orm_test' but before restoring.
        cy.intercept("POST", "**/admin/system/users/1/edit*").as("resetIfNeeded");
        cy.visit("admin/system/users/1/edit");
        cy.contains("User Editor");
        cy.get("#UserName").then(($input) => {
            if ($input.val() !== "Admin") {
                cy.get("#UserName").clear().type("Admin");
                cy.get("#SaveButton").click();
                cy.wait("@resetIfNeeded");
            }
        });

        const newUsername = "admin_orm_test";
        cy.intercept("POST", "**/admin/system/users/1/edit*").as("saveUser");
        cy.get("#UserName").clear().type(newUsername);
        cy.get("#SaveButton").click();
        cy.wait("@saveUser");

        cy.visit("admin/system/users/1/edit");
        cy.get("#UserName").should("have.value", newUsername);

        // Restore to canonical seed username
        cy.intercept("POST", "**/admin/system/users/1/edit*").as("restoreUser");
        cy.get("#UserName").clear().type("Admin");
        cy.get("#SaveButton").click();
        cy.wait("@restoreUser");
    });
});

describe("User Editor - Person picker (no ?personId)", () => {
    before(() => {
        cy.setupAdminSession();
    });

    it("Shows the person-picker dropdown when no personId is given", () => {
        cy.visit("admin/system/users/new");
        cy.contains("User Editor");
        // The native <select> stays in DOM after TomSelect hides it
        cy.get("#personSelect").should("exist");
        // Username field present
        cy.get("#UserName").should("exist");
        // Role cards present, with nothing given yet
        cy.get('input[name="roles[]"]').should("have.length.greaterThan", 5);
        cy.get('input[name="roles[]"]:checked').should("not.exist");
        // Save button present
        cy.get("#SaveButton").should("exist");
    });
});

describe("User Editor - roles on an existing user", () => {
    const personId = 901; // noperm.user: no roles, every permission switch off
    const card = (role) => cy.get(`[data-cy="role-card"][data-role="${role}"]`);

    const saveAndReopen = () => {
        cy.intercept("POST", `**/admin/system/users/${personId}/edit*`).as("editUser");
        cy.get("#SaveButton").click();
        cy.wait("@editUser").its("response.statusCode").should("eq", 302);
        cy.visit(`/admin/system/users/${personId}/edit`);
        cy.contains("User Editor");
    };

    const reset = () => saveEditorRoles(personId, [], []);

    before(reset);
    after(reset);

    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("gives and then removes Ministries: Manage Mine", () => {
        cy.visit(`/admin/system/users/${personId}/edit`);
        cy.contains("User Editor");
        cy.get("#role-ministries-manage-mine").should("not.be.checked");
        card("ministries.manage-mine").click();
        card("notes").click();
        saveAndReopen();
        cy.get("#role-ministries-manage-mine").should("be.checked");
        cy.get("#role-ministries-manage-all").should("not.be.checked");
        editorAccess(personId).its("roles").should("deep.equal", ["ministries.manage-mine", "notes"]);

        card("ministries.manage-mine").click();
        saveAndReopen();
        cy.get("#role-ministries-manage-mine").should("not.be.checked");
        editorAccess(personId).its("roles").should("deep.equal", ["notes"]);
    });
});
