/// <reference types="cypress" />

import { pdfReadingText } from "../../../support/pdf-text";
import { savePersonEditor } from "../../../support/person-editor";
import { isCurrentYearInProgress } from "../../../support/statement-period";
import { absoluteUrl } from "../../../support/urls";

// Links are browser paths and already include the install root. Cypress
// concatenates a root-relative url onto baseUrl, so requesting one under
// /churchcrm asks for /churchcrm/churchcrm/portal/...
const download = (selector) =>
    cy.get(selector).then((link) => {
        const href = link.attr("href");
        const root = new URL(Cypress.config("baseUrl")).pathname.replace(/\/+$/, "");
        const path = root && href.startsWith(`${root}/`) ? href.slice(root.length) : href;
        return cy.request({ url: absoluteUrl(path), encoding: "binary" });
    });

const pdfLines = (selector) =>
    download(selector).then((response) => {
        expect(response.status).to.equal(200);
        expect(response.headers["content-type"]).to.contain("application/pdf");
        return pdfReadingText(response.body);
    });

const statementRequest = (year) => {
    cy.visit(`/portal/giving?year=${year}`);
    cy.get('[data-cy="household-statement"]').should("have.attr", "href").and("match", new RegExp(`/portal/giving/statement\\?year=${year}$`));
    return download('[data-cy="household-statement"]');
};

// The household name opens the address, printed in the envelope window under the letterhead.
const householdName = (lines) => lines[lines.indexOf("Instagram") + 1];

const statementAt = (year) =>
    cy.request({ url: absoluteUrl(`/portal/giving/statement?year=${year}`), encoding: "binary" }).then((response) => {
        expect(response.headers["content-type"]).to.contain("application/pdf");
        return pdfReadingText(response.body);
    });

const statementLines = (year) => {
    cy.visit(`/portal/giving?year=${year}`);
    return pdfLines('[data-cy="household-statement"]');
};

describe("Member chooses a contribution statement year", () => {
    let savedShowGiving;

    before(() => {
        cy.getSystemConfig("bPortalShowGiving").then((value) => {
            savedShowGiving = value;
        });
        cy.setSystemConfig("bPortalShowGiving", "0");
        cy.useChurchTimeZone();
    });

    after(() => {
        cy.restoreSystemConfig("bPortalShowGiving", savedShowGiving);
        cy.useHostTimeZone();
    });

    // Amanda Black, head of family 20: the household statement stays with a head whatever the tabs.
    beforeEach(() => {
        cy.signInAsMember(99);
    });

    it("lists family years and prints the household gifts for a year that has them", () => {
        cy.visit("/portal/giving");
        cy.get(".portal-tabs").should("not.exist");
        cy.get('[data-cy="giving-history"]').should("not.exist");
        cy.get("#history-year option").then((options) => {
            const years = [...options].map((option) => Number(option.value));
            expect(years[0]).to.equal(new Date().getFullYear());
            expect(years.at(-1)).to.equal(2014);
            expect(years).to.have.length(years[0] - 2014 + 1);
        });
        cy.get('#history-year option[value="2018"]').should("have.text", "2018");
        cy.get('#history-year option[value="2025"]').should("contain.text", "No contributions");
        cy.get('#history-year option:selected').should("have.value", String(new Date().getFullYear() - 1));

        statementLines(2018).then((lines) => {
            const name = lines.indexOf("Black");
            // mPDF may split one letterhead line across several text runs.
            const letterhead = lines.slice(lines.indexOf("Main St. Cathedral"), name).join("");
            expect(letterhead, "church letterhead").to.equal(
                [
                    "Main St. Cathedral",
                    "123 Main St Kansas City, MO 64106 United States",
                    "555 123 4234 · demo@churchcrm.io",
                    "Tax ID: 47-3829156",
                    "https://churchcrm.io · X · YouTube · Facebook · Instagram",
                ].join(""),
            );
            expect(lines.indexOf("Giving Statement"), "title below the address").to.be.above(name);
            const gifts = lines.indexOf("AMOUNT") + 1;
            expect(lines.slice(gifts, gifts + 20), "family 20 payments on 2018-03-04, each split payment once").to.deep.equal([
                "March 04 2018", "Split across 3 funds", "Check Payment #100", "$ 700.00",
                "General Fund", "$ 500.00", "New Building Fund", "$ 100.00", "Music Ministry", "$ 100.00",
                "March 04 2018", "Split across 3 funds", "Check Payment #5532", "$ 75.00",
                "General Fund", "$ 25.00", "New Building Fund", "$ 25.00", "Music Ministry", "$ 25.00",
            ]);
            const total = lines.indexOf("Total contributions", gifts);
            expect(lines.slice(total, total + 6), "statement totals").to.deep.equal([
                "Total contributions", "$ 775.00",
                "Goods and services", "$ 0.00",
                "Tax-deductible amount", "$ 775.00",
            ]);
        });

        statementLines(2025).then((lines) => {
            expect(lines[lines.indexOf("Giving Statement") + 3]).to.equal("No contributions were recorded for this period.");
        });
    });

    it("names the statement file with the year, the church and the family", () => {
        statementRequest(2018).then((response) => {
            expect(response.headers["content-disposition"]).to.match(/filename="[^"]+-GivingStatement-2018-Black\.pdf"/);
        });
    });

    it("prints a check number, the non-deductible amount and the adjusted totals, without the no-goods disclosure", () => {
        statementLines(2017).then((lines) => {
            expect(lines).to.include("Check Payment #2041");
            const total = lines.indexOf("Total contributions");
            expect(lines.slice(total, total + 6), "totals").to.deep.equal([
                "Total contributions", "$ 200.00",
                "Goods and services", "$ 50.00",
                "Tax-deductible amount", "$ 150.00",
            ]);
            expect(lines.join(" ")).not.to.contain("No goods or services were provided");
        });
    });

    it("offers no household statement to a spouse while the household grant is off with the tabs", () => {
        cy.signInAsMember(100);
        cy.visit("/portal/giving");
        cy.get('[data-cy="no-statement"]').should("contain", "Contribution statements are issued to the head of household");
        cy.get('[data-cy="household-statement"]').should("not.exist");
        cy.request({ url: absoluteUrl("/portal/giving/statement?year=2018"), followRedirect: false }).then((response) => {
            expect(response.status).to.equal(303);
            expect(response.headers.location).to.match(/\/portal\/giving$/);
        });
    });

    it("offers no statement to a member who is not an adult of the household", () => {
        cy.signInAsMember(4);
        cy.visit("/portal/giving");
        cy.get('[data-cy="no-statement"]').should("contain", "Contribution statements are issued to the head of household");
        cy.get('[data-cy="household-statement"]').should("not.exist");
        cy.get('[data-cy="history-statement"]').should("not.exist");
        cy.request({ url: absoluteUrl("/portal/giving/statement?year=2018"), followRedirect: false }).then((response) => {
            expect(response.status).to.equal(303);
            expect(response.headers.location).to.match(/\/portal\/giving$/);
        });
    });
});

