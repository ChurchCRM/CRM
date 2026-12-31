/// <reference types="cypress" />

import { flagFundRow } from "../../../../support/problem-payment-fixtures";

// finance-payments.spec.js
{
describe("API Finance Payments - Type Mismatch Fix", () => {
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
                Amount: 100.00,
                NonDeductible: 0,
                Comment: "",
            },
        ]),
        ...overrides,
    });

    describe("POST /api/payments/ - Type casting fix validation", () => {
        it("POST /api/payments/ - No type mismatch errors after normalizeFundSplit fix", () => {
            // normalizeFundSplit() decodes the JSON-string FundSplit before validateFund()
            // runs, eliminating the PHP 8 TypeError from count($string). The request may
            // now succeed (200) or fail with a data/DB error — any of these is acceptable
            // here. What matters is the absence of PHP type-error strings.
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/payments/",
                getPaymentPayload(),
                [200, 400, 422, 500]
            ).then((resp) => {
                const bodyStr = JSON.stringify(resp.body).toLowerCase();
                expect(bodyStr).to.not.include("call to a member function on array");
                expect(bodyStr).to.not.include("trying to get property");
                expect(bodyStr).to.not.include("typeerror");
            });
        });

        it("POST /api/payments/ with CHECK method - Null safety validation", () => {
            // After normalizeFundSplit fixes the FundSplit TypeError, validateChecks now
            // runs and throws "Must specify non-zero check number" when iCheckNo is absent.
            // The legacy route has no try/catch, so Slim's error middleware returns 500.
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/payments/",
                getPaymentPayload({ iMethod: "CHECK" }),
                [400, 422, 500]
            ).then((resp) => {
                const bodyStr = JSON.stringify(resp.body).toLowerCase();
                expect(bodyStr).to.not.include("call to a member function on array");
                expect(bodyStr).to.not.include("undefined property");
                expect(bodyStr).to.not.include("typeerror");
            });
        });
    });

    describe("POST /api/payments/ - type and database errors", () => {
        const createdDeposits = [];

        after(() => {
            createdDeposits.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404]));
        });

        it("answers 400 unless type is exactly Pledge or Payment, and writes nothing", () => {
            const marker = `type guard ${Date.now()}`;
            const fundSplit = JSON.stringify([{ FundID: "1", Amount: 25, NonDeductible: 0, Comment: marker }]);
            cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: marker, depositDate: "2025-10-25" }, 200).then(({ body: deposit }) => {
                createdDeposits.push(deposit.Id);
                ["pledge", "payment", "Donation", ""].forEach((type) => {
                    cy.makePrivateAdminAPICall("POST", "/api/payments/", getPaymentPayload({ type, DepositID: deposit.Id, FundSplit: fundSplit }), 400).then((resp) => {
                        expect(resp.body.message).to.equal("Type must be 'Pledge' or 'Payment'");
                    });
                });
                cy.makePrivateAdminAPICall("GET", `/api/deposits/${deposit.Id}/pledges`, null, 200).its("body").should("have.length", 0);
                cy.makePrivateAdminAPICall("GET", "/api/payments/family/1/list?fyid=0", null, 200).then((resp) => {
                    expect(resp.body.data.filter((row) => row.Comment === marker)).to.have.length(0);
                });
            });
        });

        it("saves no fund row when a later row of a two-fund payment fails", () => {
            const marker = `atomic create ${Date.now()}`;
            const fundSplit = JSON.stringify([
                { FundID: "1", Amount: 25, NonDeductible: 0, Comment: marker },
                // Longer than the plg_comment TEXT column, so only this row's insert fails.
                { FundID: "2", Amount: 10, NonDeductible: 0, Comment: "x".repeat(70000) },
            ]);
            cy.makePrivateAdminAPICall("POST", "/api/payments/", getPaymentPayload({ FundSplit: fundSplit }), 500);
            cy.makePrivateAdminAPICall("GET", "/api/payments/family/1/list?fyid=0", null, 200).then((resp) => {
                expect(resp.body.data.filter((row) => row.Comment === marker)).to.have.length(0);
            });
        });

        it("answers 400 for an amount out of range", () => {
            const outOfRange = JSON.stringify([{ FundID: "1", Amount: 999999999, NonDeductible: 0, Comment: "" }]);
            cy.makePrivateAdminAPICall("POST", "/api/payments/", getPaymentPayload({ FundSplit: outOfRange }), 400).then((resp) => {
                expect(resp.body.message).to.equal("Each amount must be between 0.01 and 999,999.99.");
            });
        });

        it("answers 500 with a generic message for a database error", () => {
            // plg_FYID is mediumint(9), so this fiscal year id fails the insert.
            cy.makePrivateAdminAPICall("POST", "/api/payments/", getPaymentPayload({ FYID: 99999999 }), 500).then((resp) => {
                expect(resp.body.message).to.equal("Failed to create pledge");
                expect(JSON.stringify(resp.body)).to.not.match(/SQLSTATE|INSERT|pledge_plg/i);
            });
        });
    });

    describe("POST /api/payments/pledges - New MVC endpoint validation", () => {
        it("POST /api/payments/pledges - Returns 400 when FundSplit is missing", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                { type: "Payment", iMethod: "CASH", Date: "2025-10-25", FamilyID: "1", FYID: 29 },
                400
            ).then((resp) => {
                // renderErrorJSON returns { success: false, message: '...' }
                expect(resp.body).to.have.property("message");
                expect(resp.body.success).to.equal(false);
            });
        });

        it("POST /api/payments/pledges - Valid CASH payload returns payment with GroupKey", () => {
            // Verifies that the post-save redirect in the JS editor receives a GroupKey.
            // Seed data has FamilyID 1 and FundID 1, so this request should succeed.
            // Note: the /api/payments/pledges endpoint returns `payment` as a decoded JSON
            // object (not a double-encoded string), so resp.body.payment is already parsed.
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                getPaymentPayload(),
                200
            ).then((resp) => {
                expect(resp.body).to.have.property("payment");
                const parsed = resp.body.payment;
                expect(parsed).to.have.property("GroupKey");
                expect(parsed.GroupKey).to.be.a("string").and.to.have.length.greaterThan(0);
                expect(parsed).to.have.property("total");
                expect(parsed.total).to.be.closeTo(100.00, 0.01);
                expect(parsed).to.have.property("total_formatted");
                expect(parsed.total_formatted).to.be.a("string").and.to.have.length.greaterThan(0);
                // Phase 4: fund-level *_formatted siblings (from getPledgeorPayment)
                expect(parsed.funds).to.be.an("array").with.length.greaterThan(0);
                const fund = parsed.funds[0];
                expect(fund).to.have.property("amount_formatted");
                expect(fund.amount_formatted).to.be.a("string").and.to.have.length.greaterThan(0);
                expect(fund).to.have.property("nonDeductible_formatted");
                expect(fund.nonDeductible_formatted).to.be.a("string");
            });
        });

        it("POST /api/payments/pledges - Multi-fund split saves all funds (smoke test)", () => {
            // Verifies the core fix: multi-fund FundSplit no longer stops after the first row.
            // Both rows use FundID 1 (the only fund in seed data); the pledge table has
            // no unique constraint on (famId, fundId, date), so two rows are valid.
            // Note: the /api/payments/pledges endpoint returns `payment` as a decoded JSON
            // object (not a double-encoded string), so resp.body.payment is already parsed.
            const multiSplit = JSON.stringify([
                { FundID: "1", Amount: 75.00, NonDeductible: 0, Comment: "Fund split 1" },
                { FundID: "1", Amount: 25.00, NonDeductible: 0, Comment: "Fund split 2" },
            ]);
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                getPaymentPayload({ FundSplit: multiSplit }),
                200
            ).then((resp) => {
                expect(resp.body).to.have.property("payment");
                const parsed = resp.body.payment;
                expect(parsed).to.have.property("GroupKey");
                // Both rows persisted — funds array should have 2 entries
                expect(parsed.funds).to.be.an("array").with.length(2);
                // Total reflects both allocations
                expect(parsed.total).to.be.closeTo(100.00, 0.01);
                expect(parsed).to.have.property("total_formatted");
                expect(parsed.total_formatted).to.be.a("string").and.to.have.length.greaterThan(0);
                // Phase 4: fund-level *_formatted siblings on each fund entry
                const firstFund = parsed.funds[0];
                expect(firstFund).to.have.property("amount_formatted");
                expect(firstFund.amount_formatted).to.be.a("string").and.to.have.length.greaterThan(0);
                expect(firstFund).to.have.property("nonDeductible_formatted");
                expect(firstFund.nonDeductible_formatted).to.be.a("string");
            });
        });

        it("POST /api/payments/pledges - answers 500 with a generic message for a database error", () => {
            cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", getPaymentPayload({ FYID: 99999999 }), 500).then((resp) => {
                expect(resp.body.message).to.equal("Failed to create pledge");
                expect(JSON.stringify(resp.body)).to.not.match(/SQLSTATE|INSERT|pledge_plg/i);
            });
        });
    });

    describe("GET /api/payments/pledges/{groupKey} - Pledge group retrieval", () => {
        it("GET /api/payments/pledges/{groupKey} - Returns full group details for an existing groupKey", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                getPaymentPayload(),
                200
            ).then((createResp) => {
                const groupKey = createResp.body.groupKey;
                expect(groupKey).to.be.a("string").and.to.have.length.greaterThan(0);

                cy.makePrivateAdminAPICall(
                    "GET",
                    "/api/payments/pledges/" + groupKey,
                    null,
                    200
                ).then((getResp) => {
                    expect(getResp.body.groupKey).to.equal(groupKey);
                    expect(getResp.body.pledgeOrPayment).to.equal("Payment");
                    expect(getResp.body.funds).to.be.an("array").with.length(1);
                    expect(getResp.body.total).to.be.closeTo(100.00, 0.01);
                    // Phase 4: *_formatted siblings must be present
                    expect(getResp.body).to.have.property("total_formatted");
                    expect(getResp.body.total_formatted).to.be.a("string").and.to.have.length.greaterThan(0);
                    const fund = getResp.body.funds[0];
                    expect(fund).to.have.property("amount_formatted");
                    expect(fund.amount_formatted).to.be.a("string").and.to.have.length.greaterThan(0);
                    expect(fund).to.have.property("nonDeductible_formatted");
                    expect(fund.nonDeductible_formatted).to.be.a("string");
                });
            });
        });

        it("GET /api/payments/pledges/{groupKey} - Returns 404 for an unknown groupKey", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/payments/pledges/does-not-exist-groupkey",
                null,
                404
            );
        });
    });

    describe("DELETE /api/payments/{groupKey} - Multi-fund delete (deletePledgeGroup bug fix)", () => {
        it("DELETE /api/payments/{groupKey} - Removes every fund row sharing the GroupKey, not just the first", () => {
            // Regression test for the bug called out in #8482: the old
            // deletePayment() only removed the first matching row. deletePledgeGroup()
            // must delete all pledge_plg rows for a multi-fund GroupKey in one call.
            const multiSplit = JSON.stringify([
                { FundID: "1", Amount: 60.00, NonDeductible: 0, Comment: "Delete test fund 1" },
                { FundID: "1", Amount: 40.00, NonDeductible: 0, Comment: "Delete test fund 2" },
            ]);
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                getPaymentPayload({ FundSplit: multiSplit }),
                200
            ).then((createResp) => {
                const groupKey = createResp.body.groupKey;
                expect(createResp.body.payment.funds).to.be.an("array").with.length(2);

                cy.makePrivateAdminAPICall(
                    "DELETE",
                    "/api/payments/" + groupKey,
                    null,
                    200
                ).then(() => {
                    // If any row had survived the delete, this would still return 200
                    // with leftover fund data instead of 404 — proving all rows were removed.
                    cy.makePrivateAdminAPICall(
                        "GET",
                        "/api/payments/pledges/" + groupKey,
                        null,
                        404
                    );
                });
            });
        });
    });

    describe("GET /api/fiscalyear - Fiscal year resolution", () => {
        it("GET /api/fiscalyear - Returns 200 with fyId and label", () => {
            cy.makePrivateAdminAPICall("GET", "/api/fiscalyear", null, 200).then((resp) => {
                expect(resp.body).to.have.property("fyId");
                expect(resp.body.fyId).to.be.a("number").and.to.be.at.least(1);
                expect(resp.body).to.have.property("label");
                expect(resp.body.label).to.match(/^\d{4}(\/\d{2})?$/);
            });
        });

        it("GET /api/fiscalyear?date=2025-01-15 - Returns correct fyId for a specific date", () => {
            cy.makePrivateAdminAPICall("GET", "/api/fiscalyear?date=2025-01-15", null, 200).then((resp) => {
                expect(resp.body).to.have.property("fyId");
                expect(resp.body.fyId).to.be.a("number").and.to.be.at.least(1);
                expect(resp.body).to.have.property("label");
            });
        });

        it("GET /api/fiscalyear - Unauthenticated returns 401", () => {
            cy.request({
                method: "GET",
                url: "/api/fiscalyear",
                failOnStatusCode: false,
            }).then((resp) => {
                expect(resp.status).to.equal(401);
            });
        });
    });

    describe("GET /api/payments/family/{id}/list - Data retrieval and formatting", () => {
        it("GET /api/payments/family/1/list - Returns 200 with data array", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/payments/family/1/list",
                null,
                200
            ).then((resp) => {
                expect(resp.body).to.have.property("data");
                expect(resp.body.data).to.be.an("array");
            });
        });

        it("GET /api/payments/family/1/list - Returns properly structured payment objects", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/payments/family/1/list",
                null,
                200
            ).then((resp) => {
                expect(resp.body.data).to.be.an("array");
                
                if (resp.body.data.length > 0) {
                    const payment = resp.body.data[0];
                    expect(payment).to.have.property("FormattedFY");
                    expect(payment).to.have.property("GroupKey");
                    expect(payment).to.have.property("Fund");
                    expect(payment).to.have.property("Date");
                    expect(payment).to.have.property("Amount");
                    // Phase 4: *_formatted siblings must be present
                    expect(payment).to.have.property("Amount_formatted");
                    expect(payment.Amount_formatted).to.be.a("string").and.to.have.length.greaterThan(0);
                    expect(payment).to.have.property("Nondeductible_formatted");
                    expect(payment.Nondeductible_formatted).to.be.a("string");
                    expect(payment).to.have.property("PledgeOrPayment");
                }
            });
        });

        it("GET /api/payments/family/1/list - Fiscal year formatted correctly", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/payments/family/1/list",
                null,
                200
            ).then((resp) => {
                if (resp.body.data.length > 0) {
                    const payment = resp.body.data[0];
                    expect(payment.FormattedFY).to.be.a("string");
                    expect(payment.FormattedFY).to.match(/^\d{4}(\/\d{2})?$/);
                }
            });
        });

        it("GET /api/payments/family/20/list - Works with different family IDs", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/payments/family/20/list",
                null,
                200
            ).then((resp) => {
                expect(resp.body).to.have.property("data");
                expect(resp.body.data).to.be.an("array");
            });
        });
    });
});

