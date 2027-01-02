/// <reference types="cypress" />

import { basePath } from "../../../support/urls";

// Seed: Natalie (43) and Rhonda (44) Diaz are in family 9. Nothing else is recorded in 2016.
describe("Treasurer reviews giving by person for a fund", () => {
    const createdKeys = [];
    const createdPeople = [];
    const date = "2016-06-05";
    let fyId;

    const record = (body) =>
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", body, 200).then(({ body: created }) => createdKeys.push(created.groupKey));
    const entry = (type, amount, credit, fund = "2") => ({
        type,
        iMethod: "CASH",
        Date: date,
        FYID: fyId,
        schedule: "Once",
        FundSplit: JSON.stringify([{ FundID: fund, Amount: amount, NonDeductible: 0, Comment: "" }]),
        ...credit,
    });
    const shown = () =>
        cy.get("#givingByPerson tbody tr").then((rows) =>
            [...rows].map((row) => ({
                person: Number(row.dataset.personId),
                fund: Number(row.dataset.fundId),
                given: Number(row.querySelector('[data-field="given"]').innerText.replace(/[^0-9.]/g, "")),
                remaining: row.querySelector('[data-field="remaining"]').innerText.replace(/\s+/g, " ").trim(),
            })),
        );

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then(({ body }) => {
            fyId = body.fyId;
            record(entry("Pledge", 120, { PersonID: 44 }));
            record(entry("Payment", 40, { PersonID: 44 }));
            record(entry("Payment", 75, { PersonID: 43 }));
            record(entry("Payment", 10, { PersonID: 43 }, "3"));
            record(entry("Payment", 500, { FamilyID: 9 }));
        });
    });

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
        cy.then(() => cy.cleanupPeople(createdPeople));
    });

    it("lists each person's pledged and given for a fund, top givers first, and leaves out gifts to the family", () => {
        cy.visit("/finance/reports");
        cy.get("#financeReports").contains("a", "Giving by Person").click();
        cy.location("pathname").should("eq", `${basePath()}/finance/reports/giving-by-person`);

        cy.get("#fyid").select(String(fyId));
        cy.get("#fund").select("New Building Fund");
        cy.get("#showGivingByPerson").click();
        shown().then((rows) => {
            expect(rows.map(({ person, fund, given }) => ({ person, fund, given }))).to.deep.equal([
                { person: 43, fund: 2, given: 75 },
                { person: 44, fund: 2, given: 40 },
            ]);
            expect(rows[0].remaining).to.equal("No pledge");
            expect(rows[1].remaining).to.match(/80\.00 33%$/);
        });

        cy.get("#fund").select("All Funds");
        cy.get("#showGivingByPerson").click();
        shown().its("length").should("eq", 3);

        cy.downloadExport(`/finance/reports/giving-by-person/download?fyid=${fyId}`).then((response) => {
            expect(response.headers["content-type"]).to.include("text/csv");
            expect(response.headers["cache-control"]).to.include("no-store");
            expect(response.headers["content-disposition"]).to.eq(`attachment; filename="GivingByPerson-${fyId}.csv"`);
            expect(response.body).to.contain("Rhonda Diaz").and.contain("Natalie Diaz").and.contain("120.00").and.not.contain("500");
        });
    });

    it("marks a deceased giver on the report and in the download, and keeps their gifts", () => {
        const lastName = `Late${Date.now()}`;
        cy.visit("/people/person/new");
        cy.get("#FirstName").type("Lee");
        cy.get("#LastName").type(lastName);
        cy.get("#familyId").select("9", { force: true });
        cy.get("button[name='PersonSubmit']").click();
        cy.location("pathname")
            .should("match", /\/people\/view\/\d+/)
            .then((pathname) => {
                const personId = Number(pathname.split("/").pop());
                createdPeople.push(personId);
                record(entry("Payment", 25, { PersonID: personId }));
                cy.setupAdminSession();
                cy.visit(`/people/person/${personId}/edit`);
                cy.get("#IsDeceased").check();
                cy.get("button[name='PersonSubmit']").click();
                cy.location("pathname").should("include", `/people/view/${personId}`);

                cy.visit(`/finance/reports/giving-by-person?fyid=${fyId}&fund=2`);
                cy.get(`#givingByPerson tbody tr[data-person-id="${personId}"]`)
                    .should("contain", "25.00")
                    .find('[data-cy="giving-by-person-deceased"]')
                    .should("contain", "Deceased");
                cy.get('#givingByPerson tbody tr[data-person-id="44"] [data-cy="giving-by-person-deceased"]').should("not.exist");

                cy.downloadExport(`/finance/reports/giving-by-person/download?fyid=${fyId}&fund=2`).then((response) => {
                    const lines = response.body.split(/\r?\n/);
                    expect(lines[0]).to.contain("Deceased");
                    expect(lines.find((line) => line.includes(lastName))).to.match(/25\.00,.*Yes$/);
                    expect(lines.find((line) => line.includes("Rhonda Diaz"))).to.match(/,$/);
                });
            });
    });
});
