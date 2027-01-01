/// <reference types="cypress" />

// Members sign in by emailed code. Lena Black (100) is a spouse in family 20; Alice (901)
// is head of household of family 1. Every active fund is offered; the pledges use two funds the spec creates.
describe("Member records and follows a pledge in the Member Portal", () => {
    let savedShowGiving;
    let savedFyMonth;
    const stamp = Date.now();
    const fundA = { name: `Pledge UI A ${stamp}` };
    const fundB = { name: `Pledge UI B ${stamp}` };

    const loginAs = (personId) => {
        cy.clearCookies();
        cy.signInAsMember(personId);
    };
    const card = () => cy.get(`.portal-pledge:contains("${fundA.name}")`);
    const fillAmount = (amount) => cy.get('#portal-pledge-lines input[name="amount"]').first().clear().type(String(amount));
    const clearTestPledges = () =>
        cy.makePrivateAdminAPICall("GET", "/api/payments/family/20/list?fyid=0", null, 200).then(({ body }) => {
            body.data
                .filter((row) => [fundA.name, fundB.name].includes(row.Fund))
                .forEach((row) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(row.GroupKey)}`, null, [200, 404]));
        });

    before(() => {
        [fundA, fundB].forEach((fund) =>
            cy.makePrivateAdminAPICall("POST", "/finance/api/funds", { name: fund.name }, 201).then(({ body }) => {
                fund.id = body.fund.id;
            }),
        );
        cy.getSystemConfig("bPortalShowGiving").then((value) => {
            savedShowGiving = value;
        });
        cy.getSystemConfig("iFYMonth").then((value) => {
            savedFyMonth = value;
        });
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bPortalShowGiving", { value: "1" }, 200);
    });

    // Today sits mid fiscal year, so ending a pledge today ends it before the year does.
    beforeEach(() => {
        const midYearStart = ((new Date().getMonth() + 6) % 12) + 1;
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/iFYMonth", { value: String(midYearStart) }, 200);
        clearTestPledges();
        cy.then(() => cy.makePrivateAdminAPICall("PUT", `/finance/api/funds/${fundA.id}`, { name: fundA.name, active: true }, 200));
    });

    after(() => {
        clearTestPledges();
        cy.restoreSystemConfig("bPortalShowGiving", savedShowGiving);
        cy.restoreSystemConfig("iFYMonth", savedFyMonth);
        cy.then(() => [fundA, fundB].forEach((fund) => cy.makePrivateAdminAPICall("DELETE", `/finance/api/funds/${fund.id}`, null, [200, 404])));
    });

    it("adds a monthly pledge, changes the amount, ends it and deletes it", () => {
        loginAs(100);
        cy.visit("/portal/giving/pledges");
        cy.contains("h1", "My Pledges").should("be.visible");
        cy.get('[data-cy="pledges-tab"]').should("have.attr", "aria-current", "page");
        cy.get('[data-cy="history-tab"]').should("have.attr", "href").and("match", /\/portal\/giving$/);
        card().should("not.exist");

        cy.get("#portal-pledge-add").click();
        cy.get("#portal-pledge-dialog").should("be.visible");
        cy.get('input[name="owner"]').should("not.exist");
        cy.get('#portal-pledge-lines select[name="fund"]').first().select(fundA.name);
        fillAmount(20);
        cy.get("#portal-pledge-schedule").select("Monthly");
        cy.window().then((win) => {
            const { years: [year], today } = win.CRM.portalGiving;
            const formatGiftDate = (iso) => {
                const date = new Date(iso);
                return new Intl.DateTimeFormat("en-US", {
                    month: "short",
                    day: "numeric",
                    year: date.getUTCFullYear() === new Date().getFullYear() ? undefined : "numeric",
                    timeZone: "UTC",
                }).format(date);
            };
            const firstDay = formatGiftDate(year.startDate);
            const lastDay = formatGiftDate(year.endDate);

            cy.get("#portal-pledge-start").clear().type(year.endDate);
            cy.get("#portal-pledge-preview").should("have.text", `$\u00a020.00 for ${year.label}: one gift on ${lastDay}`);

            cy.get("#portal-pledge-start").clear().type(year.startDate);
            cy.get("#portal-pledge-preview").should("have.text", `$\u00a0240.00 for ${year.label}: 12 gifts of $\u00a020.00, ${firstDay} to ${lastDay}`);

            cy.get("#portal-pledge-start").clear().type(today);
        });
        cy.get("#portal-pledge-save").click();

        card().should("contain", "You").and("contain", "Monthly").find('[data-cy="pledge-lines"]').should("contain", "20.00");

        card().find('[data-pledge-action="edit"]').click();
        fillAmount(30);
        cy.get("#portal-pledge-save").click();
        card().find('[data-cy="pledge-lines"]').should("contain", "30.00");

        card().find('[data-pledge-action="end"]').click();
        cy.get("#portal-pledge-end-dialog").should("be.visible").find('button[type="submit"]').click();
        card().find('[data-field="pledged"]').should("contain", "30.00");
        card().find('[data-pledge-action="end"]').should("not.exist");

        card().find('[data-pledge-action="delete"]').click();
        cy.get("#portal-pledge-delete-confirm").click();
        card().should("not.exist");
    });

    it("opens Edit with every field of a pledge that has an end date, and keeps it on save", () => {
        loginAs(100);
        cy.visit("/portal/giving/pledges");
        cy.window().then((win) => {
            const yearEnd = win.CRM.portalGiving.years[0].endDate;
            cy.get("#portal-pledge-add").click();
            cy.get('#portal-pledge-lines select[name="fund"]').first().select(fundA.name);
            fillAmount(25);
            cy.get("#portal-pledge-schedule").select("Weekly");
            cy.get("#portal-pledge-end").type(yearEnd);
            cy.get("#portal-pledge-start").invoke("val").as("start");
            cy.get("#portal-pledge-save").click();

            const expectForm = () => {
                card().find('[data-pledge-action="edit"]').click();
                cy.get("#portal-pledge-dialog").should("be.visible");
                cy.get("@start").then((start) => cy.get("#portal-pledge-start").should("have.value", start));
                cy.get("#portal-pledge-end").should("be.visible").and("have.value", yearEnd);
                cy.get("#portal-pledge-schedule").should("have.value", "Weekly");
                cy.get('#portal-pledge-lines select[name="fund"]').should("have.length", 1).find("option:selected").should("have.text", fundA.name);
                cy.get('#portal-pledge-lines input[name="amount"]').should("have.value", "25");
            };
            expectForm();
            cy.get("#portal-pledge-save").click();
            card().find('[data-cy="pledge-end"] time').should("have.attr", "datetime", yearEnd);
            expectForm();
            cy.get("#portal-pledge-schedule").select("Once");
            cy.get("#portal-pledge-end").should("not.be.visible");
            cy.get("#portal-pledge-start").clear().type(win.CRM.portalGiving.years[1].startDate);
            cy.get("#portal-pledge-preview").should("contain", "one gift on").and("not.contain", "gifts of");
            cy.get("#portal-pledge-dialog [data-dialog-close]").click();
        });

        card().find('[data-pledge-action="delete"]').should("have.class", "portal-button-danger").click();
        cy.get("#portal-pledge-delete-confirm").should("have.class", "portal-button-danger").click();
        card().should("not.exist");
    });

    it("offers a household pledge only to the head of household", () => {
        loginAs(901);
        cy.visit("/portal/giving/pledges");
        cy.get("#portal-pledge-add").click();
        cy.get('input[name="owner"][value="household"]').should("exist");
        cy.get(".portal-giving-note").should("not.exist");
    });

    it("pledges to two funds at once", () => {
        loginAs(100);
        cy.visit("/portal/giving/pledges");
        cy.get("#portal-pledge-add").click();
        cy.get('#portal-pledge-lines select[name="fund"]').first().select(fundA.name);
        fillAmount(15);
        cy.get("#portal-pledge-add-line").click();
        cy.get('#portal-pledge-lines select[name="fund"]').last().select(fundB.name);
        cy.get('#portal-pledge-lines input[name="amount"]').last().type("5");
        cy.get("#portal-pledge-schedule").select("Once");
        cy.get("#portal-pledge-save").click();

        card().should("contain", fundB.name).find('[data-field="pledged"]').should("contain", "20.00");
        card().find('[data-cy="pledge-dates"]').should("contain", "Once").and("contain", "Start Date");
        card().find('[data-cy="pledge-end"]').should("not.exist");
        card().find('[data-pledge-action="end"]').should("not.exist");
        card().find('[data-pledge-action="delete"]').click();
        cy.get("#portal-pledge-delete-confirm").click();
        card().should("not.exist");
    });

    it("edits a pledge whose fund has closed, leaves it out of Pledge again, and names how each gift was paid", () => {
        // "Pledge again" is offered in the last month of the fiscal year, judged on the
        // church's today, not the browser's: near midnight the two can be a day apart,
        // and a fiscal year derived from the browser's month then starts a month late.
        cy.getSystemConfig("sTimeZone").then((zone) => {
            const churchMonth = Number(new Intl.DateTimeFormat("en-US", { timeZone: zone || undefined, month: "numeric" }).format(new Date()));
            const nextMonth = (churchMonth % 12) + 1;
            cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/iFYMonth", { value: String(nextMonth) }, 200);
        });
        loginAs(100);
        cy.visit("/portal/giving/pledges");
        cy.get("#portal-pledge-add").click();
        cy.get('#portal-pledge-lines select[name="fund"]').first().select(fundA.name);
        fillAmount(20);
        cy.get("#portal-pledge-schedule").select("Monthly");
        cy.get("#portal-pledge-save").click();
        card().find('[data-cy="pledge-lines"]').should("contain", "20.00");

        cy.window().then((win) =>
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                {
                    type: "Payment",
                    iMethod: "CHECK",
                    iCheckNo: String(stamp % 100000),
                    Date: win.CRM.portalGiving.today,
                    FundSplit: JSON.stringify([{ FundID: String(fundA.id), Amount: 20, NonDeductible: 0, Comment: "" }]),
                    PersonID: 100,
                },
                200,
            ),
        );
        cy.makePrivateAdminAPICall("PUT", `/finance/api/funds/${fundA.id}`, { name: fundA.name, active: false }, 200);

        cy.reload();
        card().find('[data-pledge-action="gifts"]').click();
        card().find(".portal-pledge-gifts").should("contain", "Check Payment").and("not.contain", "CHECK");

        card().find('[data-pledge-action="edit"]').click();
        cy.get('#portal-pledge-lines select[name="fund"]').find("option:selected").should("have.text", fundA.name);
        fillAmount(25);
        cy.get("#portal-pledge-save").click();
        card().find('[data-cy="pledge-lines"]').should("contain", "25.00");

        card().find('[data-pledge-action="again"]').click();
        cy.get('#portal-pledge-lines select[name="fund"]').should("have.length", 1).find(`option:contains("${fundA.name}")`).should("not.exist");

        cy.makePrivateAdminAPICall("PUT", `/finance/api/funds/${fundA.id}`, { name: fundA.name, active: true }, 200);
    });

    // A head of household keeps the household statement with Giving off (#13453); a spouse needs the grant.
    it("shows no pledges while Giving is off, and keeps the statement", () => {
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bPortalShowGiving", { value: "0" }, 200);
        loginAs(901);
        cy.visit("/portal/giving");
        cy.get("#portal-pledge-add").should("not.exist");
        cy.get(".portal-tabs").should("not.exist");
        cy.contains("h1", "My Giving").should("be.visible");
        cy.get('[data-cy="household-statement"]').should("be.visible");
        cy.visit("/portal/giving/pledges");
        cy.location("pathname").should("match", /\/portal\/giving$/);
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bPortalShowGiving", { value: "1" }, 200);
    });
});