// ---------------------------------------------------------------------------
// Regression tests for issue #9615 — anonymous donor (no Family) support
// ---------------------------------------------------------------------------
describe("API Finance Payments - Anonymous donor / no Family (#9615)", () => {
    /**
     * Payload factory for anonymous (no FamilyID) payments.
     * FamilyID is explicitly null — mirrors what the pledge editor now sends
     * when no family is selected.
     */
    const getAnonPayload = (overrides = {}) => ({
        type: "Payment",
        iMethod: "CASH",
        Date: "2025-11-01",
        FamilyID: null,   // ← anonymous / cash donation — no family
        FYID: 29,
        tScanString: "",
        FundSplit: JSON.stringify([
            {
                FundID: "1",
                Amount: 50.00,
                NonDeductible: 0,
                Comment: "anonymous donation #9615",
            },
        ]),
        ...overrides,
    });

    /**
     * Payload factory for payments WITH a family (regression guard).
     */
    const getFamilyPayload = (overrides = {}) => ({
        type: "Payment",
        iMethod: "CASH",
        Date: "2025-11-02",
        FamilyID: "1",
        FYID: 29,
        tScanString: "",
        FundSplit: JSON.stringify([
            {
                FundID: "1",
                Amount: 75.00,
                NonDeductible: 0,
                Comment: "family donation regression #9615",
            },
        ]),
        ...overrides,
    });

    describe("POST /api/payments/pledges — anonymous donor (FamilyID null)", () => {
        it("returns 200 and a GroupKey when FamilyID is null (regression fix for #9615)", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                getAnonPayload(),
                200
            ).then((resp) => {
                expect(resp.body).to.have.property("payment");
                const groupKey = resp.body.groupKey;
                expect(groupKey).to.be.a("string").and.to.have.length.greaterThan(0);
                const payment = resp.body.payment;
                expect(payment).to.have.property("total");
                expect(payment.total).to.be.closeTo(50.00, 0.01);

                // Verify the record was actually persisted by fetching via group key
                cy.makePrivateAdminAPICall(
                    "GET",
                    "/api/payments/pledges/" + groupKey,
                    null,
                    200
                ).then((getResp) => {
                    expect(getResp.body.groupKey).to.equal(groupKey);
                    expect(getResp.body.pledgeOrPayment).to.equal("Payment");
                    expect(getResp.body.funds).to.be.an("array").with.length(1);
                    expect(getResp.body.total).to.be.closeTo(50.00, 0.01);
                    // familyId and familyName should be empty/null for anonymous donations
                    expect(getResp.body.familyId).to.satisfy(
                        (v) => v === null || v === 0 || v === undefined,
                        "familyId should be absent/null/0 for anonymous donations"
                    );

                    // Clean up — delete the anonymous pledge we just created
                    cy.makePrivateAdminAPICall(
                        "DELETE",
                        "/api/payments/" + groupKey,
                        null,
                        200
                    );
                });
            });
        });

        it("saved anonymous record is removed after DELETE (verifies persistence)", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                getAnonPayload({ Date: "2025-11-03" }),
                200
            ).then((createResp) => {
                const groupKey = createResp.body.groupKey;
                expect(groupKey).to.be.a("string").and.to.have.length.greaterThan(0);

                // Verify the record exists before deleting (rules out a false positive 404)
                cy.makePrivateAdminAPICall(
                    "GET",
                    "/api/payments/pledges/" + groupKey,
                    null,
                    200
                ).then(() => {
                    cy.makePrivateAdminAPICall(
                        "DELETE",
                        "/api/payments/" + groupKey,
                        null,
                        200
                    ).then(() => {
                        cy.makePrivateAdminAPICall(
                            "GET",
                            "/api/payments/pledges/" + groupKey,
                            null,
                            404
                        );
                    });
                });
            });
        });

        it("PUT /api/payments/{groupKey} updates anonymous pledge without requiring FamilyID", () => {
            // Create an anonymous pledge first
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                getAnonPayload({ Date: "2025-11-04" }),
                200
            ).then((createResp) => {
                const groupKey = createResp.body.groupKey;

                // Now PUT the same pledge with a different amount — still no FamilyID
                const updatedFundSplit = JSON.stringify([{
                    FundID: "1",
                    Amount: 80.00,
                    NonDeductible: 0,
                    Comment: "updated anon donation #9615",
                }]);
                cy.makePrivateAdminAPICall(
                    "PUT",
                    "/api/payments/" + groupKey,
                    getAnonPayload({
                        Date: "2025-11-04",
                        FundSplit: updatedFundSplit,
                    }),
                    200
                ).then((putResp) => {
                    expect(putResp.body.payment.total).to.be.closeTo(80.00, 0.01);

                    // Clean up
                    cy.makePrivateAdminAPICall(
                        "DELETE",
                        "/api/payments/" + groupKey,
                        null,
                        200
                    );
                });
            });
        });
    });

    describe("POST /api/payments/pledges — payment WITH a Family still works (regression guard)", () => {
        it("returns 200 and a GroupKey when FamilyID is provided (regression guard for #9615)", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                getFamilyPayload(),
                200
            ).then((resp) => {
                expect(resp.body).to.have.property("payment");
                const groupKey = resp.body.groupKey;
                expect(groupKey).to.be.a("string").and.to.have.length.greaterThan(0);
                const payment = resp.body.payment;
                expect(payment.total).to.be.closeTo(75.00, 0.01);

                // Verify family data is returned correctly
                cy.makePrivateAdminAPICall(
                    "GET",
                    "/api/payments/pledges/" + groupKey,
                    null,
                    200
                ).then((getResp) => {
                    expect(getResp.body.familyId).to.equal(1);
                    expect(getResp.body.familyName).to.be.a("string").and.to.have.length.greaterThan(0);

                    // Clean up
                    cy.makePrivateAdminAPICall(
                        "DELETE",
                        "/api/payments/" + groupKey,
                        null,
                        200
                    );
                });
            });
        });
    });
});
}

