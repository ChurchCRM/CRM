/// <reference types="cypress" />

import { clearLanguages } from "../../../support/member-sign-in-fixtures";
import { pdfText } from "../../../support/pdf-text";
import { absoluteUrl, stripBasePath } from "../../../support/urls";

// Members sign in by emailed code. In the Campbell family (1) Alice (901) is head of
// household and Darren (4) is another relative. The gifts use a fund the spec creates.
describe("Member follows their giving history in the Member Portal", () => {
    const stamp = Date.now();
    const fund = { name: `History Spec ${stamp}` };
    const createdKeys = [];
    let savedShowGiving;
    let today;
    const letter = {};
    const RECEIPT_ROWS = ["Goods and services", "Tax-deductible amount", "No goods or services were provided"];

    const loginAs = (personId) => {
        cy.clearCookies();
        cy.visit("/portal/login");
        cy.signInAsMember(personId);
    };
    const recordPayment = (giver, amount, date = today) =>
        cy
            .makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                {
                    type: "Payment",
                    iMethod: "CASH",
                    Date: date,
                    FundSplit: JSON.stringify([{ FundID: String(fund.id), Amount: amount, NonDeductible: 0, Comment: "" }]),
                    ...giver,
                },
                200,
            )
            .then(({ body }) => createdKeys.push(body.groupKey));
    const moveToFamily = (personId, familyId) => {
        cy.setupAdminSession();
        cy.visit(`/PersonEditor.php?PersonID=${personId}`);
        cy.get("#familyId").select(String(familyId), { force: true });
        cy.get("button[name='PersonSubmit']").click();
        cy.location("pathname").should("include", `/people/view/${personId}`);
    };
    const statementText = () =>
        cy
            .get('[data-cy="history-statement"]')
            .should("have.attr", "href")
            .then((href) => cy.request({ url: absoluteUrl(stripBasePath(href)), encoding: "binary" }))
            .then((response) => pdfText(response.body))
            .then((lines) => lines.join(" "));
    const MONTHS = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
    const frenchMonths = () =>
        cy
            .readFile("src/locale/textdomain/fr_FR/LC_MESSAGES/messages.po")
            .then((po) => MONTHS.map((month) => new RegExp(`^msgid "${month}"\\nmsgstr "(.+)"$`, "m").exec(po)?.[1]).filter(Boolean));
    const historyRows = () => cy.get('[data-cy="giving-history"] tbody tr').filter(`:contains("${fund.name}")`);

    before(() => {
        cy.getSystemConfig("bPortalShowGiving").then((value) => {
            savedShowGiving = value;
        });
        cy.setSystemConfig("bPortalShowGiving", "1");
        ["sGivingStatementOpening", "sGivingStatementClosing", "sTaxSigner"].forEach((name) =>
            cy.getSystemConfig(name).then((value) => {
                expect(value, name).to.not.be.empty;
                letter[name] = value.slice(0, 30);
            }),
        );
        cy.getSystemConfig("sTimeZone").then((timeZone) => {
            today = new Intl.DateTimeFormat("en-CA", { timeZone: timeZone || "America/Detroit" }).format(new Date());
        });
        cy.makePrivateAdminAPICall("POST", "/finance/api/funds", { name: fund.name }, 201).then(({ body }) => {
            fund.id = body.fund.id;
            recordPayment({ PersonID: 4 }, 12);
            recordPayment({ FamilyID: 1 }, 40);
        });
    });

    after(() => {
        clearLanguages([4]);
        moveToFamily(4, 1);
        moveToFamily(901, 1);
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
        cy.then(() => cy.makePrivateAdminAPICall("DELETE", `/finance/api/funds/${fund.id}`, null, [200, 404]));
        cy.restoreSystemConfig("bPortalShowGiving", savedShowGiving);
    });

    it("opens My Giving on the Giving tab, before Pledges", () => {
        loginAs(4);
        cy.visit("/portal/");
        cy.contains(".portal-nav-link", "My Giving").click();
        cy.location("pathname").should("match", /\/portal\/giving$/);
        cy.get(".portal-tabs .portal-tab").then((tabs) => {
            expect([...tabs].map((tab) => tab.textContent.trim()), "tab order").to.deep.equal(["Giving", "Pledges"]);
        });
        cy.get(".portal-tabs .portal-tab").first().should("have.attr", "data-cy", "history-tab").and("have.attr", "aria-current", "page");
        cy.contains("h1", "My Giving").should("be.visible");
        cy.title().should("match", /^My Giving · /);
        cy.get('[data-cy="pledges-tab"]').click();
        cy.location("pathname").should("match", /\/portal\/giving\/pledges$/);
        cy.contains("h1", "My Pledges").should("be.visible");
        cy.get('[data-cy="history-tab"]').click();
        cy.location("pathname").should("match", /\/portal\/giving$/);
        cy.get('[data-cy="giving-history"]').should("exist");
    });

    it("shows a member only the gifts credited to them, and their own statement", () => {
        loginAs(4);
        cy.visit("/portal/giving");
        historyRows().should("have.length", 1).and("contain", "12.00");
        cy.get('[data-cy="history-statement"]')
            .should("have.attr", "href")
            .then((href) => {
                expect(href).to.match(/\/portal\/giving\/\d{4}\/statement$/);
                cy.request({ url: absoluteUrl(stripBasePath(href)), encoding: "binary" }).then((response) => {
                    expect(response.headers["content-type"]).to.include("application/pdf");
                });
            });
        statementText().then((text) => {
            expect(text).to.contain("Giving summary (not a tax statement)").and.contain("Total contributions $ 12.00");
            [...RECEIPT_ROWS, ...Object.values(letter)].forEach((receiptText) => expect(text).to.not.contain(receiptText));
        });
    });

    it("shows the head of household the household's gifts with who gave each", () => {
        loginAs(901);
        cy.visit("/portal/giving");
        historyRows().should("have.length", 2);
        historyRows().filter(':contains("Darren Campbell")').should("contain", "12.00");
        historyRows().filter(':contains("Household")').should("contain", "40.00");
        cy.get('[data-cy="history-statement"]').should("not.exist");
        cy.get('[data-cy="household-statement"]')
            .should("have.attr", "href")
            .then((href) => cy.request({ url: absoluteUrl(stripBasePath(href)), encoding: "binary" }))
            .then((response) => pdfText(response.body))
            .then((lines) => {
                expect(lines, "household statement").to.include("Giving Statement");
                const text = lines.join(" ");
                expect(text).to.contain("40.00").and.contain("12.00");
                [...RECEIPT_ROWS, ...Object.values(letter)].forEach((receiptText) => expect(text).to.contain(receiptText));
            });
    });

    it("prints the member's statement in the church language, not the member's", () => {
        cy.getSystemConfig("sLanguage").should("eq", "en_US");
        cy.clearCookies();
        cy.signInAsMember(4, { acceptLanguage: "fr-FR" });
        cy.visit("/portal/giving");
        cy.get("html").should("have.attr", "lang", "fr-FR");
        frenchMonths().then((months) => {
            expect(months, "fr_FR month names").to.not.be.empty;
            statementText().then((text) => {
                expect(text).to.match(/Giving (Statement|summary \(not a tax statement\))/);
                expect(text).to.match(new RegExp(`\\b(${MONTHS.join("|")})\\b.* through `));
                expect(text, "no French month name").to.not.match(new RegExp(`\\b(${months.join("|")})\\b`));
            });
        });
        clearLanguages([4]);
    });

    it("downloads the statement for a later fiscal year that has a gift", () => {
        const later = new Date(`${today}T12:00:00`);
        later.setFullYear(later.getFullYear() + 1);
        recordPayment({ PersonID: 4 }, 7, later.toISOString().slice(0, 10));
        recordPayment({ FamilyID: 1 }, 8, later.toISOString().slice(0, 10));
        loginAs(4);
        cy.visit("/portal/giving");
        cy.get("#history-year option")
            .first()
            .invoke("val")
            .then((year) => {
                cy.visit(`/portal/giving?year=${year}`);
                historyRows().should("have.length", 1).and("contain", "7.00");
                statementText().should("contain", "7.00").and("not.contain", "12.00");

                loginAs(901);
                cy.visit(`/portal/giving?year=${year}`);
                cy.get('[data-cy="household-statement"]')
                    .should("have.attr", "href")
                    .then((href) => cy.request({ url: absoluteUrl(stripBasePath(href)), encoding: "binary" }))
                    .then((response) => pdfText(response.body))
                    .then((lines) => {
                        const text = lines.join(" ");
                        expect(text).to.contain("8.00").and.contain("7.00").and.not.contain("40.00");
                    });
            });
    });

    it("keeps a gift on the member's own statement after they move to another family", () => {
        recordPayment({ PersonID: 4 }, 9);
        moveToFamily(4, 9);
        loginAs(4);
        cy.visit("/portal/giving");
        historyRows().filter(':contains("9.00")').should("have.length", 1);
        statementText().should("contain", "9.00").and("contain", "12.00");
        moveToFamily(4, 1);
    });

    it("names the household statement that holds a gift from a head of household's former family", () => {
        const lastYear = String(Number(today.slice(0, 4)) - 1);
        recordPayment({ PersonID: 901 }, 31);
        recordPayment({ PersonID: 901 }, 33, `${lastYear}-06-15`);
        moveToFamily(901, 9);
        recordPayment({ FamilyID: 9 }, 32);
        loginAs(901);
        cy.visit("/portal/giving");
        historyRows().filter(':contains("31.00")').find('[data-cy="statement-elsewhere"]').should("have.text", "On the statement for the Campbell household");
        historyRows().filter(':contains("32.00")').find('[data-cy="statement-elsewhere"]').should("not.exist");
        cy.get('[data-cy="statements-elsewhere-note"]').should("be.visible").and("contain.text", "receipt of your own giving").and("not.contain.text", "a copy of that statement.");
        cy.get('[data-cy="household-statement"]')
            .should("have.attr", "href")
            .then((href) => cy.request({ url: absoluteUrl(stripBasePath(href)), encoding: "binary" }))
            .then((response) => pdfText(response.body))
            .then((lines) => expect(lines.join(" ")).to.contain("32.00").and.not.contain("31.00"));

        cy.get(`#history-year option[value="${lastYear}"]`).should("not.contain", "No contributions");
        cy.visit(`/portal/giving?year=${lastYear}`);
        historyRows().should("have.length", 1).and("contain", "33.00");
        cy.get('[data-cy="statement-elsewhere"]').should("not.exist");
        statementText().should("contain", "33.00");
        moveToFamily(901, 1);
    });

    it("names the household statement that holds a member's family gift when they also have their own", () => {
        moveToFamily(4, 0);
        recordPayment({ PersonID: 4 }, 6.5);
        moveToFamily(4, 1);
        loginAs(4);
        cy.visit("/portal/giving");
        historyRows().filter(':contains("12.00")').find('[data-cy="statement-elsewhere"]').should("have.text", "On the statement for the Campbell household");
        historyRows().filter(':contains("6.50")').find('[data-cy="statement-elsewhere"]').should("not.exist");
        statementText().should("contain", "6.50").and("not.contain", "12.00");
    });

    it("has no history while Giving is off", () => {
        cy.setSystemConfig("bPortalShowGiving", "0");
        loginAs(4);
        cy.visit("/portal/giving");
        cy.get(".portal-tabs").should("not.exist");
        cy.get('[data-cy="giving-history"]').should("not.exist");
        cy.get('[data-cy="no-statement"]').should("be.visible");
        cy.request({ url: `/portal/giving/${new Date().getFullYear()}/statement`, failOnStatusCode: false }).its("status").should("be.oneOf", [403, 404]);
        cy.setSystemConfig("bPortalShowGiving", "1");
    });
});
