/// <reference types="cypress" />
import { absoluteUrl } from "../../../../support/urls";

// finance-pledge-writer.spec.js
{
// The audit log's snapshots carry each row's id, which no other endpoint exposes.
describe("Office pledge entry through PledgeWriter", () => {
    const date = "2024-08-05";
    const createdKeys = [];
    let fyId;

    const split = (...funds) => JSON.stringify(funds.map(([FundID, Amount]) => ({ FundID, Amount, NonDeductible: 0, Comment: "" })));
    const pledge = (fundSplit, extra = {}) => ({
        type: "Pledge",
        iMethod: "CASH",
        FamilyID: 9,
        Date: date,
        FYID: fyId,
        schedule: "Monthly",
        FundSplit: fundSplit,
        ...extra,
    });
    const record = (body) =>
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", body, 200).then(({ body: created }) => {
            createdKeys.push(created.groupKey);
            return created.groupKey;
        });
    const history = (key) =>
        cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${encodeURIComponent(key)}/history`, null, 200).its("body.history");
    const idsByFund = (rows) => Object.fromEntries(rows.map((row) => [row.fundId, row.id]));

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then((resp) => {
            fyId = resp.body.fyId;
        });
    });

    after(() => {
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
    });

    it("keeps each fund's row when a pledge is edited, adds a row for a new fund and drops a removed one", () => {
        record(pledge(split(["1", 120], ["2", 60]))).then((key) => {
            history(key).then(([create]) => {
                const original = idsByFund(create.after);

                cy.makePrivateAdminAPICall("PUT", `/api/payments/${encodeURIComponent(key)}`, pledge(split(["1", 150], ["3", 40])), 200);

                history(key).then((entries) => {
                    const update = entries[1];
                    expect(update.action).to.equal("pledge.update");
                    const edited = idsByFund(update.after);
                    expect(edited[1]).to.equal(original[1]);
                    expect(edited[2]).to.equal(undefined);
                    expect(edited[3]).to.be.a("number").and.not.equal(original[2]);
                    expect(update.after.find((row) => row.fundId === 1).amount).to.equal(150);
                });
            });
        });
    });

    it("keeps both rows when a pledge with two allocations to one fund is saved unchanged", () => {
        const twoToOneFund = JSON.stringify([
            { FundID: "1", Amount: 50, NonDeductible: 0, Comment: "Building" },
            { FundID: "1", Amount: 30, NonDeductible: 0, Comment: "Roof" },
        ]);
        record(pledge(twoToOneFund)).then((key) => {
            cy.makePrivateAdminAPICall("PUT", `/api/payments/${encodeURIComponent(key)}`, pledge(twoToOneFund), 200);
            history(key).then(([create, update]) => {
                const ids = (rows) => rows.map((row) => row.id);
                expect(create.after).to.have.length(2);
                expect(ids(update.after)).to.deep.equal(ids(create.after));
                expect(update.after.map((row) => row.comment)).to.deep.equal(["Building", "Roof"]);
            });
        });
    });

    it("keeps the row of the allocation that stays when the first of two allocations to one fund is removed", () => {
        const twoToOneFund = JSON.stringify([
            { FundID: "1", Amount: 50, NonDeductible: 0, Comment: "Building" },
            { FundID: "1", Amount: 30, NonDeductible: 0, Comment: "Roof" },
        ]);
        record(pledge(twoToOneFund)).then((key) => {
            history(key).then(([create]) => {
                const roofId = create.after[1].id;
                const roofOnly = JSON.stringify([{ Id: roofId, FundID: "1", Amount: 30, NonDeductible: 0, Comment: "Roof" }]);
                cy.makePrivateAdminAPICall("PUT", `/api/payments/${encodeURIComponent(key)}`, pledge(roofOnly), 200);
                history(key).then(([, update]) => {
                    expect(update.after.map((row) => [row.id, row.comment])).to.deep.equal([[roofId, "Roof"]]);
                });
            });
        });
    });

    it("gives a new allocation its own row when the saved allocation to that fund is removed", () => {
        record(pledge(split(["1", 120]))).then((key) => {
            history(key).then(([create]) => {
                const savedId = create.after[0].id;
                const replacement = JSON.stringify([{ Id: 0, FundID: "1", Amount: 90, NonDeductible: 0, Comment: "New" }]);
                cy.makePrivateAdminAPICall("PUT", `/api/payments/${encodeURIComponent(key)}`, pledge(replacement), 200);
                history(key).then(([, update]) => {
                    expect(update.after).to.have.length(1);
                    expect(update.after[0].id).to.be.a("number").and.not.equal(savedId);
                    expect(update.after[0].comment).to.equal("New");
                });
            });
        });
    });

    it("refuses a row id that is not a row of that fund in the pledge", () => {
        record(pledge(split(["1", 120], ["2", 60]))).then((key) => {
            history(key).then(([create]) => {
                const fundTwoRow = idsByFund(create.after)[2];
                const wrongRow = JSON.stringify([{ Id: fundTwoRow, FundID: "1", Amount: 120, NonDeductible: 0, Comment: "" }]);
                cy.makePrivateAdminAPICall("PUT", `/api/payments/${encodeURIComponent(key)}`, pledge(wrongRow), 400).then(({ body }) => {
                    expect(body.message).to.equal("A fund allocation does not belong to this payment.");
                });
            });
        });
    });

    it("leaves one complete split and a matching audit trail when two edits of a pledge arrive at once", () => {
        record(pledge(split(["1", 120], ["2", 60]))).then((key) => {
            cy.readEnv("admin.api.key").then((apiKey) => {
                cy.task("pledgeGroup:concurrentEdits", {
                    groupKey: key,
                    url: absoluteUrl(`/api/payments/${encodeURIComponent(key)}`),
                    apiKey,
                    bodies: [pledge(split(["1", 150], ["3", 40])), pledge(split(["1", 160], ["3", 30]))],
                }).should("deep.equal", [200, 200]);
            });

            history(key).then((entries) => {
                expect(entries.map((entry) => entry.action)).to.deep.equal(["pledge.create", "pledge.update", "pledge.update"]);
                expect(entries[2].before).to.deep.equal(entries[1].after);
                const funds = entries[2].after.map((row) => row.fundId);
                expect(funds).to.have.members([1, 3]).and.have.length(2);
            });
        });
    });

    it("records every gift when two families' gifts to different funds arrive at once", () => {
        const checkNo = `7${Date.now() % 100000000}`;
        const gifts = [
            { FamilyID: 9, fund: "1" },
            { FamilyID: 10, fund: "2" },
        ];
        const keys = gifts.map(({ FamilyID, fund }) => `${checkNo}|0|${FamilyID}|${fund}|${date}`);
        createdKeys.push(...keys);
        const bodies = gifts.map(({ FamilyID, fund }) => ({
            type: "Payment",
            iMethod: "CHECK",
            iCheckNo: checkNo,
            FamilyID,
            Date: date,
            FYID: fyId,
            FundSplit: split([fund, 25]),
        }));

        cy.readEnv("admin.api.key").then((apiKey) => {
            cy.task("pledgeGroup:concurrentCreates", {
                groupKeys: keys,
                url: absoluteUrl("/api/payments/pledges"),
                apiKey,
                bodies,
            }).then((responses) => {
                expect(responses.map(({ status }) => status)).to.deep.equal([200, 200]);
                expect(responses.map(({ body }) => JSON.parse(body).groupKey)).to.deep.equal(keys);
            });
        });

        keys.forEach((key) => {
            history(key).then((entries) => {
                expect(entries.map((entry) => entry.action)).to.deep.equal(["payment.create"]);
                expect(entries[0].after).to.have.length(1);
            });
        });
    });

    it("puts a pledge sent without a fiscal year in the year its date falls in", () => {
        record(pledge(split(["1", 75]), { FYID: undefined })).then((key) => {
            cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${encodeURIComponent(key)}`, null, 200).then(({ body }) => {
                expect(body.fyId).to.equal(fyId);
            });
        });
    });

    it("counts the installments of a recurring pledge sent without a fiscal year in the year its date falls in", () => {
        const recurring = { FYID: undefined, amountBasis: "installment", firstInstallment: "2024-08-05", lastInstallment: "2024-12-05" };
        record(pledge(split(["1", 20]), recurring)).then((key) => {
            const saved = (each) =>
                history(key).then((entries) => {
                    expect(entries[entries.length - 1].after[0]).to.include({ fyId, installmentAmount: each, amount: each * 5 });
                });
            saved(20);
            cy.makePrivateAdminAPICall("PUT", `/api/payments/${encodeURIComponent(key)}`, pledge(split(["1", 30]), recurring), 200);
            saved(30);
        });
    });

    it("keeps an explicit fiscal year of 0 instead of the year of the date", () => {
        record(pledge(split(["1", 75]), { FYID: 0 })).then((key) => {
            cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${encodeURIComponent(key)}`, null, 200).then(({ body }) => {
                expect(body.fyId).to.equal(0);
            });
        });
    });

    it("refuses an amount above 999,999.99 and a fund that does not exist", () => {
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", pledge(split(["1", 1000000])), 400).then(({ body }) => {
            expect(body.message).to.equal("Each amount must be between 0.01 and 999,999.99.");
        });
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", pledge(split(["250", 10])), 400).then(({ body }) => {
            expect(body.message).to.equal("Must select a valid fund");
        });
    });

    it("refuses a negative amount beside a positive one, on create and on edit, and skips a zero allocation", () => {
        const refused = ({ body }) => expect(body.message).to.equal("Each amount must be between 0.01 and 999,999.99.");
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", pledge(split(["1", 50], ["2", -10])), 400).then(refused);
        record(pledge(split(["1", 50], ["2", 0]))).then((key) => {
            cy.makePrivateAdminAPICall("PUT", `/api/payments/${encodeURIComponent(key)}`, pledge(split(["1", 50], ["2", -10])), 400).then(refused);
            history(key).then((entries) => {
                expect(entries).to.have.length(1);
                expect(entries[0].after.map((row) => [row.fundId, row.amount])).to.deep.equal([[1, 50]]);
            });
        });
    });

    it("refuses a pledge with no giver, on create and on edit", () => {
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", pledge(split(["1", 50]), { FamilyID: 0 }), 400).then(({ body }) => {
            expect(body.message).to.equal("Choose who made this pledge.");
        });
        record(pledge(split(["1", 50]))).then((key) => {
            cy.makePrivateAdminAPICall("PUT", `/api/payments/${encodeURIComponent(key)}`, pledge(split(["1", 50]), { FamilyID: 0 }), 400).then(({ body }) => {
                expect(body.message).to.equal("Choose who made this pledge.");
            });
            cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${encodeURIComponent(key)}`, null, 200).its("body.familyId").should("equal", 9);
        });
    });

    it("refuses a family that does not exist", () => {
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", pledge(split(["1", 50]), { FamilyID: 999999 }), 400).then(({ body }) => {
            expect(body.message).to.equal("Family not found");
        });
    });

    it("stores and audits an amount rounded to the cent", () => {
        record(pledge(split(["1", 10.129]))).then((key) => {
            cy.makePrivateAdminAPICall("PUT", `/api/payments/${encodeURIComponent(key)}`, pledge(split(["1", 20])), 200);
            history(key).then(([create, update]) => {
                expect(create.after[0].amount).to.equal(10.13);
                expect(update.before[0].amount).to.equal(10.13);
            });
        });
    });
});
}

