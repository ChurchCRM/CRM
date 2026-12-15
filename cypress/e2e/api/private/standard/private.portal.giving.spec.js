/// <reference types="cypress" />

import { inOwnCookieJar } from "../../../../support/cookie-jar";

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
    const fundC = { name: `Pledge Spec C ${stamp}` };
    const givenGrants = [];
    let savedShowGiving;
    let today;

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
        [fundA, fundB, fundC].forEach((fund) =>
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
    });

    const removeGrants = (status) =>
        inOwnCookieJar(() =>
            givenGrants
                .splice(0)
                .forEach((grantId) => cy.makePrivateAdminAPICall("POST", `/admin/api/person/${MEMBER}/sign-in/grants/${grantId}/remove`, null, status)),
        );

    afterEach(() => removeGrants([200, 404]));

    after(() => {
        cy.restoreSystemConfig("bPortalShowGiving", savedShowGiving);
        [1, 20].forEach((familyId) =>
            cy.makePrivateAdminAPICall("GET", `/api/payments/family/${familyId}/list?fyid=0`, null, 200).then(({ body }) => {
                body.data
                    .filter((row) => [fundA.name, fundB.name, fundC.name].includes(row.Fund))
                    .forEach((row) => createdKeys.push(row.GroupKey));
            }),
        );
        cy.then(() =>
            [...new Set(createdKeys)].forEach((key) =>
                cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]),
            ),
        );
        cy.then(() => [fundA, fundB, fundC].forEach((fund) => cy.makePrivateAdminAPICall("DELETE", `/finance/api/funds/${fund.id}`, null, [200, 404])));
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
        let fyLabel;
        portalLogin(HOH);
        cy.request(API).its("body").should("deep.include", { canPledgeForHousehold: true });
        send("POST", API, pledge({ owner: "household", funds: [line(fundA.id, 50), line(fundB.id, 10)] }), 201).then(({ pledge: card }) => {
            fyLabel = card.fyLabel;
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
            .then((message) => {
                expect(message).to.eq(`You already have a pledge for ${fundB.name} in the fiscal year ${fyLabel}. Edit that pledge instead.`);
            });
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

    it("lets a member pledge for the household while an administrator's grant lasts", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            `/admin/api/person/${MEMBER}/sign-in/grants`,
            { capability: "portal.giving.household", scopeId: 1, endsOn: new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10), reason: "Cypress" },
            201,
        ).then(({ body }) => givenGrants.push(body.grantId));
        portalLogin(MEMBER);
        cy.request(API).its("body").should("deep.include", { canPledgeForHousehold: true });
        send("POST", API, pledge({ owner: "household", funds: [line(fundC.id, 15)] }), 201).then(({ pledge: card }) => {
            expect(card).to.include({ owner: "household", canEdit: true });
            send("PUT", `${API}/${card.id}`, pledge({ funds: [line(fundC.id, 20)] }), 200).its("pledge.lines.0.amountPerGift").should("eq", 20);
            removeGrants(200);
            send("PUT", `${API}/${card.id}`, pledge({ funds: [line(fundC.id, 25)] }), 404);
            send("POST", API, pledge({ owner: "household", funds: [line(fundC.id, 5)] }), 403);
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
