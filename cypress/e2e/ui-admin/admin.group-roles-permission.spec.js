/// <reference types="cypress" />

import { saveEditorRoles } from "../../support/user-access";

// noperm.user (901) holds nothing, so each block gives it exactly one kind of access.
const STAFF = "zero-permission-staff";
const STAFF_ID = 901;
const ROLE = "Cy group roles role";
const EDITOR = "/admin/system/options?mode=grproles";

const status = (options) => cy.request({ followRedirect: false, failOnStatusCode: false, ...options }).its("status");

const submitForm = (page, action, fields) =>
    cy.request(page).then(({ body }) => {
        const token = Cypress.$(new DOMParser().parseFromString(body, "text/html")).find("#roleEditorForm input[name=csrf_token]").val();
        cy.request({
            method: "POST",
            url: action,
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: new URLSearchParams([["csrf_token", token], ...fields]).toString(),
            followRedirect: false,
        })
            .its("status")
            .should("eq", 302);
    });

const roleKeys = () => {
    cy.setupAdminSession({ forceLogin: true });
    return cy.request("/admin/system/roles").then(({ body }) =>
        Cypress.$(new DOMParser().parseFromString(body, "text/html"))
            .find('[data-cy="role"]')
            .filter((_, card) => card.textContent.includes(ROLE))
            .map((_, card) => card.dataset.role)
            .get(),
    );
};

const removeRole = () => {
    saveEditorRoles(STAFF_ID, []);
    roleKeys().then((keys) => {
        for (const key of keys) {
            submitForm(`/admin/system/roles/${key}/edit`, `/admin/system/roles/${key}/delete`, []);
        }
    });
};

const giveCustomRole = (area) => {
    removeRole();
    submitForm("/admin/system/roles/new", "/admin/system/roles/new", [
        ["name", ROLE],
        ["roles[]", area],
    ]);
    roleKeys().then(([key]) => saveEditorRoles(STAFF_ID, [key]));
};

// Opens the editor as the staff login and checks the page it lands on.
const openEditor = (allowed) => {
    cy.setupPersonaSession(STAFF);
    cy.request({ url: EDITOR, followRedirect: false }).then(({ status: code, headers }) => {
        if (allowed) {
            expect(code).to.eq(302);
            expect(headers.location).to.contain("mode=grproles").and.contain("ListID=");
        } else {
            expect(code).to.eq(302);
            expect(headers.location).to.contain("/system/access-denied");
        }
    });
    if (allowed) {
        cy.visit(EDITOR);
        cy.location("search").should("contain", "ListID=");
        cy.contains("Group Member Roles Editor").should("be.visible");
    } else {
        cy.visit(EDITOR, { failOnStatusCode: false });
        cy.location("pathname").should("contain", "/system/access-denied");
    }
};

describe("Who can open the Group Member Roles Editor", () => {
    after(removeRole);

    it("lets an administrator open it", () => {
        cy.setupAdminSession();
        cy.visit(EDITOR);
        cy.location("search").should("contain", "mode=grproles");
        cy.contains("Group Member Roles Editor").should("be.visible");
    });

    it("opens it with only Groups: Member Roles, and nothing else under /admin", () => {
        giveCustomRole("groups.roles");
        openEditor(true);
        cy.setupPersonaSession(STAFF);
        // Other option lists stay with administrators.
        cy.request({ url: "/admin/system/options?mode=grptypes", followRedirect: false }).then(({ status: code, headers }) => {
            expect(code).to.eq(302);
            expect(headers.location).to.contain("/system/access-denied");
        });
        status({ url: "/admin/system/users" }).should("eq", 302);
        cy.visit("/dashboard");
        cy.get('.navbar-vertical a[href$="/admin/system/options?mode=grproles"]').should("exist");
    });

    it("refuses it to a role without groups.roles.manage", () => {
        giveCustomRole("people.edit");
        openEditor(false);
    });

    it("refuses it to Groups: Manage alone", () => {
        giveCustomRole("groups.manage");
        openEditor(false);
    });

    it("refuses it to a login with no role", () => {
        removeRole();
        openEditor(false);
    });
});

