/// <reference types="cypress" />

import { createPersonInEditor } from "../../support/person-editor";

const LAST_NAME = "Mergeui";

describe("Administrator merges a duplicate person into the record they keep", () => {
    const suffix = `${Date.now()}`.slice(-6);
    const ids = {};
    let familyId;

    before(() => {
        createPersonInEditor({
            FirstName: `Riley${suffix}`, LastName: LAST_NAME, Gender: 2, Classification: 1, Family: -1, FamilyRole: 1,
            Email: `riley.dup${suffix}@example.test`,
        }).then((duplicateId) => {
            ids.duplicate = duplicateId;
            return cy.makePrivateAdminAPICall("GET", `/api/person/${duplicateId}`, null, 200);
        }).then(({ body }) => {
            familyId = Number(body.FamId);
            return createPersonInEditor({
                FirstName: `Riley${suffix}`, LastName: LAST_NAME, Gender: 2, Classification: 1, Family: familyId, FamilyRole: 4,
                Email: `riley.keep${suffix}@example.test`,
            });
        }).then((winnerId) => {
            ids.winner = winnerId;
            cy.makePrivateAdminAPICall("POST", `/api/person/${ids.duplicate}/note`, { text: `Prayer request ${suffix}` }, 201);
        });
    });

    after(() => {
        cy.cleanupFamilies([familyId]);
    });

    it("picks the values to keep, confirms what moves, and lands on one combined record", () => {
        cy.setupAdminSession();
        cy.visit(`/people/view/${ids.winner}`);
        cy.get("#person-actions-dropdown").click();
        cy.get("#mergeDuplicatePerson").should("have.attr", "href").and("contain", `/admin/people/merge?winner=${ids.winner}`);

        cy.visit(`/admin/people/merge?winner=${ids.winner}&duplicate=${ids.duplicate}`);
        cy.get("#merge-summary-duplicate").should("contain", `riley.dup${suffix}@example.test`);
        cy.get("#merge-moves").should("contain", "Notes");

        cy.get('tr[data-pick-key="person:Email"] input[value="duplicate"]').check();

        cy.get("#merge-no-head").should("be.visible").and("contain", LAST_NAME);
        cy.get('tr[data-pick-key="familyRole"] input[value="duplicate"]').check();
        cy.get("#merge-no-head").should("not.be.visible");

        cy.get("#merge-confirm").click();
        cy.get(".bootbox .modal-title").should("have.text", "Merge Records");
        cy.get(".bootbox .btn-danger").click();

        cy.location("pathname").should("match", new RegExp(`/people/view/${ids.winner}$`));
        cy.reload();
        cy.contains(`riley.dup${suffix}@example.test`);
        cy.contains(`Prayer request ${suffix}`);
        cy.contains(`(#${ids.duplicate})`).should("contain", "merged the duplicate record");

        cy.request({ url: `/api/person/${ids.duplicate}`, failOnStatusCode: false }).its("status").should("equal", 404);
        cy.request(`/api/person/${ids.winner}`).its("body.FmrId").then((role) => expect(Number(role), "picked family role").to.equal(1));
    });
});