// finance-person-pledges.spec.js
{
// Seed: Natalie (43) and Rhonda (44) Diaz are in family 9.
describe("GET /api/payments/person/{personId}/pledges", () => {
    const date = "2016-06-05";
    const createdKeys = [];
    let fyId;

    const record = (body) =>
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", body, 200).then(({ body: created }) => createdKeys.push(created.groupKey));
    const entry = (type, amount, credit) => ({
        type,
        iMethod: "CASH",
        Date: date,
        FYID: fyId,
        schedule: "Once",
        FundSplit: JSON.stringify([{ FundID: "2", Amount: amount, NonDeductible: 0, Comment: "" }]),
        ...credit,
    });

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then(({ body }) => {
            fyId = body.fyId;
            record(entry("Pledge", 120, { PersonID: 44 }));
            record(entry("Payment", 40, { PersonID: 44 }));
            record(entry("Payment", 25, { PersonID: 43 }));
            record(entry("Payment", 500, { FamilyID: 9 }));
        });
    });

    after(() => {
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
    });

    it("counts only the person's own gifts toward their pledge", () => {
        cy.makePrivateAdminAPICall("GET", `/api/payments/person/44/pledges?fyid=${fyId}`, null, 200).then(({ body }) => {
            expect(body.pledges).to.have.length(1);
            expect(body.pledges[0]).to.include({ fundId: 2, fund: "New Building Fund", pledged: 120, given: 40, remaining: 80 });
            expect(body.pledges[0].groupKey).to.be.oneOf(createdKeys);
        });
    });

    it("lists no pledge for a person who only gave", () => {
        cy.makePrivateAdminAPICall("GET", `/api/payments/person/43/pledges?fyid=${fyId}`, null, 200).its("body.pledges").should("deep.equal", []);
    });
});
}

