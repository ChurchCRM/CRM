/// <reference types="cypress" />

import { CHILD, createHousehold, HEAD, SPOUSE } from "../../../support/directory-listing";

const suffix = String(Date.now()).slice(-8);
const familyName = `PhoneLink${suffix}`;
const teacher = `Teacher${suffix}`;
const mother = `Mother${suffix}`;
const student = `Student${suffix}`;
const homeOnly = `HomeOnly${suffix}`;
const teacherPhone = "+44 7700 900123";
const studentPhone = "+44 (7700) 900-124";
const motherPhone = "07700 900125";
const familyPhone = "+44 (20) 7946 0123";

const teacherHref = "tel:+447700900123";
const studentHref = "tel:+447700900124";
const motherHref = "tel:07700900125";
const familyHref = "tel:+442079460123";

describe("Staff call links retain the international dialing prefix (#14986)", () => {
    let groupId;
    let familyId;
    let ids;

    before(() => {
        createHousehold({ name: familyName, homePhone: familyPhone }, [
            { firstName: teacher, lastName: familyName, roleId: HEAD, gender: 1, cellPhone: teacherPhone },
            { firstName: mother, lastName: familyName, roleId: SPOUSE, gender: 2, cellPhone: motherPhone },
            { firstName: student, lastName: familyName, roleId: CHILD, gender: 1, birthDate: "2015-06-15", cellPhone: studentPhone },
            { firstName: homeOnly, lastName: familyName, roleId: CHILD, gender: 2, homePhone: familyPhone },
        ]).then((household) => {
            familyId = household.familyId;
            ids = household.ids;
        });
        cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName: `Calls ${suffix}`, isSundaySchool: true }, 200)
            .then(({ body }) => {
                groupId = body.Id;
                return cy.makePrivateAdminAPICall("GET", `/api/groups/${groupId}/roles`, null, 200);
            })
            .then(({ body: roles }) => {
                cy.makePrivateAdminAPICall("POST", `/api/groups/${groupId}/addperson/${ids[teacher]}`, {
                    RoleID: roles.find((role) => role.OptionName === "Teacher").OptionId,
                }, 200);
                cy.makePrivateAdminAPICall("POST", `/api/groups/${groupId}/addperson/${ids[student]}`, {
                    RoleID: roles.find((role) => role.OptionName === "Student").OptionId,
                }, 200);
            });
    });

    after(() => {
        if (groupId) cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, 200);
        if (familyId) cy.cleanupFamilies([familyId]);
    });

    beforeEach(() => cy.setupStandardSession());

    it("keeps international and domestic call destinations in the photo directory", () => {
        cy.visit("/people/photos?photosOnly=0&perPage=0");
        for (const [person, href] of [[student, studentHref], [mother, motherHref], [homeOnly, familyHref]]) {
            cy.get(`#photo-grid a[href$="/people/view/${ids[person]}"]`)
                .first()
                .closest(".card")
                .find('a[href^="tel:"]')
                .should("have.attr", "href", href);
        }
    });

    it("keeps the teacher, student and family call destinations in the roster and details", () => {
        cy.visit(`/groups/sundayschool/class/${groupId}`);
        cy.get(`[data-role="Teacher"][data-person-id="${ids[teacher]}"]`)
            .find('a[href^="tel:"]')
            .should("have.attr", "href", teacherHref);

        const row = `#sundayschool tr[data-person-id="${ids[student]}"]`;
        cy.get(row).within(() => {
            cy.contains('a[href^="tel:"]', studentPhone).should("have.attr", "href", studentHref);
            cy.contains('a[href^="tel:"]', teacherPhone).should("have.attr", "href", teacherHref);
            cy.contains('a[href^="tel:"]', motherPhone).should("have.attr", "href", motherHref);
        });
        // DataTables Responsive hides the actions column when space is limited.
        // Open its disclosure at the leading edge of the cell, not the person link.
        cy.get(row).then(($row) => {
            if (!$row.find('[data-bs-toggle="dropdown"]:visible').length) {
                cy.wrap($row).find("td.dtr-control").first().click(8, 8);
            }
        });
        cy.get("#sundayschool").find('[data-bs-toggle="dropdown"]:visible').first().scrollIntoView().click();
        cy.get(`[data-bs-target="#studentModal-${ids[student]}"]:visible`).click();

        cy.get(`#studentModal-${ids[student]}`).should("be.visible").within(() => {
            cy.contains('a[href^="tel:"]', studentPhone).should("have.attr", "href", studentHref);
            cy.contains('a[href^="tel:"]', familyPhone).should("have.attr", "href", familyHref);
            cy.contains('a[href^="tel:"]', teacherPhone).should("have.attr", "href", teacherHref);
            cy.contains('a[href^="tel:"]', motherPhone).should("have.attr", "href", motherHref);
        });
    });
});