// Saving and deleting a group role through the editor, as a login that holds only Groups: Member Roles.
// The group starts with Member (1, the default), Leader (2) and Helper (3), one seeded person in each.
describe("Editing group roles with only Groups: Member Roles", () => {
    const people = { member: 2, leader: 3, helper: 4 };
    const roleIds = { Member: 1, Leader: 2, Helper: 3 };
    let groupId;
    let roleListId;
    const groupName = `Cy group roles ${Date.now()}`;

    const groupApi = (method, path, body, status) =>
        cy.makePrivateAdminAPICall(method, `/api/groups/${groupId}${path}`, body, status);

    const editorRow = (roleId) => cy.get(`#optionsTable tbody tr[data-option-id="${roleId}"]`);

    const openGroupInEditor = () => {
        cy.setupPersonaSession(STAFF);
        cy.visit(EDITOR);
        cy.get("#groupRolesGroup").select(groupName);
        cy.location("search").should("contain", `ListID=${roleListId}`);
        cy.get("#groupRolesGroup option:selected").should("have.text", groupName);
    };

    const roleNamesInOrder = () =>
        cy.get("#optionsTable tbody tr .option-name-input").then(($inputs) => $inputs.map((_, input) => input.value).get());

    before(() => {
        giveCustomRole("groups.roles");
        cy.setupAdminSession({ forceLogin: true });
        cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName }, 200).then((resp) => {
            groupId = resp.body.Id;
            roleListId = resp.body.RoleListId;
            groupApi("POST", "/roles", { roleName: "Leader" }, 200);
            groupApi("POST", "/roles", { roleName: "Helper" }, 200);
            groupApi("POST", `/addperson/${people.member}`, { RoleID: roleIds.Member }, 200);
            groupApi("POST", `/addperson/${people.leader}`, { RoleID: roleIds.Leader }, 200);
            groupApi("POST", `/addperson/${people.helper}`, { RoleID: roleIds.Helper }, 200);
        });
    });

    after(() => {
        if (groupId) {
            cy.setupAdminSession({ forceLogin: true });
            cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, [200, 404]);
        }
        removeRole();
    });

    it("picks the group and saves a renamed role", () => {
        openGroupInEditor();
        roleNamesInOrder().should("deep.equal", ["Member", "Leader", "Helper"]);

        editorRow(roleIds.Helper).find(".option-name-input").clear().type("Helper renamed");
        cy.intercept("PATCH", `**/admin/api/options/${roleListId}/${roleIds.Helper}`).as("saveRole");
        cy.get("#saveChangesBtn").click();
        cy.wait("@saveRole").its("response.statusCode").should("eq", 200);

        cy.reload();
        editorRow(roleIds.Helper).find(".option-name-input").should("have.value", "Helper renamed");
    });

    it("deletes the default role, which moves its members to the new default", () => {
        openGroupInEditor();
        editorRow(roleIds.Member).find('[data-bs-toggle="dropdown"]').click();
        editorRow(roleIds.Member).find(".delete-btn").click();
        cy.intercept("DELETE", `**/admin/api/options/${roleListId}/${roleIds.Member}*`).as("deleteRole");
        cy.get(".bootbox .bootbox-accept").click();
        cy.wait("@deleteRole").its("response.statusCode").should("eq", 200);

        cy.reload();
        roleNamesInOrder().should("deep.equal", ["Leader", "Helper renamed"]);

        cy.setupAdminSession({ forceLogin: true });
        groupApi("GET", "", null, 200).its("body.DefaultRole").should("eq", roleIds.Leader);
        groupApi("GET", "/members", null, 200).then((resp) => {
            const members = resp.body.Person2group2roleP2g2rs
                .map((member) => [member.PersonId, member.RoleId])
                .sort((a, b) => a[0] - b[0]);
            expect(members, "the deleted role's member moves to the new default").to.deep.equal([
                [people.member, roleIds.Leader],
                [people.leader, roleIds.Leader],
                [people.helper, roleIds.Helper],
            ]);
        });
        groupApi("GET", "/roles", null, 200).then((resp) => {
            const order = [...resp.body]
                .sort((a, b) => a.OptionSequence - b.OptionSequence)
                .map((role) => [role.OptionId, role.OptionSequence]);
            expect(order, "remaining roles keep their order").to.deep.equal([
                [roleIds.Leader, 1],
                [roleIds.Helper, 2],
            ]);
        });
    });
});