describe("Member downloads statements from the Giving tab while pledges are on", () => {
    const saved = {};
    const createdKeys = [];
    const stamp = Date.now();
    const fund = { name: `Statement Spec ${stamp}` };
    const thisYear = () => cy.get("#history-year option:selected").invoke("val");
    let today;
    let spouseGrant;
    const thisYearPage = () => `/portal/giving?year=${today.slice(0, 4)}`;

    const recordPayment = (giver, amount) =>
        cy
            .makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                {
                    type: "Payment",
                    iMethod: "CASH",
                    Date: today,
                    FundSplit: JSON.stringify([{ FundID: String(fund.id), Amount: amount, NonDeductible: 0, Comment: "" }]),
                    ...giver,
                },
                200,
            )
            .then(({ body }) => createdKeys.push(body.groupKey));

    before(() => {
        ["bPortalShowGiving", "sGivingStatementMode"].forEach((name) =>
            cy.getSystemConfig(name).then((value) => {
                saved[name] = value;
            }),
        );
        cy.setSystemConfig("bPortalShowGiving", "1");
        cy.getSystemConfig("sTimeZone").then((timeZone) => {
            today = new Intl.DateTimeFormat("en-CA", { timeZone: timeZone || "America/Detroit" }).format(new Date());
        });
        cy.makePrivateAdminAPICall("POST", "/finance/api/funds", { name: fund.name }, 201).then(({ body }) => {
            fund.id = body.fund.id;
            recordPayment({ FamilyID: 1 }, 40);
            recordPayment({ PersonID: 100 }, 15);
            recordPayment({ PersonID: 4 }, 12.34);
        });
    });

    after(() => {
        if (spouseGrant) {
            cy.makePrivateAdminAPICall("POST", `/admin/api/person/100/sign-in/grants/${spouseGrant}/remove`, null, [200, 404]);
        }
        savePersonEditor(4, { Family: 1, FamilyRole: 4 }).its("status").should("eq", 302);
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
        cy.then(() => cy.makePrivateAdminAPICall("DELETE", `/finance/api/funds/${fund.id}`, null, [200, 404]));
        Object.entries(saved).forEach(([name, value]) => cy.restoreSystemConfig(name, value));
    });

    it("gives the head of household master's household statement once, and Pledges holds only pledges", () => {
        cy.signInAsMember(901);
        cy.visit(thisYearPage());
        cy.get('[data-cy="history-statement"]').should("not.exist");
        thisYear().then((year) => {
            cy.get('[data-cy="household-statement"]')
                .should("contain", "Household statement")
                .and("have.attr", "href")
                .and("match", new RegExp(`/portal/giving/statement\\?year=${year}$`));
        });
        pdfLines('[data-cy="household-statement"]').then((lines) => {
            expect(householdName(lines), "household name").to.equal("Campbell");
            expect(lines.join(" ")).to.contain("40.00");
        });
        cy.visit("/portal/giving/pledges");
        cy.contains("h1", "My Pledges").should("be.visible");
        cy.contains("Year-end statement").should("not.exist");
        cy.get('[data-cy="household-statement"]').should("not.exist");
    });

    it("gives a spouse without the household grant only the gifts credited to her", () => {
        cy.signInAsMember(100);
        cy.visit(thisYearPage());
        cy.get('[data-cy="household-statement"]').should("not.exist");
        cy.get('[data-cy="history-statement"]').should("contain", "Download statement");
        pdfLines('[data-cy="history-statement"]').then((lines) => {
            const title = isCurrentYearInProgress(today) ? "Year-to-date giving summary as of" : "Giving summary (not a tax statement)";
            expect(lines.join(" ")).to.contain(title);
            expect(lines.join(" ")).to.contain("15.00");
        });
        // The household's 2018 gifts ($ 775.00) are not hers.
        statementAt(2018).then((lines) => {
            expect(lines).to.include("No contributions were recorded for this period.");
            expect(lines.join(" ")).not.to.contain("775.00");
        });
    });

    it("gives a spouse the household statement once an administrator grants it", () => {
        cy.makePrivateAdminAPICall("POST", "/admin/api/person/100/sign-in/grants", {
            capability: "portal.giving.household",
            scopeId: 20,
            endsOn: "2099-01-01",
            reason: `household statement ${stamp}`,
        }, 201).then(({ body }) => {
            spouseGrant = body.grantId;
        });
        cy.signInAsMember(100);
        cy.visit(thisYearPage());
        cy.get('[data-cy="household-statement"]').should("contain", "Household statement");
        // With the grant her gifts are the household's, so, as for a head, there is no second PDF.
        cy.get('[data-cy="history-statement"]').should("not.exist");
        statementLines(2018).then((lines) => {
            expect(householdName(lines), "household name").to.equal("Black");
        });
        cy.then(() => cy.makePrivateAdminAPICall("POST", `/admin/api/person/100/sign-in/grants/${spouseGrant}/remove`, null, 200));
        cy.then(() => {
            spouseGrant = undefined;
        });
    });

    it("gives a household adult both statements when statements go to each person", () => {
        cy.setSystemConfig("sGivingStatementMode", "individual");
        cy.signInAsMember(2);
        cy.visit(thisYearPage());
        cy.get('[data-cy="household-statement"]').should("exist");
        cy.get('[data-cy="history-statement"]').should("contain", "My gifts");
        pdfLines('[data-cy="history-statement"]').then((lines) => {
            const title = isCurrentYearInProgress(today) ? "Year-to-date giving statement as of" : "Giving Statement";
            expect(lines.join(" ")).to.contain(title).and.contain("40.00");
        });
        cy.setSystemConfig("sGivingStatementMode", "household");
    });

    it("keeps the household statement for a head of household while Finance is off", () => {
        cy.getSystemConfig("bEnabledFinance").then((finance) => {
            cy.setSystemConfig("bEnabledFinance", "0");
            cy.signInAsMember(99);
            cy.visit("/portal/giving");
            cy.get(".portal-tabs").should("not.exist");
            cy.get('[data-cy="history-statement"]').should("not.exist");
            statementLines(2018).then((lines) => {
                expect(householdName(lines), "household name").to.equal("Black");
            });
            cy.visit("/portal/giving/pledges");
            cy.location("pathname").should("match", /\/portal\/giving$/);
            cy.restoreSystemConfig("bEnabledFinance", finance);
        });
    });

    it("gives a member who is not an adult of the household only their own statement", () => {
        cy.signInAsMember(4);
        cy.visit("/portal/giving");
        cy.get('[data-cy="household-statement"]').should("not.exist");
        cy.get('[data-cy="no-statement"]').should("not.exist");
    });

    it("serves a member who is not a household adult their credited gifts, and an empty statement only for a year without any", () => {
        cy.signInAsMember(4);
        cy.visit("/portal/giving");
        thisYear().then((year) =>
            statementAt(year).then((lines) => {
                const title = isCurrentYearInProgress(today) ? "Year-to-date giving summary as of" : "Giving summary (not a tax statement)";
                expect(lines.join(" ")).to.contain(title);
                expect(lines.join(" ")).to.contain("12.34");
                expect(lines).not.to.include("No contributions were recorded for this period.");
            }),
        );
        statementAt(2005).then((lines) => {
            expect(lines).to.include("No contributions were recorded for this period.");
        });
    });

    it("adds up every gift credited to a member who gave both before and after joining the family", () => {
        // A gift entered while they have no family is on a statement of their own, 12.34 on the household's.
        savePersonEditor(4, { Family: 0 }).its("status").should("eq", 302);
        recordPayment({ PersonID: 4 }, 7.89);
        savePersonEditor(4, { Family: 1, FamilyRole: 4 }).its("status").should("eq", 302);
        cy.signInAsMember(4);
        cy.visit("/portal/giving");
        thisYear().then((year) =>
            statementAt(year).then((lines) => {
                const title = isCurrentYearInProgress(today) ? "Year-to-date giving summary as of" : "Giving summary (not a tax statement)";
                expect(lines.join(" ")).to.contain(title);
                expect(lines.join(" ")).to.contain("12.34").and.to.contain("7.89").and.to.contain("20.23");
            }),
        );
    });

    describe("as a head of household under 18", () => {
        // The only head of family 6, born in 1990 in the seed.
        const head = { personId: 28, familyId: 6, birthYear: 1990 };

        before(() => {
            recordPayment({ FamilyID: head.familyId }, 61.25);
            savePersonEditor(head.personId, { BirthYear: new Date().getFullYear() - 16 }).its("status").should("eq", 302);
        });

        after(() => {
            savePersonEditor(head.personId, { BirthYear: head.birthYear }).its("status").should("eq", 302);
            cy.setSystemConfig("sGivingStatementMode", "household");
        });

        ["household", "individual"].forEach((mode) => {
            it(`leaves the family's gifts off their statement when the statement mode is ${mode}`, () => {
                cy.setSystemConfig("sGivingStatementMode", mode);
                cy.signInAsMember(head.personId);
                cy.visit("/portal/giving");
                thisYear().then((year) =>
                    statementAt(year).then((lines) => {
                        expect(lines).to.include("No contributions were recorded for this period.");
                        expect(lines.join(" ")).not.to.contain("61.25");
                    }),
                );
            });
        });
    });
});

