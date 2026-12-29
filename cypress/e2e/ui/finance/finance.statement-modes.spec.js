/// <reference types="cypress" />

import { pdfPages } from "../../../support/pdf-text";

// The address prints in the envelope window, below the letterhead and above the title.
const BELOW_LETTERHEAD = 792 - (64 * 72) / 25.4;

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
    let savedHideAddress;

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
            .then((response) => pdfPages(response.body))
            .then((pages) =>
                pages.reduce((letters, items) => {
                    const lines = items.filter(({ text }) => text !== undefined);
                    const title = lines.findIndex(({ text }) => text === "Giving Statement");
                    if (title === -1) {
                        return letters.length ? [...letters.slice(0, -1), `${letters.at(-1)} ${lines.map(({ text }) => text).join(" ")}`] : letters;
                    }
                    const address = lines.slice(0, title).filter(({ y }) => y < BELOW_LETTERHEAD);
                    return [...letters, [...address, ...lines.slice(title + 2)].map(({ text }) => text).join(" ")];
                }, []),
            );

    const letterTo = (letters, salutation) => {
        const found = letters.filter((letter) => letter.startsWith(`${salutation} `));
        expect(found, `letters to ${salutation}`).to.have.length(1);
        return found[0];
    };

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
        cy.getSystemConfig("bHidePersonAddress").then((value) => {
            savedHideAddress = value;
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
        cy.restoreSystemConfig("bHidePersonAddress", savedHideAddress);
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

    it("counts statements, not families, on Year-End Giving and the preview in each mode", () => {
        const counts = { household: "1", individual: "2", both: "2" };
        Object.entries(counts).forEach(([mode, count]) => {
            cy.setSystemConfig("sGivingStatementMode", mode);
            cy.visit(`/finance/reports/year-end?year=${year}`);
            cy.get("#yearStatements").should("have.text", count).siblings(".text-secondary").should("have.text", "Giving Statements");
            cy.get("#yearChecklist").should("contain", "1 gifts have no giver");
            cy.visit(`/finance/reports/giving-statements?preview=1&DateStart=${year}-01-01&DateEnd=${year}-12-31&datetype=Payment`);
            cy.get("#previewStatements").should("have.text", count).siblings(".text-secondary").should("have.text", "Giving Statements");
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

    it("prints each recipient's own gifts and total in each mode, with Given by on a household letter", () => {
        cy.setSystemConfig("sGivingStatementMode", "household");
        printed().then((letters) => {
            const diaz = letterTo(letters, "Diaz");
            expect(diaz).to.include("GIVEN BY");
            expect(diaz).to.include("#7101 Household $ 100.00");
            expect(diaz).to.include("#7102 Rhonda Diaz $ 40.00");
            expect(diaz).to.include("#7103 Natalie Diaz $ 25.00");
            expect(diaz).to.include("Total contributions $ 165.00");
            expect(letters.join(" ")).to.not.include("#7104");
        });

        cy.setSystemConfig("sGivingStatementMode", "individual");
        printed().then((letters) => {
            const natalie = letterTo(letters, "Natalie Diaz");
            expect(natalie).to.not.include("GIVEN BY");
            expect(natalie).to.include("#7101");
            expect(natalie).to.include("#7103");
            expect(natalie).to.not.include("#7102");
            expect(natalie).to.include("Total contributions $ 125.00");
            const rhonda = letterTo(letters, "Rhonda Diaz");
            expect(rhonda).to.include("#7102");
            expect(rhonda).to.not.include("#7101");
            expect(rhonda).to.include("Total contributions $ 40.00");
            expect(letters.filter((letter) => letter.startsWith("Diaz "))).to.have.length(0);
        });

        cy.setSystemConfig("sGivingStatementMode", "both");
        printed().then((letters) => {
            const diaz = letterTo(letters, "Diaz");
            expect(diaz).to.include("#7101 Household $ 100.00");
            expect(diaz).to.include("#7103 Natalie Diaz $ 25.00");
            expect(diaz).to.not.include("#7102");
            expect(diaz).to.include("Total contributions $ 125.00");
            const rhonda = letterTo(letters, "Rhonda Diaz");
            expect(rhonda).to.include("#7102");
            expect(rhonda).to.include("Total contributions $ 40.00");
            expect(letters.filter((letter) => letter.startsWith("Natalie Diaz "))).to.have.length(0);
        });
    });

    it("sends no letter to a deceased member: their gifts go where the family's gifts go", () => {
        cy.visit("/people/person/new");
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
                cy.visit(`/people/person/${personId}/edit`);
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

    it("addresses a deceased giver's statement to them by name, with no address, when they have no family", () => {
        const lastName = `Late${Date.now()}`;
        cy.visit("/people/person/new");
        cy.get("#FirstName").type("Solo");
        cy.get("#LastName").type(lastName);
        cy.get("button[name='PersonSubmit']").click();
        cy.location("pathname")
            .should("match", /\/people\/view\/\d+/)
            .then((pathname) => {
                const personId = Number(pathname.split("/").pop());
                createdPeople.push(personId);
                cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", gift(35, { FamilyID: null, PersonID: personId }, 7106), 200).then(
                    ({ body: created }) => {
                        createdKeys.push(created.groupKey);
                    },
                );
                cy.visit(`/people/person/${personId}/edit`);
                cy.get("#IsDeceased").check();
                cy.get("button[name='PersonSubmit']").click();
                cy.location("pathname").should("include", `/people/view/${personId}`);

                cy.setSystemConfig("sGivingStatementMode", "household");
                printed().then((letters) => {
                    const named = letterTo(letters, `Solo ${lastName}`);
                    expect(named).to.match(new RegExp(`^Solo ${lastName} This letter shows`));
                    expect(named).to.include("#7106");
                    expect(named).to.include("Total contributions $ 35.00");
                    expect(letters.filter((letter) => letter.startsWith(`Solo ${lastName}`))).to.have.length(1);
                });
            });
    });

    it("leaves a deceased giver's saved address off their letter and CSV row when they have no family", () => {
        const stamp = Date.now();
        const giver = { name: `Vera Gone${stamp}`, last: `Gone${stamp}`, address: "48 Birch Rd", city: "Ogdenville" };
        cy.setSystemConfig("bHidePersonAddress", "0");
        cy.visit("/people/person/new");
        cy.get("#FirstName").type("Vera");
        cy.get("#LastName").type(giver.last);
        cy.get("#Address1").type(giver.address);
        cy.get("#City").clear().type(giver.city);
        cy.get("button[name='PersonSubmit']").click();
        cy.location("pathname")
            .should("match", /\/people\/view\/\d+/)
            .then((pathname) => {
                const personId = Number(pathname.split("/").pop());
                createdPeople.push(personId);
                cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", gift(45, { FamilyID: null, PersonID: personId }, 7109), 200).then(
                    ({ body: created }) => {
                        createdKeys.push(created.groupKey);
                    },
                );
                cy.visit(`/people/person/${personId}/edit`);
                cy.get("#IsDeceased").check();
                cy.get("button[name='PersonSubmit']").click();
                cy.location("pathname").should("include", `/people/view/${personId}`);
                // The address must still be saved, or leaving it off would prove nothing.
                cy.visit(`/people/person/${personId}/edit`);
                cy.get("#Address1").should("have.value", giver.address);
                cy.get("#City").should("have.value", giver.city);

                cy.setSystemConfig("sGivingStatementMode", "individual");
                printed().then((letters) => {
                    const letter = letterTo(letters, giver.name);
                    expect(letter).to.match(new RegExp(`^${giver.name} This letter shows`));
                    expect(letter).to.include("#7109");
                    expect(letter).to.include("Total contributions $ 45.00");
                    expect(letters.join(" ")).to.not.include(giver.address);
                    expect(letters.join(" ")).to.not.include(giver.city);
                });
                cy.request(`/finance/reports/giving-statements/download?DateStart=${year}-01-01&DateEnd=${year}-12-31&datetype=Payment&output=csv`)
                    .its("body")
                    .then((body) => {
                        const rows = parseCsv(body).filter((row) => row.plg_CheckNo === "7109");
                        expect(rows).to.have.length(1);
                        expect(rows[0]).to.include({
                            fam_ID: "",
                            fam_Name: giver.name,
                            fam_Address1: "",
                            fam_Address2: "",
                            fam_City: "",
                            fam_State: "",
                            fam_Zip: "",
                            fam_Country: "",
                        });
                        expect(Number(rows[0].plg_amount)).to.equal(45);
                    });
            });
    });

    it("puts each CSV row's name and address from its letter, for a person with and without a family", () => {
        const stamp = Date.now();
        const member = { first: "Ada", last: `Own${stamp}`, address: "77 Elm St", city: "Springfield" };
        const loner = { first: "Max", last: `Solo${stamp}`, address: "12 Oak Ave", city: "Shelbyville" };
        const createWithAddress = (person) => {
            cy.visit("/people/person/new");
            cy.get("#FirstName").type(person.first);
            cy.get("#LastName").type(person.last);
            cy.get("#Address1").type(person.address);
            cy.get("#City").clear().type(person.city);
            cy.get("button[name='PersonSubmit']").click();
            return cy
                .location("pathname")
                .should("match", /\/people\/view\/\d+/)
                .then((pathname) => {
                    person.id = Number(pathname.split("/").pop());
                    createdPeople.push(person.id);
                });
        };

        cy.setSystemConfig("bHidePersonAddress", "0");
        createWithAddress(member).then(() => {
            cy.visit(`/people/person/${member.id}/edit`);
            cy.get("#familyId").select("9", { force: true });
            cy.get("button[name='PersonSubmit']").click();
            cy.location("pathname").should("include", `/people/view/${member.id}`);
            cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", gift(60, { PersonID: member.id }, 7107), 200).then(({ body: created }) => {
                createdKeys.push(created.groupKey);
            });
        });
        createWithAddress(loner).then(() => {
            cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", gift(70, { FamilyID: null, PersonID: loner.id }, 7108), 200).then(
                ({ body: created }) => {
                    createdKeys.push(created.groupKey);
                },
            );
        });

        cy.setSystemConfig("sGivingStatementMode", "individual");
        cy.request(`/finance/reports/giving-statements/download?DateStart=${year}-01-01&DateEnd=${year}-12-31&datetype=Payment&output=csv`)
            .its("body")
            .then((body) => {
                const rows = parseCsv(body);
                const rowFor = (check) => rows.find((row) => row.plg_CheckNo === String(check));
                expect(rowFor(7107)).to.include({
                    fam_ID: "9",
                    fam_Name: `${member.first} ${member.last}`,
                    fam_Address1: member.address,
                    fam_City: member.city,
                });
                expect(rowFor(7108)).to.include({
                    fam_ID: "",
                    fam_Name: `${loner.first} ${loner.last}`,
                    fam_Address1: loner.address,
                    fam_City: loner.city,
                });
                expect(rowFor(7103)).to.include({ fam_Name: "Natalie Diaz", fam_Address1: "1158 Harrison Ct", fam_City: "Hialeah" });
            });
        printed().then((letters) => {
            expect(letterTo(letters, `${member.first} ${member.last}`)).to.include(`${member.address} ${member.city}`);
            expect(letterTo(letters, `${loner.first} ${loner.last}`)).to.include(`${loner.address} ${loner.city}`);
            expect(letterTo(letters, "Natalie Diaz")).to.include("1158 Harrison Ct Hialeah");
        });
    });
});
