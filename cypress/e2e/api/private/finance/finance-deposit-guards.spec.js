/// <reference types="cypress" />

// finance-closed-deposit-guards.spec.js
{
// A closed deposit is final: its payments can no longer be added or deleted
// through the API. Editing was already refused; create and delete now match.
describe("Payments on a closed deposit cannot be added or deleted", () => {
    const familyId = 9;
    const fundId = "1";
    const createdKeys = [];
    const createdDeposits = [];
    let fyId;

    const fundSplit = (amount, comment = "") =>
        JSON.stringify([{ FundID: fundId, Amount: amount, NonDeductible: 0, Comment: comment }]);

    const paymentBody = (date, amount, depositId, comment = "") => ({
        type: "Payment",
        iMethod: "CASH",
        FamilyID: familyId,
        Date: date,
        FYID: fyId,
        DepositID: depositId,
        FundSplit: fundSplit(amount, comment),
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
                { depositType: "Bank", depositComment: "Closed deposit guards", depositDate: "2024-07-01" },
                200,
            )
            .then((resp) => {
                createdDeposits.push(resp.body.Id);
                return resp.body.Id;
            });

    const saveDeposit = (depositId, closed, expectedStatus = 200) =>
        cy.makePrivateAdminAPICall(
            "POST",
            `/api/deposits/${depositId}`,
            { depositType: "Bank", depositComment: "Closed deposit guards", depositDate: "2024-07-01", depositClosed: closed },
            expectedStatus,
        );

    const closeDeposit = (depositId) => saveDeposit(depositId, true);

    const familyRowsWithComment = (marker) =>
        cy
            .makePrivateAdminAPICall("GET", `/api/payments/family/${familyId}/list?fyid=0`, null, 200)
            .then((resp) => resp.body.data.filter((row) => row.Comment === marker));

    before(() => {
        cy.makePrivateAdminAPICall("GET", "/api/fiscalyear?date=2024-07-01", null, 200).then((resp) => {
            fyId = resp.body.fyId;
        });
    });

    after(() => {
        // Reopen first: a payment on a closed deposit cannot be deleted.
        createdDeposits.forEach((id) => cy.reopenDeposit(id, [200, 404, 409]));
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", writeUrl(key), null, [200, 404]));
        createdDeposits.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404]));
    });

    it("refuses to delete a payment group once its deposit is closed, and the rows stay", () => {
        const date = "2024-07-02";
        openDeposit().then((depositId) => {
            record(paymentBody(date, 25, depositId)).then((paymentKey) => {
                closeDeposit(depositId);

                cy.makePrivateAdminAPICall("DELETE", writeUrl(paymentKey), null, 409).then((resp) => {
                    expect(resp.body.message).to.equal("Cannot delete a payment from a closed deposit");
                });
                cy.makePrivateAdminAPICall("GET", groupUrl(paymentKey), null, 200).then(({ body }) => {
                    expect(body.pledgeOrPayment).to.equal("Payment");
                    expect(body.depositId).to.equal(depositId);
                    expect(body.total).to.be.closeTo(25, 0.01);
                });
            });
        });
    });

    it("still deletes a payment group in an open deposit", () => {
        const date = "2024-07-03";
        openDeposit().then((depositId) => {
            record(paymentBody(date, 30, depositId)).then((paymentKey) => {
                cy.makePrivateAdminAPICall("DELETE", writeUrl(paymentKey), null, 200);
                cy.makePrivateAdminAPICall("GET", groupUrl(paymentKey), null, 404);
            });
        });
    });

    it("refuses to delete a closed deposit, and the deposit and its payments stay", () => {
        const date = "2024-07-07";
        openDeposit().then((depositId) => {
            record(paymentBody(date, 35, depositId)).then((paymentKey) => {
                closeDeposit(depositId);

                cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, 409).then((resp) => {
                    expect(resp.body.message).to.equal("Cannot delete a closed deposit");
                });
                cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}`, null, 200).then(({ body }) => {
                    expect(body.Closed).to.be.oneOf([true, 1, "1"]);
                });
                cy.makePrivateAdminAPICall("GET", groupUrl(paymentKey), null, 200).then(({ body }) => {
                    expect(body.depositId).to.equal(depositId);
                    expect(body.total).to.be.closeTo(35, 0.01);
                });
            });
        });
    });

    it("refuses to delete an empty closed deposit", () => {
        openDeposit().then((depositId) => {
            closeDeposit(depositId);

            cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, 409).then((resp) => {
                expect(resp.body.message).to.equal("Cannot delete a closed deposit");
            });
            cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}`, null, 200);
        });
    });

    it("reopens a closed deposit only through the reopen action, and only with a reason", () => {
        openDeposit().then((depositId) => {
            const reopenUrl = `/api/deposits/${depositId}/reopen`;
            closeDeposit(depositId);

            saveDeposit(depositId, false, 409).its("body.message").should("contain", "Reopen it with a reason");
            cy.makePrivateAdminAPICall("POST", reopenUrl, { reason: "   " }, 400);
            cy.makePrivateAdminAPICall("POST", reopenUrl, { reason: "\u00A0\u3000\uFEFF" }, 400);
            cy.makePrivateAdminAPICall("POST", reopenUrl, {}, 400);
            cy.makePrivateNoFinanceAPICall("POST", reopenUrl, { reason: "No finance access" }, 403);
            cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}`, null, 200).its("body.Closed").should("be.oneOf", [true, 1, "1"]);

            cy.reopenDeposit(depositId).its("body.Closed").should("be.oneOf", [false, 0, "0"]);
            cy.reopenDeposit(depositId, 409).its("body.message").should("equal", "This deposit is already open.");
        });
    });

    it("keeps a closed deposit closed when a save leaves out depositClosed", () => {
        openDeposit().then((depositId) => {
            closeDeposit(depositId);
            cy.makePrivateAdminAPICall("POST", `/api/deposits/${depositId}`, { depositType: "Bank", depositComment: "Comment edited while closed", depositDate: "2024-07-01" }, 200);
            cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}`, null, 200).then(({ body }) => {
                expect(body.Closed).to.be.oneOf([true, 1, "1"]);
                expect(body.Comment).to.equal("Comment edited while closed");
            });
        });
    });

    it("deletes a deposit and its payments again once the deposit is reopened", () => {
        const date = "2024-07-08";
        openDeposit().then((depositId) => {
            record(paymentBody(date, 40, depositId)).then((paymentKey) => {
                closeDeposit(depositId);
                cy.reopenDeposit(depositId);

                cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, 200).then(() => {
                    createdDeposits.splice(createdDeposits.indexOf(depositId), 1);
                });
                cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}`, null, 404);
                cy.makePrivateAdminAPICall("GET", groupUrl(paymentKey), null, 404);
            });
        });
    });

    it("refuses a new payment into a closed deposit on POST /api/payments/ and writes no rows", () => {
        const date = "2024-07-04";
        const marker = `closed deposit create ${Date.now()}`;
        openDeposit().then((depositId) => {
            closeDeposit(depositId);

            cy.makePrivateAdminAPICall("POST", "/api/payments/", paymentBody(date, 45, depositId, marker), 409).then((resp) => {
                expect(resp.body.message).to.equal("Cannot add a payment to a closed deposit");
            });
            cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}/payments`, null, 200)
                .its("body")
                .should("have.length", 0);
            familyRowsWithComment(marker).should("have.length", 0);
        });
    });

    it("refuses a new payment into a closed deposit on POST /api/payments/pledges and writes no rows", () => {
        const date = "2024-07-05";
        const marker = `closed deposit pledges ${Date.now()}`;
        openDeposit().then((depositId) => {
            closeDeposit(depositId);

            cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", paymentBody(date, 50, depositId, marker), 409).then((resp) => {
                expect(resp.body.message).to.equal("Cannot add a payment to a closed deposit");
            });
            cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}/payments`, null, 200)
                .its("body")
                .should("have.length", 0);
            familyRowsWithComment(marker).should("have.length", 0);
        });
    });

    it("still creates a payment into an open deposit on POST /api/payments/", () => {
        const date = "2024-07-06";
        openDeposit().then((depositId) => {
            cy.makePrivateAdminAPICall("POST", "/api/payments/", paymentBody(date, 55, depositId), 200).then((resp) => {
                const payment = typeof resp.body.payment === "string" ? JSON.parse(resp.body.payment) : resp.body.payment;
                if (payment && payment.GroupKey) {
                    createdKeys.push(payment.GroupKey);
                }
            });
            cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}/payments`, null, 200)
                .its("body")
                .should("have.length", 1);
        });
    });

    it("refuses to move a payment into a closed deposit, and both deposits keep their totals", () => {
        const date = "2024-07-09";
        const depositTotal = (depositId) =>
            cy
                .makePrivateAdminAPICall("GET", `/api/deposits/${depositId}/payments`, null, 200)
                .then(({ body }) => body.reduce((sum, row) => sum + Number(row.sumAmount), 0));
        openDeposit().then((sourceId) => {
            openDeposit().then((destinationId) => {
                record(paymentBody(date, 60, sourceId)).then((paymentKey) => {
                    closeDeposit(destinationId);

                    cy.makePrivateAdminAPICall("PUT", writeUrl(paymentKey), paymentBody(date, 60, destinationId), 409).then((resp) => {
                        expect(resp.body.message).to.equal("Cannot add a payment to a closed deposit");
                    });
                    cy.makePrivateAdminAPICall("GET", groupUrl(paymentKey), null, 200).its("body.depositId").should("equal", sourceId);
                    depositTotal(sourceId).should("be.closeTo", 60, 0.01);
                    depositTotal(destinationId).should("equal", 0);

                    cy.reopenDeposit(destinationId);
                    cy.makePrivateAdminAPICall("PUT", writeUrl(paymentKey), paymentBody(date, 60, destinationId), 200);
                    cy.makePrivateAdminAPICall("GET", groupUrl(paymentKey), null, 200).its("body.depositId").should("equal", destinationId);
                    depositTotal(sourceId).should("equal", 0);
                    depositTotal(destinationId).should("be.closeTo", 60, 0.01);
                });
            });
        });
    });
});
}

// finance-pledge-deposit-guard.spec.js
{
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
}
