/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";

// Seed: in the Diaz family (9) Natalie (43) is head of household and Rhonda (44) is spouse.
// Nothing is recorded in 2016.
const parseCsv = (text) => {
    const rows = [];
    let row = [];
    let field = "";
    let quoted = false;
    for (let i = 0; i < text.length; i++) {
        const c = text[i];
        if (quoted) {
            if (c === '"' && text[i + 1] === '"') {
                field += '"';
                i++;
            } else if (c === '"') {
                quoted = false;
            } else {
                field += c;
            }
        } else if (c === '"') {
            quoted = true;
        } else if (c === ",") {
            row.push(field);
            field = "";
        } else if (c === "\n" || c === "\r") {
            if (c === "\r" && text[i + 1] === "\n") i++;
            row.push(field);
            rows.push(row);
            row = [];
            field = "";
        } else {
            field += c;
        }
    }
    if (field !== "" || row.length) {
        row.push(field);
        rows.push(row);
    }
    const [header, ...data] = rows.filter((r) => r.some((cell) => cell !== ""));
    const names = header.map((name) => name.replace(/^﻿/, ""));
    return data.map((cells) => Object.fromEntries(names.map((name, i) => [name, cells[i]])));
};

describe("Treasurer chooses who gets a giving statement", () => {
    const year = 2016;
    const createdKeys = [];
    const createdPeople = [];
    let savedMode;

    const gift = (amount, giver, check) => ({
        type: "Payment",
        iMethod: "CHECK",
        iCheckNo: String(check),
        Date: `${year}-05-01`,
        FundSplit: JSON.stringify([{ FundID: "1", Amount: amount, NonDeductible: 0, Comment: "" }]),
        ...giver,
    });

    const printed = () =>
        cy
            .request({
                url: `/finance/reports/giving-statements/download?DateStart=${year}-01-01&DateEnd=${year}-12-31&datetype=Payment`,
                encoding: "binary",
            })
            .then((response) => pdfText(response.body))
            .then((lines) => lines.join(" "));

    const statements = () =>
        cy
            .request(`/finance/reports/giving-statements/download?DateStart=${year}-01-01&DateEnd=${year}-12-31&datetype=Payment&output=csv`)
            .then((response) => {
                const byStatement = {};
                parseCsv(response.body).forEach((row) => {
                    byStatement[row.statement] ??= { gifts: 0, total: 0 };
                    byStatement[row.statement].gifts += 1;
                    byStatement[row.statement].total += Number(row.plg_amount);
                });
                return byStatement;
            });

    before(() => {
        cy.getSystemConfig("sGivingStatementMode").then((value) => {
            savedMode = value;
        });
        [
            gift(100, { FamilyID: 9 }, 7101),
            gift(40, { PersonID: 44 }, 7102),
            gift(25, { PersonID: 43 }, 7103),
            gift(500, { FamilyID: null }, 7104),
        ].forEach((body) =>
            cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", body, 200).then(({ body: created }) => {
                createdKeys.push(created.groupKey);
            }),
        );
    });

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        cy.restoreSystemConfig("sGivingStatementMode", savedMode);
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
        cy.then(() => cy.cleanupPeople(createdPeople));
    });

    it("puts every gift on exactly one statement in each mode; the export lists the anonymous gift on none", () => {
        cy.setSystemConfig("sGivingStatementMode", "household");
        statements().should("deep.equal", { Diaz: { gifts: 3, total: 165 }, "": { gifts: 1, total: 500 } });

        cy.setSystemConfig("sGivingStatementMode", "individual");
        statements().should("deep.equal", {
            "Natalie Diaz": { gifts: 2, total: 125 },
            "Rhonda Diaz": { gifts: 1, total: 40 },
            "": { gifts: 1, total: 500 },
        });

        cy.setSystemConfig("sGivingStatementMode", "both");
        statements().should("deep.equal", {
            Diaz: { gifts: 2, total: 125 },
            "Rhonda Diaz": { gifts: 1, total: 40 },
            "": { gifts: 1, total: 500 },
        });
    });

    it("shows Given by on a household statement and offers the mode on Statement Settings", () => {
        cy.setSystemConfig("sGivingStatementMode", "household");
        cy.request(`/finance/reports/giving-statements/download?DateStart=${year}-01-01&DateEnd=${year}-12-31&datetype=Payment&output=csv`)
            .its("body")
            .then((body) => {
                const givers = parseCsv(body).map((row) => row.given_by).sort();
                expect(givers).to.deep.equal(["", "", "Natalie Diaz", "Rhonda Diaz"]);
            });

        cy.visit("/finance/statements/settings");
        cy.get("[name='sGivingStatementMode']").should("exist");
    });

    it("prints each mode's letters, with Given by on a household letter", () => {
        cy.setSystemConfig("sGivingStatementMode", "household");
        printed().then((text) => {
            expect(text).to.include("GIVEN BY");
            expect(text).to.include("Natalie Diaz");
            expect(text).to.include("Rhonda Diaz");
            expect(text).to.include("165.00");
            expect(text).to.not.include("500.00");
        });

        cy.setSystemConfig("sGivingStatementMode", "individual");
        printed().then((text) => {
            expect(text).to.not.include("GIVEN BY");
            expect(text).to.include("Natalie Diaz");
            expect(text).to.include("125.00");
            expect(text).to.include("Rhonda Diaz");
            expect(text).to.include("40.00");
            expect(text).to.not.include("165.00");
        });

        cy.setSystemConfig("sGivingStatementMode", "both");
        printed().then((text) => {
            expect(text).to.include("GIVEN BY");
            expect(text).to.include("125.00");
            expect(text).to.include("Rhonda Diaz");
            expect(text).to.include("40.00");
            expect(text).to.not.include("165.00");
        });
    });

    it("sends no letter to a deceased member: their gifts go where the family's gifts go", () => {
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
                cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", gift(30, { PersonID: personId }, 7105), 200).then(({ body: created }) => {
                    createdKeys.push(created.groupKey);
                });
                cy.visit(`/PersonEditor.php?PersonID=${personId}`);
                cy.get("#IsDeceased").check();
                cy.get("button[name='PersonSubmit']").click();
                cy.location("pathname").should("include", `/people/view/${personId}`);

                cy.setSystemConfig("sGivingStatementMode", "individual");
                statements().should("deep.equal", {
                    "Natalie Diaz": { gifts: 3, total: 155 },
                    "Rhonda Diaz": { gifts: 1, total: 40 },
                    "": { gifts: 1, total: 500 },
                });

                cy.setSystemConfig("sGivingStatementMode", "both");
                statements().should("deep.equal", {
                    Diaz: { gifts: 3, total: 155 },
                    "Rhonda Diaz": { gifts: 1, total: 40 },
                    "": { gifts: 1, total: 500 },
                });
            });
    });
});
