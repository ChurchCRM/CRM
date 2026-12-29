/// <reference types="cypress" />

import { saveFamilyEditor } from "../../support/family-editor";
import { createPersonInEditor } from "../../support/person-editor";

const LAST_NAME = "Famergeui";

describe("Administrator merges a duplicate family into the family they keep", () => {
    const suffix = `${Date.now()}`.slice(-6);
    const ids = {};
    const families = {};

    before(() => {
        createPersonInEditor({ FirstName: `Riley${suffix}`, LastName: LAST_NAME, Gender: 2, Classification: 1, Family: -1, FamilyRole: 1 })
            .then((id) => {
                ids.keptHead = id;
                return cy.makePrivateAdminAPICall("GET", `/api/person/${id}`, null, 200);
            })
            .then(({ body }) => {
                families.winner = Number(body.FamId);
                return createPersonInEditor({ FirstName: `Quinn${suffix}`, LastName: LAST_NAME, Gender: 1, Classification: 1, Family: -1, FamilyRole: 1 });
            })
            .then((id) => {
                ids.duplicateHead = id;
                return cy.makePrivateAdminAPICall("GET", `/api/person/${id}`, null, 200);
            })
            .then(({ body }) => {
                families.duplicate = Number(body.FamId);
                return createPersonInEditor({ FirstName: `Morgan${suffix}`, LastName: LAST_NAME, Gender: 2, Classification: 1, Family: families.duplicate, FamilyRole: 3 });
            })
            .then((id) => {
                ids.child = id;
            });
        cy.then(() => saveFamilyEditor(families.winner, { c5: `Kept audit ${suffix}` }));
        cy.then(() => saveFamilyEditor(families.duplicate, { c5: `Duplicate audit ${suffix}` }));
        cy.then(() => cy.makePrivateAdminAPICall("POST", `/api/family/${families.duplicate}/note`, { text: `Moving house ${suffix}` }, 201));
    });

    after(() => {
        cy.cleanupFamilies([families.winner, families.duplicate].filter(Boolean));
    });

    it("keeps the flow away from people who are not administrators", () => {
        cy.setupPersonaSession("staff-all-but-admin");
        cy.visit(`/people/family/${families.winner}`);
        cy.get("#family-actions-dropdown").click();
        cy.get("#mergeDuplicateFamily").should("not.exist");
        cy.request({ url: `/admin/families/merge?winner=${families.winner}&duplicate=${families.duplicate}`, followRedirect: false })
            .then((response) => {
                expect(response.status).to.eq(302);
                expect(response.headers.location).to.include("access-denied");
            });
        cy.request({ url: `/api/family/${families.duplicate}`, failOnStatusCode: false }).its("status").should("equal", 200);
    });

    it("lists the members that move, picks a value, confirms and lands on one combined family", () => {
        cy.setupAdminSession();
        cy.visit(`/people/family/${families.winner}`);
        cy.get("#family-actions-dropdown").click();
        cy.get("#mergeDuplicateFamily").should("have.attr", "href").and("contain", `/admin/families/merge?winner=${families.winner}`);

        cy.visit(`/admin/families/merge?winner=${families.winner}&duplicate=${families.duplicate}`);
        cy.get(`#family-merge-members [data-member-id="${ids.duplicateHead}"]`).should("contain", `Quinn${suffix}`);
        cy.get(`#family-merge-members [data-member-id="${ids.child}"]`).should("contain", `Morgan${suffix}`);
        cy.get("#family-merge-members [data-member-id]").should("have.length", 2);
        cy.get('#family-merge-moves [data-move-kind="Members"]').should("contain", "2");
        cy.get('#family-merge-moves [data-move-kind="Notes"]').should("exist");
        cy.get("#family-merge-warnings").should("contain", "never merges them");

        cy.get('tr[data-pick-key="custom:c5"] input[value="duplicate"]').check();

        cy.get("#family-merge-confirm").click();
        cy.get(".bootbox .modal-title").should("have.text", "Merge Families");
        cy.get(".bootbox .btn-danger").click();

        cy.location("pathname").should("match", new RegExp(`/people/family/${families.winner}$`));
        cy.reload();
        cy.get("#family-custom-fields").should("contain", `Duplicate audit ${suffix}`).and("not.contain", `Kept audit ${suffix}`);
        cy.contains(`Moving house ${suffix}`);
        cy.contains(`(#${families.duplicate})`).should("contain", "merged the duplicate family");
        cy.contains(`Morgan${suffix}`);

        cy.request({ url: `/api/family/${families.duplicate}`, failOnStatusCode: false }).its("status").should("equal", 404);
        cy.request(`/api/person/${ids.child}`).its("body.FamId").then((famId) => expect(Number(famId)).to.equal(families.winner));
    });
});

describe("Family merge shows which members have died", () => {
    const suffix = `${Date.now()}`.slice(-6);
    const ids = {};
    const families = {};
    const familyOf = (id) => cy.makePrivateAdminAPICall("GET", `/api/person/${id}`, null, 200).then(({ body }) => Number(body.FamId));

    before(() => {
        createPersonInEditor({ FirstName: `Avery${suffix}`, LastName: LAST_NAME, Gender: 1, Classification: 1, Family: -1, FamilyRole: 1 })
            .then(familyOf)
            .then((famId) => {
                families.winner = famId;
                return createPersonInEditor({ FirstName: `Pat${suffix}`, LastName: LAST_NAME, Gender: 2, Classification: 1, Family: famId, FamilyRole: 3 });
            })
            .then(() => createPersonInEditor({ FirstName: `Jordan${suffix}`, LastName: LAST_NAME, Gender: 1, Classification: 1, Family: -1, FamilyRole: 1 }))
            .then((id) => {
                ids.duplicateHead = id;
                return familyOf(id);
            })
            .then((famId) => {
                families.duplicate = famId;
                return createPersonInEditor({
                    FirstName: `Pat${suffix}`,
                    LastName: LAST_NAME,
                    Gender: 2,
                    Classification: 1,
                    Family: famId,
                    FamilyRole: 3,
                    IsDeceased: true,
                    DateDeceased: "2020-01-01",
                });
            })
            .then((id) => {
                ids.deceased = id;
            });
    });

    after(() => {
        cy.cleanupFamilies([families.winner, families.duplicate].filter(Boolean));
    });

    it("marks a deceased member in the members list and the matching pair, and still moves them", () => {
        cy.setupAdminSession();
        cy.visit(`/admin/families/merge?winner=${families.winner}&duplicate=${families.duplicate}`);
        cy.get(`#family-merge-members [data-member-id="${ids.deceased}"] .badge`).should("have.text", "Deceased");
        cy.get(`#family-merge-members [data-member-id="${ids.duplicateHead}"] .badge`).should("not.exist");
        cy.get(`#family-merge-same-people [data-same-person="${ids.deceased}"] .badge`).should("have.length", 1).and("have.text", "Deceased");

        cy.get("#family-merge-confirm").click();
        cy.get(".bootbox .btn-danger").click();
        cy.location("pathname").should("match", new RegExp(`/people/family/${families.winner}$`));
        familyOf(ids.deceased).should("equal", families.winner);
    });
});
