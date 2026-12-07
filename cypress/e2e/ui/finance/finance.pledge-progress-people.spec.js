/// <reference types="cypress" />

import { basePath } from "../../../support/urls";

// Seed: Rhonda Diaz (44) is in the Diaz family (9).
describe("Treasurer follows who in a household pledged and gave", () => {
    const createdKeys = [];
    const createdPeople = [];
    const memberLine = "Rhonda Diaz: $ 120.00 pledged, $ 40.00 given";
    let today;
    let fyId;
    let pledgeKey;

    const record = (body) =>
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", body, 200).then(({ body: created }) => {
            createdKeys.push(created.groupKey);
            return created.groupKey;
        });
    const split = (amount) => JSON.stringify([{ FundID: "2", Amount: amount, NonDeductible: 0, Comment: "" }]);
    const personLines = (row) =>
        cy
            .wrap(row)
            .find('[data-cy="person-lines"]')
            .invoke("text")
            .then((text) => text.replace(/\s+/g, " "));

    before(() => {
        cy.getSystemConfig("sTimeZone").then((timeZone) => {
            today = new Intl.DateTimeFormat("en-CA", { timeZone: timeZone || "America/Detroit" }).format(new Date());
            cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${today}`, null, 200).then(({ body }) => {
                fyId = body.fyId;
                record({ type: "Pledge", iMethod: "CASH", PersonID: 44, Date: today, FYID: fyId, schedule: "Once", FundSplit: split(120) }).then(
                    (key) => {
                        pledgeKey = key;
                    },
                );
                record({ type: "Payment", iMethod: "CASH", PersonID: 44, Date: today, FYID: fyId, FundSplit: split(40) });
                record({ type: "Payment", iMethod: "CASH", FamilyID: 9, Date: today, FYID: fyId, FundSplit: split(15) });
            });
        });
    });

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
        cy.then(() => cy.cleanupPeople(createdPeople));
    });

    it("shows the member's line under the family on the Pledge Dashboard, the family summary and the fund's contributors", () => {
        cy.visit(`/finance/pledge/dashboard?fyid=${fyId}`);
        cy.get("#familyPledges tbody tr")
            .filter(':contains("New Building Fund")')
            .filter(':contains("Diaz")')
            .then((row) => personLines(row).should("contain", memberLine));

        cy.visit(`/finance/pledge/family-summary?fyid=${fyId}`);
        cy.contains('[data-cy="person-lines"] li', "Rhonda Diaz")
            .closest("tr")
            .should("contain", "New Building Fund")
            .then((row) => personLines(row).should("contain", memberLine));

        cy.visit(`/finance/fund/2/contributors?fyid=${fyId}`);
        cy.get("#fundContributors tbody tr")
            .filter(':contains("Diaz")')
            .then((row) => {
                personLines(row).should("contain", memberLine);
                cy.wrap(row)
                    .invoke("text")
                    .should((text) => expect(text.replace(/\s+/g, " ")).to.contain("$ 120.00 $ 55.00"));
            });
    });

    it("shows the member's pledge and what they have given toward it in their Giving History tab", () => {
        cy.visit("/people/view/44");
        cy.get("#nav-item-giving").click();
        cy.get('[data-cy="person-pledge"]')
            .should("have.length", 1)
            .and("contain", "New Building Fund")
            .invoke("text")
            .should((text) => expect(text.replace(/\s+/g, " ")).to.contain("$ 40.00 of $ 120.00 given"));
        cy.get('[data-cy="person-pledge"] a').click();
        cy.location("pathname").should("eq", `${basePath()}/finance/pledge/${encodeURIComponent(pledgeKey)}`);
        cy.get("#pledge-given-by").should("contain", "Rhonda Diaz");
    });

    it("keeps the pledge's change history on its detail page", () => {
        cy.makePrivateAdminAPICall(
            "PUT",
            `/api/payments/${encodeURIComponent(pledgeKey)}`,
            { type: "Pledge", iMethod: "CHECK", Date: today, FYID: fyId, schedule: "Once", FundSplit: split(150) },
            200,
        );
        cy.setupAdminSession();
        cy.visit(`/finance/pledge/${encodeURIComponent(pledgeKey)}`);
        cy.get("#pledge-history .list-group-item").should("have.length", 2);
        cy.get("#pledge-history .list-group-item").first().should("contain", "Recorded");
        cy.get("#pledge-history .list-group-item")
            .last()
            .should("contain", "Edited")
            .invoke("text")
            .should((text) => {
                const flat = text.replace(/\s+/g, " ");
                expect(flat).to.contain("New Building Fund, Amount: $ 120.00 → $ 150.00");
                expect(flat).to.contain("New Building Fund, Method: Cash → Check");
            });
        cy.get("#pledge-given-by").should("contain", "Rhonda Diaz");
    });

    it("shows a member's gift under the family it was recorded to after they move", () => {
        const lastName = `Mover${Date.now()}`;
        cy.visit("/PersonEditor.php");
        cy.get("#FirstName").type("Pat");
        cy.get("#LastName").type(lastName);
        cy.get("#familyId").select("9", { force: true });
        cy.get("button[name='PersonSubmit']").click();
        cy.location("pathname")
            .should("match", /\/people\/view\/\d+/)
            .then((pathname) => {
                const personId = Number(pathname.split("/").pop());
                createdPeople.push(personId);
                record({ type: "Pledge", iMethod: "CASH", PersonID: personId, Date: today, FYID: fyId, schedule: "Once", FundSplit: split(120) });
                cy.setupAdminSession();
                cy.visit(`/PersonEditor.php?PersonID=${personId}`);
                cy.get("#familyId").select("2", { force: true });
                cy.get("button[name='PersonSubmit']").click();
                cy.location("pathname").should("include", `/people/view/${personId}`);
                record({ type: "Payment", iMethod: "CASH", PersonID: personId, Date: today, FYID: fyId, FundSplit: split(25) });

                cy.setupAdminSession();
                cy.visit(`/finance/pledge/family-summary?fyid=${fyId}`);
                cy.contains('[data-cy="person-lines"] li', `Pat ${lastName}: $ 120.00 pledged, $ 0.00 given`)
                    .closest("tr")
                    .should("contain", "Diaz");
                cy.contains('[data-cy="person-lines"] li', `Pat ${lastName}: $ 0.00 pledged, $ 25.00 given`)
                    .closest("tr")
                    .should("contain", "Hart");
            });
    });

    it("marks a deceased member on their family's line and on their pledge", () => {
        cy.visit("/PersonEditor.php");
        cy.get("#FirstName").type("Late");
        cy.get("#LastName").type(`Diaz${Date.now()}`);
        cy.get("#familyId").select("9", { force: true });
        cy.get("button[name='PersonSubmit']").click();
        cy.location("pathname")
            .should("match", /\/people\/view\/\d+/)
            .then((pathname) => {
                const personId = Number(pathname.split("/").pop());
                createdPeople.push(personId);
                record({ type: "Pledge", iMethod: "CASH", PersonID: personId, Date: today, FYID: fyId, schedule: "Once", FundSplit: split(30) }).then((key) => {
                    cy.setupAdminSession();
                    cy.visit(`/PersonEditor.php?PersonID=${personId}`);
                    cy.get("#IsDeceased").check();
                    cy.get("button[name='PersonSubmit']").click();
                    cy.location("pathname").should("include", `/people/view/${personId}`);

                    cy.visit(`/finance/pledge/family-summary?fyid=${fyId}`);
                    cy.contains('[data-cy="person-lines"] li', "Late Diaz").find('[data-cy="person-line-deceased"]').should("contain", "Deceased");
                    cy.contains('[data-cy="person-lines"] li', "Rhonda Diaz").find('[data-cy="person-line-deceased"]').should("not.exist");

                    cy.visit(`/finance/pledge/${encodeURIComponent(key)}`);
                    cy.get("#pledge-given-by").should("contain", "Late Diaz").find('[data-cy="pledge-given-by-deceased"]').should("contain", "Deceased");
                });
            });
    });
});