// finance-payments-groupkey.spec.js
{
// #10725: delete and edit act on every row with a GroupKey, so a pledge and a
// payment must never share one.
describe("Pledge and payment GroupKeys (#10725)", () => {
    const familyId = 9;
    const fundId = "1";
    const createdKeys = [];
    const createdDeposits = [];
    let fyId;

    const fundSplit = (amount) => JSON.stringify([{ FundID: fundId, Amount: amount, NonDeductible: 0, Comment: "" }]);

    const pledgeBody = (date, amount) => ({
        type: "Pledge",
        iMethod: "CASH",
        FamilyID: familyId,
        Date: date,
        FYID: fyId,
        schedule: "Once",
        FundSplit: fundSplit(amount),
    });

    const paymentBody = (date, amount, depositId) => ({
        type: "Payment",
        iMethod: "CASH",
        FamilyID: familyId,
        Date: date,
        FYID: fyId,
        DepositID: depositId,
        FundSplit: fundSplit(amount),
    });

    const groupUrl = (key) => `/api/payments/pledges/${encodeURIComponent(key)}`;
    const writeUrl = (key) => `/api/payments/${encodeURIComponent(key)}`;

    const record = (body) =>
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", body, 200).then((resp) => {
            createdKeys.push(resp.body.groupKey);
            return resp.body.groupKey;
        });

    const openDeposit = () =>
        cy
            .makePrivateAdminAPICall(
                "POST",
                "/api/deposits",
                { depositType: "Bank", depositComment: "GroupKey #10725", depositDate: "2024-05-01" },
                200,
            )
            .then((resp) => {
                createdDeposits.push(resp.body.Id);
                return resp.body.Id;
            });

    const closeDeposit = (depositId) =>
        cy.makePrivateAdminAPICall(
            "POST",
            `/api/deposits/${depositId}`,
            { depositType: "Bank", depositComment: "GroupKey #10725", depositDate: "2024-05-01", depositClosed: true },
            200,
        );

    // The edit page loads the group, then saves with the type it shows.
    const editAsTheEditorDoes = (key, date, amount, depositId, expectedStatus = 200) =>
        cy.makePrivateAdminAPICall("GET", groupUrl(key), null, 200).then(({ body }) => {
            const save = body.pledgeOrPayment === "Payment" ? paymentBody(date, amount, depositId) : pledgeBody(date, amount);
            return cy.makePrivateAdminAPICall("PUT", writeUrl(key), { ...save, type: body.pledgeOrPayment }, expectedStatus);
        });

    before(() => {
        cy.makePrivateAdminAPICall("GET", "/api/fiscalyear?date=2024-05-01", null, 200).then((resp) => {
            fyId = resp.body.fyId;
        });
    });

    after(() => {
        // Reopen first: a payment on a closed deposit cannot be deleted.
        createdDeposits.forEach((id) => cy.reopenDeposit(id, [200, 404, 409]));
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", writeUrl(key), null, [200, 404]));
        createdDeposits.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404]));
    });

    it("gives a cash payment its own key, so deleting it leaves the pledge for the same family, fund and date", () => {
        const date = "2024-05-06";
        openDeposit().then((depositId) => {
            record(pledgeBody(date, 500)).then((pledgeKey) => {
                record(paymentBody(date, 25, depositId)).then((paymentKey) => {
                    expect(paymentKey).to.not.equal(pledgeKey);

                    cy.makePrivateAdminAPICall("GET", groupUrl(paymentKey), null, 200).then(({ body }) => {
                        expect(body.pledgeOrPayment).to.equal("Payment");
                        expect(body.depositId).to.equal(depositId);
                        expect(body.total).to.be.closeTo(25, 0.01);
                    });

                    cy.makePrivateAdminAPICall("DELETE", writeUrl(paymentKey), null, 200);
                    cy.makePrivateAdminAPICall("GET", groupUrl(paymentKey), null, 404);
                    cy.makePrivateAdminAPICall("GET", groupUrl(pledgeKey), null, 200).then(({ body }) => {
                        expect(body.pledgeOrPayment).to.equal("Pledge");
                        expect(body.total).to.be.closeTo(500, 0.01);
                    });
                });
            });
        });
    });

    it("gives two pledges for the same family, fund and date different keys", () => {
        const date = "2024-05-07";
        record(pledgeBody(date, 100)).then((firstKey) => {
            record(pledgeBody(date, 200)).then((secondKey) => {
                expect(secondKey).to.not.equal(firstKey);

                cy.makePrivateAdminAPICall("DELETE", writeUrl(secondKey), null, 200);
                cy.makePrivateAdminAPICall("GET", groupUrl(firstKey), null, 200).then(({ body }) => {
                    expect(body.funds).to.have.length(1);
                    expect(body.total).to.be.closeTo(100, 0.01);
                });
            });
        });
    });

    it("keeps an edited payment a payment in its deposit and leaves the pledge alone", () => {
        const date = "2024-05-08";
        openDeposit().then((depositId) => {
            record(pledgeBody(date, 1200)).then((pledgeKey) => {
                record(paymentBody(date, 100, depositId)).then((paymentKey) => {
                    editAsTheEditorDoes(paymentKey, date, 150, depositId);

                    cy.makePrivateAdminAPICall("GET", groupUrl(paymentKey), null, 200).then(({ body }) => {
                        expect(body.pledgeOrPayment).to.equal("Payment");
                        expect(body.depositId).to.equal(depositId);
                        expect(body.total).to.be.closeTo(150, 0.01);
                    });
                    cy.makePrivateAdminAPICall("GET", groupUrl(pledgeKey), null, 200).then(({ body }) => {
                        expect(body.pledgeOrPayment).to.equal("Pledge");
                        expect(body.total).to.be.closeTo(1200, 0.01);
                    });
                });
            });
        });
    });

    it("leaves a payment in a closed deposit when the pledge is edited, and refuses to edit the payment", () => {
        const date = "2024-05-09";
        openDeposit().then((depositId) => {
            record(pledgeBody(date, 600)).then((pledgeKey) => {
                record(paymentBody(date, 40, depositId)).then((paymentKey) => {
                    closeDeposit(depositId);

                    editAsTheEditorDoes(pledgeKey, date, 700, depositId);
                    editAsTheEditorDoes(paymentKey, date, 45, depositId, 409);

                    cy.makePrivateAdminAPICall("GET", groupUrl(paymentKey), null, 200).then(({ body }) => {
                        expect(body.pledgeOrPayment).to.equal("Payment");
                        expect(body.depositId).to.equal(depositId);
                        expect(body.total).to.be.closeTo(40, 0.01);
                    });
                    cy.makePrivateAdminAPICall("GET", groupUrl(pledgeKey), null, 200).then(({ body }) => {
                        expect(body.total).to.be.closeTo(700, 0.01);
                    });
                });
            });
        });
    });
});

