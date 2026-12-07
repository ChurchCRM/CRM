/// <reference types="cypress" />

// Personas, signed in as members by emailed code: in the Campbell family (1) Alice (901)
// is head of household and Darren (4) is another relative; Lena Black (100) is in family 20.
// Every active fund is offered. The pledges here use two funds the spec creates, so no seeded gift counts toward them.
describe("Member Portal pledges API — /api/portal/giving/pledges", () => {
    const HOH = 901;
    const MEMBER = 4;
    const OTHER_FAMILY = 100;
    const API = "/api/portal/giving/pledges";
    const createdKeys = [];
    const stamp = Date.now();
    const fundA = { name: `Pledge Spec A ${stamp}` };
    const fundB = { name: `Pledge Spec B ${stamp}` };
    let savedShowGiving;
    let today;
    let fyStartMonth = 1;

    const portalLogin = (personId) => {
        cy.clearCookies();
        cy.signInAsMember(personId);
    };
    const csrf = () =>
        cy.request("/portal/profile/edit").then((response) => response.body.match(/name="csrf_token"\s+value="([^"]+)"/i)[1]);
    const send = (method, url, body, status) =>
        csrf().then((token) =>
            cy
                .request({ method, url, body, failOnStatusCode: false, headers: { "X-CSRF-Token": token } })
                .then((response) => {
                    expect(response.status, `${method} ${url}`).to.eq(status);
                    return response.body;
                }),
        );
    const cards = () => cy.request(API).its("body.pledges");
    // The duplicate-pledge refusal names the fiscal year by its dates, in the
    // server's format (PortalPledgeService::fiscalYear): "January 01 2026 – December 31 2026".
    const fiscalYearLabel = (dateText) => {
        const monthNames = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
        const [year, month] = dateText.split("-").map(Number);
        const startYear = month >= fyStartMonth ? year : year - 1;
        const start = new Date(Date.UTC(startYear, fyStartMonth - 1, 1));
        const end = new Date(Date.UTC(startYear + 1, fyStartMonth - 1, 1) - 86400000);
        const format = (d) => `${monthNames[d.getUTCMonth()]} ${String(d.getUTCDate()).padStart(2, "0")} ${d.getUTCFullYear()}`;
        return `${format(start)} \u2013 ${format(end)}`;
    };
    const line = (fund, amount) => ({ fund, amount });
    const pledge = (extra = {}) => ({ funds: [line(fundA.id, 50)], owner: "me", schedule: "Monthly", start: today, ...extra });
    const recordPayment = (giver, amount) =>
        cy
            .makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                {
                    type: "Payment",
                    iMethod: "CASH",
                    Date: today,
                    FundSplit: JSON.stringify([{ FundID: String(fundA.id), Amount: amount, NonDeductible: 0, Comment: "" }]),
                    ...giver,
                },
                200,
            )
            .then(({ body }) => createdKeys.push(body.groupKey));

    before(() => {
        [fundA, fundB].forEach((fund) =>
            cy.makePrivateAdminAPICall("POST", "/finance/api/funds", { name: fund.name }, 201).then(({ body }) => {
                fund.id = body.fund.id;
            }),
        );
        cy.getSystemConfig("bPortalShowGiving").then((value) => {
            savedShowGiving = value;
        });
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bPortalShowGiving", { value: "1" }, 200);
        cy.getSystemConfig("sTimeZone").then((timeZone) => {
            today = new Intl.DateTimeFormat("en-CA", { timeZone: timeZone || "America/Detroit" }).format(new Date());
        });
        cy.getSystemConfig("iFYMonth").then((value) => {
            fyStartMonth = Number(value) || 1;
        });
    });

    after(() => {
        cy.restoreSystemConfig("bPortalShowGiving", savedShowGiving);
        [1, 20].forEach((familyId) =>
            cy.makePrivateAdminAPICall("GET", `/api/payments/family/${familyId}/list?fyid=0`, null, 200).then(({ body }) => {
                body.data
                    .filter((row) => [fundA.name, fundB.name].includes(row.Fund))
                    .forEach((row) => createdKeys.push(row.GroupKey));
            }),
        );
        cy.then(() =>
            [...new Set(createdKeys)].forEach((key) =>
                cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]),
            ),
        );
        cy.then(() => [fundA, fundB].forEach((fund) => cy.makePrivateAdminAPICall("DELETE", `/finance/api/funds/${fund.id}`, null, [200, 404])));
    });

    it("is closed to API keys, and to everyone while Giving is off", () => {
        cy.makePrivateAdminAPICall("GET", API, null, 403);
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bPortalShowGiving", { value: "0" }, 200);
        portalLogin(HOH);
        cy.request({ url: API, failOnStatusCode: false }).its("status").should("eq", 404);
        cy.request("/portal/giving").its("body").should("not.contain", "portal-pledge-add");
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bPortalShowGiving", { value: "1" }, 200);
    });

    it("lets the head of household pledge for the household to several funds, once per fund and year", () => {
        portalLogin(HOH);
        cy.request(API).its("body").should("deep.include", { canPledgeForHousehold: true });
        send("POST", API, pledge({ owner: "household", funds: [line(fundA.id, 50), line(fundB.id, 10)] }), 201).then(({ pledge: card }) => {
            expect(card).to.include({ owner: "household", schedule: "Monthly", start: today, given: 0, canEdit: true });
            expect(card.lines.map((l) => [l.fundName, l.amountPerGift])).to.deep.equal([
                [fundA.name, 50],
                [fundB.name, 10],
            ]);
            expect(card.lines[0].pledged % 50).to.eq(0);
            expect(card.pledged).to.eq(card.lines[0].pledged + card.lines[1].pledged);
        });
        send("POST", API, pledge({ owner: "household", funds: [line(fundB.id, 20)] }), 409)
            .its("message")
            .should("eq", `You already have a pledge for ${fundB.name} in the fiscal year ${fiscalYearLabel(today)}. Edit that pledge instead.`);
        send("POST", API, pledge({ funds: [line(fundA.id, 5), line(fundA.id, 6)] }), 400).its("message").should("eq", "Choose each fund once.");
    });

    it("keeps other members to their own pledges and shows them read-only to the head of household", () => {
        portalLogin(MEMBER);
        cards().should("have.length", 0);
        send("POST", API, pledge({ owner: "household" }), 403);
        send("POST", API, pledge({ funds: [line(fundA.id, 25)], schedule: "Once" }), 201).then(({ pledge: card }) => {
            expect(card).to.include({ owner: "me", pledged: 25 });

            portalLogin(HOH);
            cards().then((list) => {
                const memberCard = list.find((item) => item.id === card.id);
                expect(memberCard).to.include({ owner: "person", ownerName: "Darren Campbell", canEdit: false });
            });
            send("PUT", `${API}/${card.id}`, pledge({ funds: [line(fundA.id, 1)] }), 403);

            portalLogin(OTHER_FAMILY);
            send("PUT", `${API}/${card.id}`, pledge({ funds: [line(fundA.id, 1)] }), 404);
            send("DELETE", `${API}/${card.id}`, {}, 404);
            cy.request({ url: `${API}/${card.id}/gifts`, failOnStatusCode: false }).its("status").should("eq", 404);
        });
    });

    it("counts each gift toward one pledge: a member's toward their own, the family's toward the household's", () => {
        recordPayment({ PersonID: 4 }, 25);
        recordPayment({ FamilyID: 1 }, 30);

        portalLogin(MEMBER);
        cards().then(([own]) => {
            expect(own).to.include({ given: 25, remaining: 0 });
            cy.request(`${API}/${own.id}/gifts`).its("body.gifts").should("deep.equal", [{ fundId: fundA.id, date: today, amount: 25, method: "CASH" }]);
            send("DELETE", `${API}/${own.id}`, {}, 409);
        });

        portalLogin(HOH);
        cards().then((list) => {
            const household = list.find((item) => item.owner === "household");
            expect(household.lines[0]).to.include({ fundId: fundA.id, given: 30 });
            expect(household.remaining).to.eq(household.pledged - 30);
        });
    });

    it("edits a pledge in place and ends it, shrinking the total to the gifts scheduled so far", () => {
        portalLogin(HOH);
        cards().then((list) => {
            const household = list.find((item) => item.owner === "household");
            send("PUT", `${API}/${household.id}`, { funds: [line(fundA.id, 40)], schedule: "Monthly", start: today }, 200).then(({ pledge: edited }) => {
                expect(edited.id).to.eq(household.id);
                expect(edited.lines.map((l) => [l.fundId, l.amountPerGift])).to.deep.equal([[fundA.id, 40]]);
            });
            send("POST", `${API}/${household.id}/end`, { date: today }, 200).then(({ pledge: ended }) => {
                expect(ended).to.include({ end: today, pledged: 40, given: 30, remaining: 10 });
            });
        });
    });

    it("refuses what the form cannot save", () => {
        portalLogin(MEMBER);
        const later = `${Number(today.slice(0, 4)) + 3}${today.slice(4)}`;
        send("POST", API, pledge({ funds: [line(999, 5)] }), 400).its("message").should("eq", "Choose a fund the church offers.");
        send("POST", API, pledge({ start: later }), 400).its("message").should("eq", "The start date must be in this fiscal year or the next.");
        send("POST", API, pledge({ funds: [line(fundA.id, 0)] }), 400);
        send("POST", API, pledge({ schedule: "Other" }), 400);
        send("POST", API, pledge({ start: "2026-02-31" }), 400).its("message").should("eq", "Enter the start date as YYYY-MM-DD.");
        csrf().then(() =>
            cy.request({ method: "POST", url: API, body: pledge(), failOnStatusCode: false }).its("status").should("eq", 403),
        );
    });
});