describe("A church theme that overrides My Giving with the 7.8 template keeps the household statement", () => {
    const themeDir = "src/Include/themes/cypressgiving78";
    const saved = {};

    before(() => {
        ["bPortalShowGiving", "sMemberPortalTheme"].forEach((name) =>
            cy.getSystemConfig(name).then((value) => {
                saved[name] = value;
            }),
        );
        cy.readFile("cypress/fixtures/portal-themes/giving-index-7.8.8.html.twig").then((template) => {
            cy.writeFile(`${themeDir}/templates/giving/index.html.twig`, template);
        });
        cy.setSystemConfig("sMemberPortalTheme", "cypressgiving78");
    });

    after(() => {
        Object.entries(saved).forEach(([name, value]) => cy.restoreSystemConfig(name, value));
        cy.shell(`rm -rf ${themeDir}`, { failOnNonZeroExit: false });
    });

    ["0", "1"].forEach((showGiving) => {
        it(`offers a head of household the statement form and labels the years with Show giving ${showGiving === "1" ? "on" : "off"}`, () => {
            cy.setSystemConfig("bPortalShowGiving", showGiving);
            cy.signInAsMember(99);
            cy.visit("/portal/giving");
            cy.get("#portal-giving").should("contain", "This is the household statement");
            cy.get('#portal-giving form[action$="/portal/giving/statement"] button[type="submit"]').should("be.visible");
            cy.get('#year option[value="2018"]').should("not.contain.text", "No contributions");
            cy.get('#year option[value="2025"]').should("contain.text", "No contributions");
        });
    });
});
