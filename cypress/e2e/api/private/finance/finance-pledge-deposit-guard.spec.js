/// <reference types="cypress" />

describe("A pledge is never money on a deposit", () => {
    const familyId = 9;
    const date = "2024-06-03";
    const createdKeys = [];
    const createdDeposits = [];
    let fyId;

    const fundSplit = (amount) => JSON.stringify([{ FundID: "1", Amount: amount, NonDeductible: 0, Comment: "" }]);

    const body = (type, amount, depositId = null) => ({
        type,
        iMethod: "CASH",
        FamilyID: familyId,
        Date: date,
        FYID: fyId,
        schedule: "Once",
        DepositID: depositId,
        FundSplit: fundSplit(amount),
    });

    const record = (type, amount, depositId) =>
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", body(type, amount, depositId), 200).then((resp) => {
            createdKeys.push(resp.body.groupKey);
            return resp.body.groupKey;
        });

    const openDeposit = (comment) =>
        cy
            .makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: comment, depositDate: date }, 200)
            .then((resp) => {
                createdDeposits.push(resp.body.Id);
                return resp.body.Id;
            });

    // Only an API call made before the guard could write this row.
    const forceOntoDeposit = (groupKey, depositId) =>
        cy.dbQuery("UPDATE pledge_plg SET plg_depID = ? WHERE plg_GroupKey = ?", [depositId, groupKey]);

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then((resp) => {
            fyId = resp.body.fyId;
        });
    });

    after(() => {
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
        createdDeposits.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404]));
    });

    it("refuses a pledge sent with a deposit on both create routes", () => {
        openDeposit("Pledge guard: refuse").then((depositId) => {
            cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", body("Pledge", 517, depositId), 400).then((resp) => {
                expect(resp.body.message).to.equal("A pledge cannot be added to a deposit.");
            });
            cy.makePrivateAdminAPICall("POST", "/api/payments/", body("Pledge", 517, depositId), 400);
            cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}/pledges`, null, 200).then((resp) => {
                expect(resp.body).to.have.length(0);
            });
        });
    });

    it("refuses to move a pledge onto a deposit on update, and keeps the stored group", () => {
        record("Pledge", 519).then((pledgeKey) => {
            openDeposit("Pledge guard: update").then((depositId) => {
                cy.makePrivateAdminAPICall("PUT", `/api/payments/${encodeURIComponent(pledgeKey)}`, body("Pledge", 600, depositId), 400).then((resp) => {
                    expect(resp.body.message).to.equal("A pledge cannot be added to a deposit.");
                });
                cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${encodeURIComponent(pledgeKey)}`, null, 200).then((resp) => {
                    expect(resp.body.pledgeOrPayment).to.equal("Pledge");
                    expect(resp.body.depositId).to.equal(null);
                    expect(resp.body.total).to.be.closeTo(519, 0.01);
                });
                cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}/pledges`, null, 200).its("body").should("have.length", 0);
            });
        });
    });

    it("finds a payment by check number and leaves out a pledge with the same number", () => {
        const checkNo = String(800000000 + (Date.now() % 100000000));
        const check = (type, amount, depositId, fields = {}) =>
            cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", { ...body(type, amount, depositId), iMethod: "CHECK", iCheckNo: checkNo, ...fields }, 200).then((resp) => {
                createdKeys.push(resp.body.groupKey);
            });
        openDeposit("Pledge guard: check search").then((depositId) => {
            check("Payment", 41, depositId);
            check("Pledge", 520, null, { Date: "2024-06-04" });
            cy.makePrivateAdminAPICall("GET", `/api/search/${checkNo}`, null, 200).then((resp) => {
                const payments = resp.body.find((group) => group.text?.startsWith("Payments"));
                expect(payments, "payment search results").to.not.equal(undefined);
                expect(payments.children.map((result) => result.text)).to.deep.equal([`Check ${checkNo} on Deposit ${depositId}`]);
            });
        });
    });

    it("leaves a legacy pledge on a deposit out of its total, fund totals, OFX, CSV and search", () => {
        openDeposit("Pledge guard: totals").then((depositId) => {
            record("Payment", 40, depositId);
            record("Pledge", 517).then((pledgeKey) => {
                forceOntoDeposit(pledgeKey, depositId);

                cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}`, null, 200).then((resp) => {
                    expect(Number(resp.body.totalAmount)).to.be.closeTo(40, 0.01);
                });
                cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}/ofx`, null, 200).then((resp) => {
                    expect(resp.body.content).to.include("<TRNAMT>40.00");
                    const amounts = [...resp.body.content.matchAll(/<TRNAMT>([^<\s]+)/g)].map((match) => Number(match[1]));
                    expect(amounts).to.deep.equal([40]);
                });
                cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}/csv`, null, 200).then((resp) => {
                    expect(resp.body).to.include("40");
                    const fields = resp.body.split(/\r?\n/).flatMap((line) => line.split(",").map((field) => Number(field.replace(/"/g, "").trim())));
                    expect(fields).to.not.include(517);
                });
                cy.makePrivateAdminAPICall("GET", "/api/search/516-518", null, 200).then((resp) => {
                    const payments = resp.body.find((group) => group.text?.startsWith("Payments"));
                    expect(payments, "payment search results").to.equal(undefined);
                });
            });
        });
    });

    it("treats a deposit holding only a legacy pledge as empty, and keeps the pledge when the deposit is deleted", () => {
        openDeposit("Pledge guard: empty").then((depositId) => {
            record("Pledge", 518).then((pledgeKey) => {
                forceOntoDeposit(pledgeKey, depositId);

                cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}/pdf`, null, 404).then((resp) => {
                    expect(resp.body.message).to.equal("No Payments on this Deposit");
                });
                cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}/ofx`, null, 404);

                cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, 200);
                cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${encodeURIComponent(pledgeKey)}`, null, 200).then((resp) => {
                    expect(resp.body.pledgeOrPayment).to.equal("Pledge");
                    expect(resp.body.depositId).to.equal(null);
                    expect(resp.body.total).to.be.closeTo(518, 0.01);
                });
            });
        });
    });

    it("refuses a payment sent to a deposit that no longer exists", () => {
        openDeposit("Pledge guard: gone").then((depositId) => {
            cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, 200);
            cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", body("Payment", 41, depositId), 400).then((resp) => {
                expect(resp.body.message).to.equal("Deposit not found");
            });
        });
    });

    it("cleans up legacy denomination counts when deleting an open deposit", () => {
        openDeposit("Pledge guard: cash counts").then((depositId) => {
            record("Payment", 40, depositId).then((paymentKey) => {
                cy.dbQuery(
                    "INSERT INTO pledge_denominations_pdem (pdem_plg_GroupKey, plg_depID, pdem_denominationID, pdem_denominationQuantity) VALUES (?, ?, 1, 2)",
                    [paymentKey, depositId],
                ).its("error").should("be.null");
                cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, 200);
                cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${encodeURIComponent(paymentKey)}`, null, 404);
            });
        });
    });
});
