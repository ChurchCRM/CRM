/// <reference types="cypress" />

import { createPersonInEditor } from "../../support/person-editor";

const NOT_A_USER = "Not a user yet, cannot sign in";

describe("Sunday School administrator finds teachers who cannot sign in and invites them", () => {
    const suffix = `${Date.now()}`.slice(-6);
    const people = {};
    let classId;
    let teacherRoleId;

    const addTeacher = (personId) => cy.request("POST", `/api/groups/${classId}/addperson/${personId}`, { RoleID: teacherRoleId });
    const visitClass = () => cy.visit(`/groups/sundayschool/class/${classId}`);

    before(() => {
        cy.setupAdminSession();
        createPersonInEditor({ FirstName: `Withmail${suffix}`, LastName: "Tchr", Gender: 2, Classification: 1, Family: 0, Email: `withmail${suffix}@example.com` }).then((id) => {
            people.withEmail = id;
        });
        createPersonInEditor({ FirstName: `Nomail${suffix}`, LastName: "Tchr", Gender: 2, Classification: 1, Family: 0 }).then((id) => {
            people.noEmail = id;
        });
        cy.adminRequestLogin();
        cy.request("POST", "/api/groups/", { groupName: `Tchr class ${suffix}`, isSundaySchool: true })
            .its("body.Id")
            .then((id) => {
                classId = id;
                cy.request(`/api/groups/${id}/roles`).then(({ body }) => {
                    teacherRoleId = body.find((role) => role.OptionName === "Teacher").OptionId;
                });
            });
    });

    after(() => {
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${people.withEmail}/`, null, [200, 204, 404]);
        if (classId) {
            cy.makePrivateAdminAPICall("DELETE", `/api/groups/${classId}`, null, 200);
        }
        cy.cleanupPeople([people.withEmail, people.noEmail]);
    });

    it("adding a non-user as a teacher completes, and the API reports the gap with an invite path", () => {
        cy.adminRequestLogin();
        addTeacher(people.withEmail).its("status").should("eq", 200);
        cy.request(`/api/groups/${classId}/teacher-sign-in/${people.withEmail}`).its("body").then((body) => {
            expect(body.gap.status).to.eq("not-user");
            expect(body.canInvite).to.eq(true);
            expect(body.inviteUrl).to.contain(`/admin/system/users/new?personId=${people.withEmail}`);
        });
        addTeacher(people.noEmail);
        cy.request(`/api/groups/${classId}/teacher-sign-in/${people.noEmail}`).its("body.gap.status").should("eq", "no-email");
    });

    it("the roster and the dashboard flag both teachers, and the no-email one is sent to add an email", () => {
        cy.setupAdminSession();
        visitClass();
        cy.get(`[data-person-id="${people.withEmail}"] [data-teacher-sign-in="not-user"]`).should("contain", NOT_A_USER);
        cy.get(`[data-person-id="${people.withEmail}"] [data-teacher-invite]`).should("exist");
        cy.get(`[data-person-id="${people.noEmail}"] [data-teacher-sign-in="no-email"]`).should("exist");
        cy.get(`[data-person-id="${people.noEmail}"] [data-teacher-invite]`).should("not.exist");
        cy.get(`[data-person-id="${people.noEmail}"]`).contains("a", "Add an email first");

        cy.visit("/groups/sundayschool/dashboard");
        cy.get("#teachers-to-invite").within(() => {
            cy.get(`[data-teacher-person-id="${people.withEmail}"]`).should("contain", `Tchr class ${suffix}`);
            cy.get(`[data-teacher-person-id="${people.noEmail}"]`).contains("a", "Add an email first");
        });
    });

    it("inviting from the dashboard list creates the user, and the teacher then shows as invited", () => {
        cy.setupAdminSession();
        cy.visit("/groups/sundayschool/dashboard");
        cy.get(`[data-teacher-person-id="${people.withEmail}"] [data-teacher-invite]`).click();
        cy.location("pathname").should("include", "/admin/system/users/new");
        cy.get("#userEditorForm").should("exist");
        cy.get('button[name="save"]').first().click();
        cy.location("pathname").should("include", "/admin/system/users");

        visitClass();
        cy.get(`[data-person-id="${people.withEmail}"] [data-teacher-sign-in="invited"]`).should("exist");
        cy.get(`[data-person-id="${people.withEmail}"] [data-teacher-invite]`).should("not.exist");
    });

    it("a teacher removed from the class drops off the dashboard list", () => {
        cy.adminRequestLogin();
        cy.request("DELETE", `/api/groups/${classId}/removeperson/${people.noEmail}`).its("status").should("eq", 200);
        cy.setupAdminSession();
        cy.visit("/groups/sundayschool/dashboard");
        cy.get(`[data-teacher-person-id="${people.noEmail}"]`).should("not.exist");
    });
});