// pledge-update-with-denominations.spec.js
{
/**
 * Regression tests for issue #9376:
 *   PUT /api/payments/{groupKey} was failing with
 *   "Table 'churchcrm.pledge_denominations_pdem' doesn't exist"
 *   because PR #8482 added code referencing this table but never created it.
 *
 * The table is now created by:
 *   - src/mysql/upgrade/7.6.4-pledge-denominations.sql  (upgrade path)
 *   - src/mysql/install/Install.sql                      (fresh install)
 *   - cypress/data/seed.sql                              (test DB)
 *
 * Key finding: updatePledgeOrPayment() executes a DELETE from pledge_denominations_pdem
 * unconditionally on EVERY PUT — even when cashDenominations is absent — so the missing
 * table broke all pledge/payment edits regardless of denomination data.
 *
 * Requires: Docker / local environment with seeded data.
 */

describe("Pledge update regression — pledge_denominations_pdem table (#9376)", () => {
    const getPaymentPayload = (overrides = {}) => ({
        type: "Payment",
        iMethod: "CASH",
        Date: "2025-10-25",
        FamilyID: "1",
        FYID: 29,
        tScanString: "",
        FundSplit: JSON.stringify([
            {
                FundID: "1",
                Amount: 100.0,
                NonDeductible: 0,
                Comment: "",
            },
        ]),
        ...overrides,
    });

    describe("Scenario 1 — PUT /api/payments/{groupKey} succeeds (table-existence regression)", () => {
        it("PUT /api/payments/{groupKey} returns 200 after prior creation (not 500 missing-table error)", () => {
            // Step 1: create a pledge to obtain a real GroupKey
            cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", getPaymentPayload(), 200).then(
                (createResp) => {
                    const groupKey = createResp.body.groupKey;
                    expect(groupKey).to.be.a("string").and.to.have.length.greaterThan(0);

                    // Step 2: update the pledge — this executes
                    //   DELETE FROM pledge_denominations_pdem WHERE pdem_plg_GroupKey = ?
                    // which was failing with "Table doesn't exist" before the fix.
                    cy.makePrivateAdminAPICall(
                        "PUT",
                        "/api/payments/" + groupKey,
                        getPaymentPayload(),
                        200,
                    ).then((updateResp) => {
                        expect(updateResp.body).to.have.property("groupKey", groupKey);
                        const payment = updateResp.body.payment;
                        expect(payment).to.have.property("GroupKey", groupKey);
                        // Response must not contain any table-not-found error string
                        const bodyStr = JSON.stringify(updateResp.body).toLowerCase();
                        expect(bodyStr).to.not.include("doesn't exist");
                        expect(bodyStr).to.not.include("pdoexception");
                    });
                },
            );
        });

        it("PUT /api/payments/{nonexistent} returns 404 (not 500)", () => {
            cy.makePrivateAdminAPICall(
                "PUT",
                "/api/payments/does-not-exist-groupkey-9376",
                getPaymentPayload(),
                404,
            ).then((resp) => {
                expect(resp.body.success).to.equal(false);
                // Must NOT be a DB/table error — 404 is the expected not-found response
                const bodyStr = JSON.stringify(resp.body).toLowerCase();
                expect(bodyStr).to.not.include("doesn't exist");
                expect(bodyStr).to.not.include("pdoexception");
            });
        });

        it("Finance role required — unauthenticated PUT returns 401", () => {
            cy.request({
                method: "PUT",
                url: "/api/payments/some-group-key",
                failOnStatusCode: false,
                body: getPaymentPayload(),
            }).then((resp) => {
                expect(resp.status).to.equal(401);
            });
        });
    });

    describe("Scenario 2 — PUT with cashDenominations field does not error (regression guard)", () => {
        it("PUT with cashDenominations JSON and a DepositID completes without table-not-found error", () => {
            // Note: processCurrencyDenominations() is defined in FinancialService but is
            // not called from the PUT handler, so cashDenominations in the request body is
            // currently ignored server-side.  This test still verifies the fix: the
            // unconditional DELETE FROM pledge_denominations_pdem inside updatePledgeOrPayment
            // no longer throws "Table doesn't exist" — whether or not denomination data is
            // present in the request body.
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/deposits",
                {
                    depositType: "Bank",
                    depositComment: "9376 regression test",
                    depositDate: "2025-10-25",
                },
                200,
            ).then((depResp) => {
                // POST /api/deposits returns the deposit record; Propel maps dep_ID → Id
                const depositId = depResp.body.Id;
                expect(depositId, "POST /api/deposits must return an Id").to.be.a("number").and.to.be.greaterThan(0);

                // Create pledge targeting this deposit
                cy.makePrivateAdminAPICall(
                    "POST",
                    "/api/payments/pledges",
                    getPaymentPayload({ DepositID: depositId }),
                    200,
                ).then((createResp) => {
                    const groupKey = createResp.body.groupKey;
                    expect(groupKey).to.be.a("string").and.to.have.length.greaterThan(0);

                    // PUT with cashDenominations payload — the field is currently a no-op
                    // server-side, but the DELETE FROM pledge_denominations_pdem must succeed.
                    const denominations = JSON.stringify([{ currencyID: 1, Count: 5 }]);
                    cy.makePrivateAdminAPICall(
                        "PUT",
                        "/api/payments/" + groupKey,
                        getPaymentPayload({
                            DepositID: depositId,
                            cashDenominations: denominations,
                        }),
                        200,
                    ).then((updateResp) => {
                        expect(updateResp.body).to.have.property("groupKey", groupKey);
                        const bodyStr = JSON.stringify(updateResp.body).toLowerCase();
                        expect(bodyStr).to.not.include("doesn't exist");
                        expect(bodyStr).to.not.include("pdoexception");
                    });
                });
            });
        });
    });
});
}
