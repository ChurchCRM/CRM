/// <reference types="cypress" />

import { clearPersonHistory } from "../../support/person-deletion-fixtures";
import { stripBasePath } from "../../support/urls";

describe("An administrator sees what else removing an import batch deletes", () => {
    let lastName;
    let userName;
    let fileName;
    let personId;
    let familyId;
    let staleReviewUrl;

    const openReview = () => {
        cy.visit("/admin/import/batches");
        cy.contains("#importBatches tbody th", fileName).closest("tr").contains("Check Import").click();
        cy.location("pathname").should("match", /\/admin\/import\/batches\/\d+$/);
    };

    beforeEach(() => {
        const stamp = Date.now();
        lastName = `WarnBatch${stamp}`;
        userName = `wb${stamp}`;
        fileName = `warn-batch-${stamp}.csv`;
        personId = undefined;
        familyId = undefined;
    });

    afterEach(() => {
        // A failed attempt can stop before the imported IDs have been captured.
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${lastName}`, null, 200).then(({ body }) => {
            const familyIds = new Set(familyId ? [familyId] : []);
            const personIds = body.map(({ objid }) => objid);
            cy.wrap(personIds).each((id) => {
                cy.makePrivateAdminAPICall("GET", `/api/person/${id}`, null, 200).then(({ body: person }) => {
                    if (person.FamId > 0) {
                        familyIds.add(person.FamId);
                    }
                });
            }).then(() => {
                cy.cleanupPeople(personIds);
                cy.cleanupFamilies([...familyIds]);
            });
        });
    });

    it("warns about a login, custom field values, and a later property before it deletes them", () => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
        cy.visit("/admin/import/people");
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });
        cy.get("#csvFile").selectFile({
            contents: Cypress.Buffer.from(`FirstName,LastName,FamilyID\nImported,${lastName},1\n`),
            fileName,
            mimeType: "text/csv",
        }, { force: true });
        cy.get("#csv-import-form").submit();
        cy.get("#mapping-card").should("be.visible");
        cy.get("#execute-import").should("be.visible").and("not.be.disabled").click();
        cy.get("#summary-imported").should("have.text", "1");

        cy.request(`/api/persons/search/${lastName}`).then(({ body }) => {
            expect(body).to.have.length(1);
            personId = body[0].objid;
            return cy.request(`/api/person/${personId}`);
        }).then(({ body }) => {
            familyId = body.FamId;
            expect(familyId).to.be.greaterThan(0);

            openReview();
            cy.get("#importBatchExtraDeletions").should("not.exist");
            cy.get('#importBatchCounts tr[data-kind="people"] [data-count="landed"]').should("have.text", "1");

            cy.location("pathname").then((pathname) => {
                const batchId = Number(pathname.match(/(\d+)$/)[1]);
                cy.get('input[name="confirmation"]').invoke("val").then((confirmation) => {
                    cy.get('input[name="csrf_token"]').invoke("val").then((csrf) => {
                        cy.request({
                            method: "POST",
                            url: "/admin/system/users/new",
                            form: true,
                            followRedirect: false,
                            body: {
                                csrf_token: csrf,
                                PersonID: personId,
                                UserName: userName,
                                accessMode: "custom",
                            },
                        }).its("status").should("eq", 302);

                        cy.request({
                            method: "POST",
                            url: `/admin/import/batches/${batchId}`,
                            form: true,
                            followRedirect: false,
                            body: {
                                csrf_token: csrf,
                                confirmation,
                            },
                        }).then((response) => {
                            expect(response.status).to.eq(303);
                            expect(response.headers.location).to.include(`/admin/import/batches/${batchId}`);
                            staleReviewUrl = stripBasePath(response.headers.location);
                        });
                    });
                });
            });

            cy.then(() => {
                cy.visit(staleReviewUrl);
            });
            cy.contains('[role="alert"]', "The records in this import batch changed.").should("be.visible");
            cy.get("#importBatchExtraDeletions").should("be.visible");
            cy.get(`#importBatchExtraDeletions [data-username="${userName}"]`).should("be.visible");
            cy.get('#importBatchExtraDeletions [data-kind="custom_values"]').should("not.exist");
            cy.get('#importBatchExtraDeletions [data-kind="later_properties"]').should("not.exist");
            cy.request(`/api/person/${personId}`).its("status").should("eq", 200);

            cy.request("POST", `/api/people/properties/person/${personId}/1`, { value: "Uses a cane" })
                .its("status").should("eq", 200);

            cy.visit(`/people/person/${personId}/edit`);
            cy.get("textarea#c3").type("Seminary");
            cy.get('button[name="PersonSubmit"]').click();
            cy.get("#person-profile-header").should("be.visible");

            cy.visit(`/people/family/${familyId}/edit`);
            cy.get("input#c8").type("1998");
            cy.get('button[name="FamilySubmit"]').click();
            cy.get("#family-profile-header").should("be.visible");

            openReview();
            cy.get(`#importBatchExtraDeletions [data-username="${userName}"]`).should("be.visible");
            cy.get('#importBatchExtraDeletions [data-kind="custom_values"]').should("have.text", "2");
            cy.get('#importBatchExtraDeletions [data-kind="later_properties"]').should("have.text", "1");
            cy.get('#importBatchCounts tr[data-kind="properties"]').should("not.exist");

            // A new login writes an account note, and the new-account email writes a log row. Both block removal.
            cy.then(() => clearPersonHistory([personId], [familyId]));
            cy.contains("button", "Remove Import Batch").click();
            cy.get(".bootbox-confirm").should("contain", "Login Accounts: 1").and("contain", "Custom Field Values: 2").and("contain", "Property Assignments: 1");
            cy.get(".bootbox-confirm .bootbox-accept").click();
            cy.location("pathname", { timeout: 60000 }).should("match", /\/admin\/import\/batches$/);
            cy.contains('[role="alert"]', "Import batch removed.").should("be.visible");
            cy.contains("#importBatches tbody th", fileName).should("not.exist");
            cy.request({ url: `/api/person/${personId}`, failOnStatusCode: false }).its("status").should("eq", 404);
            cy.request({ url: `/api/family/${familyId}`, failOnStatusCode: false }).its("status").should("eq", 404);
        });
    });
});
