describe("User Editor - ORM Migration Tests", () => {
    // Throwaway persons — not seeded users, safe to create/delete here.
    // Each test uses a DIFFERENT person ID so parallel CI workers (test-root
    // and test-subdir) never race on the same DB row.
    // Test 1: PersonID=6 (Constance Hart, constance.hart@example.com, family 2)
    // Test 2: PersonID=5 (Albert Campbell, albert.garcia@example.com, family 1)
    // Test 3: PersonID=9 (Jean Hart — no seeded user account, avoids PersonID 7 which is 'locked.user')
    const throwawayPersonId = 6;
    const throwawayPersonId2 = 5;
    const throwawayPersonId3 = 9;   // Jean Hart — no seeded user account

    beforeEach(() => {
        cy.setupAdminSession();
    });

    function createCustomUser() {
        // Defensive pre-delete: the user may legitimately not exist yet, so 404 is allowed.
        // The trailing slash is required — the route is declared as $group->delete('/') inside
        // $app->group('/api/user/{userId}'), so the slash-less form 404s and the call no-ops
        // (issue #9782).
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${throwawayPersonId}/`, null, [200, 404]);
        // The API call's response Set-Cookie will overwrite the browser's session cookie
        // and contaminate the Cypress 'admin-session' cache when cy.session() implicitly
        // saves the current browser state. Clear all saved sessions then force a fresh
        // admin login to rebuild the 'admin-session' cache with a valid admin cookie.
        cy.then(() => Cypress.session.clearAllSavedSessions());
        cy.setupAdminSession();
        cy.intercept("POST", `**/admin/system/users/new*`).as("saveUser");
        cy.visit(`admin/system/users/new?personId=${throwawayPersonId}`);
        cy.contains("User Editor");
        cy.get("#customPermissions").should("be.visible");
    }

    function deleteUser() {
        // withCredentials:false prevents sending the session cookie on the request
        // but the response Set-Cookie still updates the browser jar, contaminating
        // the 'admin-session' Cypress cache. Clear all sessions after cleanup so
        // the next test's beforeEach re-establishes a clean admin session.
        //
        // The user was created by createCustomUser(), so this must return 200.
        // Accepting 404 would hide a cleanup that never ran (issue #9782).
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${throwawayPersonId}/`, null, 200);
        cy.then(() => Cypress.session.clearAllSavedSessions());
    }

    function createCustomUser2() {
        // Defensive pre-delete — 404 allowed, see createCustomUser().
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${throwawayPersonId2}/`, null, [200, 404]);
        cy.then(() => Cypress.session.clearAllSavedSessions());
        cy.setupAdminSession();
        cy.intercept("POST", `**/admin/system/users/new*`).as("saveUser");
        cy.visit(`admin/system/users/new?personId=${throwawayPersonId2}`);
        cy.contains("User Editor");
        cy.get("#customPermissions").should("be.visible");
    }

    function deleteUser2() {
        // Must succeed — the user was created by createCustomUser2().
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${throwawayPersonId2}/`, null, 200);
        cy.then(() => Cypress.session.clearAllSavedSessions());
    }

    it("Should persist a single Custom permission via ORM", () => {
        createCustomUser();
        cy.get("#Finance").check();
        cy.get("#SaveButton").click();
        cy.wait("@saveUser");

        // Verify the user was created and Finance flag persisted via edit form
        cy.visit(`admin/system/users/${throwawayPersonId}/edit`);
        cy.contains("User Editor");
        cy.get("#customPermissions").should("be.visible");
        cy.get("#Finance").should("be.checked");
        deleteUser();
    });

    it("Should persist multiple Custom permission changes via ORM", () => {
        createCustomUser2();
        cy.get("#EditRecords").should("be.visible").check();
        cy.get("#SaveButton").click();
        cy.wait("@saveUser");
        cy.wait(500);

        cy.visit(`admin/system/users/${throwawayPersonId2}/edit`);
        cy.contains("User Editor");
        cy.get("#customPermissions").should("be.visible");
        cy.get("#EditRecords").should("be.checked");
        deleteUser2();
    });

    it("Should persist Manage My Ministries for a Custom user, and show it on the user page (2026-09-18)", () => {
        // Person 10 has no seeded user account; a different row from the other tests
        // so parallel workers never race on it.
        const personId = 10;
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${personId}/`, null, [200, 404]);
        cy.then(() => Cypress.session.clearAllSavedSessions());
        cy.setupAdminSession();
        cy.intercept("POST", `**/admin/system/users/new*`).as("saveUser");
        cy.visit(`admin/system/users/new?personId=${personId}`);
        cy.contains("User Editor");
        cy.get("#customPermissions").should("be.visible");

        // Both switches exist, side by side, and only the coordinator's one is set.
        cy.get("label[for='ManageMinistries']").should("contain.text", "Manage Ministries");
        cy.get("label[for='ManageMyMinistries']").should("contain.text", "Manage My Ministries");
        cy.get("#ManageMyMinistries").check();
        cy.get("#ManageMinistries").should("not.be.checked");
        cy.get("#SaveButton").click();
        cy.wait("@saveUser");

        cy.visit(`admin/system/users/${personId}/edit`);
        cy.contains("User Editor");
        cy.get("#customPermissions").should("be.visible");
        cy.get("#ManageMyMinistries").should("be.checked");
        cy.get("#ManageMinistries").should("not.be.checked");

        // The trailing slash matters: without it the route 404s and the account leaks (#9782).
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${personId}/`, null, 200);
        cy.then(() => Cypress.session.clearAllSavedSessions());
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

    it("Should persist Manage Events permission for new Custom user", () => {
        // bEnabledEvents defaults to '1' in the seed — the #AddEvent toggle is present.
        // This test covers both states:
        //   - new user WITHOUT Manage Events → AddEvent unchecked after load (explicit FALSE row)
        //   - edit to enable Manage Events → AddEvent checked after reload (TRUE row)
        //   - switching to Administrator mode clears the toggle
        // Defensive pre-delete — 404 allowed, see createCustomUser().
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${throwawayPersonId3}/`, null, [200, 404]);
        cy.then(() => Cypress.session.clearAllSavedSessions());
        cy.setupAdminSession();

        // --- Part 1: Create user WITHOUT Manage Events (AddEvent unchecked) ---
        cy.intercept("POST", "**/admin/system/users/new*").as("saveUser");
        cy.visit(`admin/system/users/new?personId=${throwawayPersonId3}`);
        cy.contains("User Editor");
        cy.get("#customPermissions").should("be.visible");
        // Manage Events toggle is present and unchecked by default
        cy.get("#AddEvent").should("exist").should("not.be.checked");
        // Save without checking AddEvent
        cy.get("#SaveButton").click();
        cy.wait("@saveUser");

        // Reload edit — AddEvent must remain unchecked (explicit FALSE row was written)
        cy.visit(`admin/system/users/${throwawayPersonId3}/edit`);
        cy.contains("User Editor");
        cy.get("#customPermissions").should("be.visible");
        cy.get("#AddEvent").should("not.be.checked");

        // --- Part 2: Edit to grant Manage Events (AddEvent checked) ---
        cy.intercept("POST", `**/admin/system/users/${throwawayPersonId3}/edit*`).as("editUser");
        cy.get("#AddEvent").check();
        cy.get("#SaveButton").click();
        cy.wait("@editUser");

        // Reload edit — AddEvent must now be checked (TRUE row was written)
        cy.visit(`admin/system/users/${throwawayPersonId3}/edit`);
        cy.contains("User Editor");
        cy.get("#customPermissions").should("be.visible");
        cy.get("#AddEvent").should("be.checked");

        // --- Part 3: switching to Administrator clears AddEvent ---
        cy.contains(".form-selectgroup-item", "Administrator").click();
        cy.get("#AddEvent").should("not.be.checked");

        // Cleanup — the user was created above, so this must return 200.
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${throwawayPersonId3}/`, null, 200);
        cy.then(() => Cypress.session.clearAllSavedSessions());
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
        // Access level radios present
        cy.get('input[name="accessMode"]').should("have.length", 2);
        // Save button present
        cy.get("#SaveButton").should("exist");
    });
});

