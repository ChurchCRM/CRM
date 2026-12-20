/// <reference types="cypress" />

// The class view's "Remove from Class" item calls removePersonFromGroup
// (DELETE /api/groups/{groupId}/removeperson/{personId}) and drops the row on success.
// The class is made here so the seed classes keep their students.
const PERSON_ID = 3;

describe("Remove a student from a Sunday School class", () => {
    let groupId;

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName: `Remove Class ${Date.now()}`, isSundaySchool: true }, 200)
            .then(({ body }) => {
                groupId = body.Id;
                return cy.makePrivateAdminAPICall("GET", `/api/groups/${groupId}/roles`, null, 200);
            })
            .then(({ body }) => {
                const student = body.find((role) => role.OptionName === "Student");
                cy.makePrivateAdminAPICall("POST", `/api/groups/${groupId}/addperson/${PERSON_ID}`, { RoleID: student.OptionId }, 200);
            });
    });

    after(() => {
        if (groupId) cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, 200);
    });

    beforeEach(() => cy.setupStandardSession());

    it("removes the person through the group API and drops their row", () => {
        const row = `#sundayschool tbody tr.ss-member[data-person-id="${PERSON_ID}"]`;
        cy.intercept("DELETE", `**/api/groups/${groupId}/removeperson/${PERSON_ID}`).as("removePerson");
        cy.visit(`groups/sundayschool/class/${groupId}`);

        cy.get(row).find('[data-bs-toggle="dropdown"]').click();
        cy.get(row).find(".remove-from-class").click();
        cy.get(".bootbox .btn-warning").should("contain", "Remove").click();

        cy.wait("@removePerson").its("response.statusCode").should("eq", 200);
        cy.get(row).should("not.exist");

        cy.reload();
        cy.get("#sundayschool").should("exist");
        cy.get(row).should("not.exist");
    });
});