describe("Clearing a payment's problem flag (#14800)", () => {
    const date = "2024-06-10";
    const keys = [];
    let depositId;
    let flaggedKey;
    let flaggedFund;

    const clearUrl = (key) => `/api/payments/${encodeURIComponent(key)}/problem/clear`;
    const pay = (checkNo, split, extra = {}) =>
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment", iMethod: "CHECK", iCheckNo: checkNo, FamilyID: "1", Date: date, FYID: 29,
            FundSplit: JSON.stringify(split.map(([FundID, Amount]) => ({ FundID, Amount, NonDeductible: 0, Comment: "" }))),
            ...extra,
        }, 200).then(({ body }) => {
            keys.push(body.groupKey);
            return body.groupKey;
        });

    before(() => {
        const run = `${Date.now()}`.slice(-6);
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: `Problem clear ${run}`, depositDate: date }, 200).then(({ body }) => {
            depositId = body.Id;
            pay(`61${run}`, [["1", 60], ["2", 40]], { DepositID: depositId }).then((key) => {
                flaggedKey = key;
                flagFundRow(key, 2);
            });
        });
        cy.then(() => {
            cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${encodeURIComponent(flaggedKey)}`, null, 200).then(({ body }) => {
                expect(body.problem).to.equal(true);
                expect(body.funds.map((fund) => fund.problem)).to.deep.equal([false, true]);
                flaggedFund = body.funds[1].fundName;
            });
            cy.makePrivateAdminAPICall("POST", `/api/deposits/${depositId}`, {
                depositType: "Bank", depositComment: "Problem clear", depositDate: date, depositClosed: true,
            }, 200);
        });
    });

    after(() => {
        cy.then(() => depositId && cy.reopenDeposit(depositId, [200, 409]));
        cy.then(() => keys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404])));
        cy.then(() => depositId && cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, [200, 404]));
    });

    it("refuses a missing, blank or overlong note, an unknown payment and a payment that is not flagged", () => {
        cy.makePrivateAdminAPICall("POST", clearUrl(flaggedKey), {}, 400).its("body.message").should("equal", "Enter what you checked before clearing the problem flag.");
        cy.makePrivateAdminAPICall("POST", clearUrl(flaggedKey), { note: " \u00a0 " }, 400);
        cy.makePrivateAdminAPICall("POST", clearUrl(flaggedKey), { note: "a".repeat(201) }, 400).its("body.message").should("equal", "The note must be 200 characters or fewer.");
        cy.makePrivateAdminAPICall("POST", clearUrl("no-such-payment"), { note: "Checked" }, 404);
        pay(`62${Date.now()}`.slice(0, 8), [["1", 15]]).then((key) => {
            cy.makePrivateAdminAPICall("POST", clearUrl(key), { note: "Checked" }, 409).its("body.message").should("equal", "This payment is not flagged as a problem.");
        });
        cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${encodeURIComponent(flaggedKey)}`, null, 200).its("body.problem").should("equal", true);
    });

    it("clears every fund row of a payment on a closed deposit and records who cleared it and why", () => {
        cy.makePrivateAdminAPICall("POST", clearUrl(flaggedKey), { note: "Matched the bank statement" }, 200).then(({ body }) => {
            expect(body.problem).to.equal(false);
            expect(body.funds.map((fund) => fund.problem)).to.deep.equal([false, false]);
            expect(body.total).to.be.closeTo(100, 0.01);
            expect(body.depositId).to.equal(depositId);
        });
        cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${encodeURIComponent(flaggedKey)}/history`, null, 200).then(({ body: { history } }) => {
            const clears = history.filter((entry) => entry.action === "payment.problem-clear");
            expect(clears).to.have.length(1);
            expect(clears[0].actor.id).to.equal(1);
            expect(clears[0].before).to.deep.equal({ problem: true, flaggedFunds: [flaggedFund] });
            expect(clears[0].after).to.deep.equal({ problem: false, note: "Matched the bank statement" });
        });
        cy.makePrivateAdminAPICall("POST", clearUrl(flaggedKey), { note: "Again" }, 409);
    });
});
}
