/// <reference types="cypress" />

import { createPersonInEditor } from "../../support/person-editor";
import { setLegacySwitches } from "../../support/user-access";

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

describe("Administrator merges a duplicate who recorded finance changes (#13993)", () => {
    const suffix = `${Date.now()}`.slice(-6);
    const PASSWORD = `Ledger!Maple-${suffix}`;
    const FINANCE_ROW = "Finance changes recorded by the duplicate";
    const ids = {};
    let familyId;
    let groupKey;

    before(() => {
        createPersonInEditor({
            FirstName: `Quinn${suffix}`, LastName: LAST_NAME, Gender: 1, Classification: 1, Family: -1, FamilyRole: 1,
        }).then((duplicateId) => {
            ids.duplicate = duplicateId;
            return cy.makePrivateAdminAPICall("GET", `/api/person/${duplicateId}`, null, 200);
        }).then(({ body }) => {
            familyId = Number(body.FamId);
            return createPersonInEditor({
                FirstName: `Quinn${suffix}`, LastName: LAST_NAME, Gender: 1, Classification: 1, Family: familyId, FamilyRole: 4,
            });
        }).then((winnerId) => {
            ids.winner = winnerId;
        });

        // The duplicate gets a Finance login and records a payment with its own API key.
        cy.setupAdminSession({ forceLogin: true });
        cy.then(() => cy.visit(`admin/system/users/new?personId=${ids.duplicate}`));
        cy.get("#SaveButton").click();
        cy.url().should("include", "admin/system/users").and("not.include", "/new");
        cy.then(() => setLegacySwitches(ids.duplicate, { finance: true }));
        cy.then(() => cy.visit(`admin/system/user/${ids.duplicate}/changePassword`));
        cy.get("#NewPassword1").type(PASSWORD);
        cy.get("#NewPassword2").type(PASSWORD);
        cy.get("#NewPassword1").closest("form").submit();
        cy.contains("Password Change Successful");
        cy.then(() => cy.makePrivateAdminAPICall("POST", `/api/user/${ids.duplicate}/apikey/regen`, null, 200))
            .its("body.apiKey")
            .then((apiKey) => cy.makePrivateAPICall(apiKey, "POST", "/api/payments/pledges", {
                type: "Payment", iMethod: "CASH", Date: "2024-03-10", FamilyID: String(familyId), FYID: 29,
                FundSplit: JSON.stringify([{ FundID: "1", Amount: 12, NonDeductible: 0, Comment: "" }]),
            }, 200))
            .then(({ body }) => {
                groupKey = body.groupKey;
            });
    });

    after(() => {
        if (groupKey) {
            cy.makePrivateAdminAPICall("DELETE", `/api/payments/${groupKey}`, null, [200, 404]);
        }
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${ids.winner}/`, null, [200, 404]);
        cy.makePrivateAdminAPICall("DELETE", `/admin/api/user/${ids.duplicate}/`, null, [200, 404]);
        cy.cleanupFamilies([familyId]);
        cy.then(() => Cypress.session.clearAllSavedSessions());
    });

    it("shows the count in the preview and leaves it out of the timeline note", () => {
        cy.setupAdminSession({ forceLogin: true });
        cy.visit(`/admin/people/merge?winner=${ids.winner}&duplicate=${ids.duplicate}`);
        cy.get(`#merge-moves [data-move-kind="${FINANCE_ROW}"]`).should("contain", FINANCE_ROW).find(".badge").should("have.text", "1");
        cy.get('tr[data-pick-key="familyRole"] input[value="duplicate"]').check();

        cy.get("#merge-confirm").click();
        cy.get(".bootbox .btn-danger").click();

        cy.location("pathname").should("match", new RegExp(`/people/view/${ids.winner}$`));
        cy.reload();
        cy.contains(`(#${ids.duplicate})`).should("contain", "merged the duplicate record").and("not.contain", "Finance changes");
        cy.contains("Finance changes").should("not.exist");
    });
});
