/// <reference types="cypress" />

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