describe("User Editor - Manage My Ministries on an existing user (#10370)", () => {
    const personId = 901; // noperm.user: Custom access, every permission off

    const storedManageMyMinistries = () =>
        cy
            .dbQuery(
                "SELECT COUNT(*) AS v FROM user_role_uro AS uro INNER JOIN role_rol AS r ON r.rol_ID = uro.uro_rol_ID WHERE uro.uro_usr_ID = ? AND r.rol_Key = 'ministries.manage-mine'",
                [personId],
            )
            .then(({ rows }) => Number(rows[0].v));

    const saveAndReopen = () => {
        cy.intercept("POST", `**/admin/system/users/${personId}/edit*`).as("editUser");
        cy.get("#SaveButton").click();
        cy.wait("@editUser").its("response.statusCode").should("eq", 302);
        cy.visit(`/admin/system/users/${personId}/edit`);
        cy.contains("User Editor");
    };

    before(() => {
        storedManageMyMinistries().should("eq", 0);
        cy.dbQuery("SELECT COUNT(*) AS n FROM userconfig_ucfg WHERE ucfg_per_id = ?", [personId])
            .then(({ rows }) => Number(rows[0].n))
            .should("eq", 0);
    });

    after(() => {
        cy.dbQuery(
            "DELETE uro FROM user_role_uro AS uro INNER JOIN role_rol AS r ON r.rol_ID = uro.uro_rol_ID WHERE uro.uro_usr_ID = ? AND r.rol_Key = 'ministries.manage-mine'",
            [personId],
        );
        cy.dbQuery("DELETE FROM userconfig_ucfg WHERE ucfg_per_id = ?", [personId]);
    });

    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("grants and then revokes Manage My Ministries", () => {
        cy.visit(`/admin/system/users/${personId}/edit`);
        cy.contains("User Editor");
        cy.get('input[name="accessMode"][value="custom"]').check({ force: true });
        cy.get("#customPermissions").should("be.visible");
        cy.get("#ManageMyMinistries").should("not.be.checked").check();
        saveAndReopen();
        cy.get("#ManageMyMinistries").should("be.checked");
        cy.get("#ManageMinistries").should("not.be.checked");
        storedManageMyMinistries().should("eq", 1);

        cy.get('input[name="accessMode"][value="custom"]').should("be.checked");
        cy.get("#ManageMyMinistries").uncheck();
        saveAndReopen();
        cy.get("#ManageMyMinistries").should("not.be.checked");
        storedManageMyMinistries().should("eq", 0);
    });
});
