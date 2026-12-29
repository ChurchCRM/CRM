/// <reference types="cypress" />

describe("Finance audit log: who changed a pledge or payment, and from what", () => {
    const date = "2024-07-08";
    let fyId;
    const groupKeys = [];
    const depositIds = [];

    const body = (type, amount, extra = {}) => ({
        type,
        iMethod: "CASH",
        FamilyID: 9,
        Date: date,
        FYID: fyId,
        schedule: "Once",
        FundSplit: JSON.stringify([{ FundID: "2", Amount: amount, NonDeductible: 0, Comment: "" }]),
        ...extra,
    });
    const historyUrl = (key) => `/api/payments/pledges/${encodeURIComponent(key)}/history`;
    const writeUrl = (key) => `/api/payments/${encodeURIComponent(key)}`;

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then((resp) => {
            fyId = resp.body.fyId;
        });
    });

    after(() => {
        groupKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", writeUrl(key), null, [200, 404]));
        depositIds.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404]));
    });

    it("keeps a pledge's create, edit and delete, with the amounts before and after, after the pledge is gone", () => {
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", body("Pledge", 300), 200).then(({ body: created }) => {
            const key = created.groupKey;
            groupKeys.push(key);

            cy.makePrivateAdminAPICall("PUT", writeUrl(key), body("Pledge", 450), 200);
            cy.makePrivateAdminAPICall("DELETE", writeUrl(key), null, 200);
            cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${encodeURIComponent(key)}`, null, 404);

            cy.makePrivateAdminAPICall("GET", historyUrl(key), null, 200).then(({ body: { history } }) => {
                expect(history.map((entry) => entry.action)).to.deep.equal(["pledge.create", "pledge.update", "pledge.delete"]);
                const [create, update, remove] = history;

                expect(create.before).to.equal(null);
                expect(create.after[0]).to.include({ type: "Pledge", familyId: 9, fundId: 2, amount: 300, date });
                expect(create.after[0]).to.include({ installmentAmount: null, firstInstallment: null, lastInstallment: null });
                expect(update.before[0].amount).to.equal(300);
                expect(update.after[0].amount).to.equal(450);
                expect(remove.before[0].amount).to.equal(450);
                expect(remove.after).to.equal(null);

                history.forEach((entry) => {
                    expect(entry.actor.id).to.equal(1);
                    expect(entry.actor.name).to.be.a("string").and.not.equal("");
                });
            });
        });
    });

    it("keeps a recurring pledge's installment terms", () => {
        const recurring = body("Pledge", 100, {
            schedule: "Monthly",
            amountBasis: "installment",
            firstInstallment: "2024-07-08",
            lastInstallment: "2024-12-08",
        });
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", recurring, 200).then(({ body: created }) => {
            groupKeys.push(created.groupKey);
            cy.makePrivateAdminAPICall("GET", historyUrl(created.groupKey), null, 200).then(({ body: { history } }) => {
                expect(history[0].after[0]).to.include({
                    installmentAmount: 100,
                    firstInstallment: "2024-07-08",
                    lastInstallment: "2024-12-08",
                });
            });
        });
    });

    it("records a payment under its own type", () => {
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: "Audit", depositDate: date }, 200).then(
            ({ body: deposit }) => {
                depositIds.push(deposit.Id);
                cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", body("Payment", 25, { DepositID: deposit.Id }), 200).then(
                    ({ body: created }) => {
                        groupKeys.push(created.groupKey);
                        cy.makePrivateAdminAPICall("GET", historyUrl(created.groupKey), null, 200).then(({ body: { history } }) => {
                            expect(history).to.have.length(1);
                            expect(history[0].action).to.equal("payment.create");
                            expect(history[0].after[0]).to.include({ type: "Payment", depositId: deposit.Id, amount: 25 });
                        });
                    },
                );
            },
        );
    });

    it("records each payment removed with its deposit", () => {
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: "Audit", depositDate: date }, 200).then(
            ({ body: deposit }) => {
                depositIds.push(deposit.Id);
                [40, 60].forEach((amount) => {
                    const payment = body("Payment", amount, { DepositID: deposit.Id });
                    cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", payment, 200).then(({ body: created }) => {
                        groupKeys.push(created.groupKey);
                        cy.wrap({ key: created.groupKey, amount }).as(`payment${amount}`);
                    });
                });
                cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${deposit.Id}`, null, 200);

                [40, 60].forEach((expected) => {
                    cy.get(`@payment${expected}`).then(({ key, amount }) => {
                        cy.makePrivateAdminAPICall("GET", historyUrl(key), null, 200).then(({ body: { history } }) => {
                            expect(history.map((entry) => entry.action)).to.deep.equal(["payment.create", "payment.delete"]);
                            const remove = history[1];
                            expect(remove.before).to.have.length(1);
                            expect(remove.before[0]).to.include({ type: "Payment", depositId: deposit.Id, amount });
                            expect(remove.after).to.equal(null);
                            expect(remove.actor.id).to.equal(1);
                        });
                    });
                });
            },
        );
    });

    it("keeps a multi-fund payment's delete event when its deposit is deleted", () => {
        // Create a deposit to hold the payment
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: "Multi-fund test", depositDate: date }, 200).then(
            ({ body: deposit }) => {
                depositIds.push(deposit.Id);

                // Create a payment split across two funds
                const multiFundSplit = JSON.stringify([
                    { FundID: "1", Amount: 50, NonDeductible: 0, Comment: "" },
                    { FundID: "2", Amount: 75, NonDeductible: 0, Comment: "" },
                ]);
                const multiFundBody = {
                    type: "Payment",
                    iMethod: "CASH",
                    FamilyID: 9,
                    Date: date,
                    FYID: fyId,
                    schedule: "Once",
                    FundSplit: multiFundSplit,
                    DepositID: deposit.Id,
                };

                cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", multiFundBody, 200).then(({ body: created }) => {
                    const key = created.groupKey;
                    groupKeys.push(key);

                    // Delete the deposit (which removes the payment)
                    cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${deposit.Id}`, null, 200);

                    // Verify the payment group is gone
                    cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${encodeURIComponent(key)}`, null, 404);

                    // Read the payment group's history
                    cy.makePrivateAdminAPICall("GET", historyUrl(key), null, 200).then(({ body: { history } }) => {
                        // Filter for payment.delete events only
                        const deleteEvents = history.filter((entry) => entry.action === "payment.delete");
                        expect(deleteEvents).to.have.length(1);
                        const remove = deleteEvents[0];

                        // Verify the before field includes both fund rows with original amounts and deposit ID
                        expect(remove.before).to.have.length(2);
                        expect(remove.before[0]).to.include({ fundId: 1, amount: 50 });
                        expect(remove.before[1]).to.include({ fundId: 2, amount: 75 });
                        expect(remove.before[0]).to.include({ depositId: deposit.Id });
                        expect(remove.before[1]).to.include({ depositId: deposit.Id });

                        // Verify no after field
                        expect(remove.after).to.equal(null);
                    });
                });
            },
        );
    });

    it("answers 404 for a group with no history and 403 to a user without Finance", () => {
        cy.makePrivateAdminAPICall("GET", historyUrl("cash|0|0|1|1999-01-01"), null, 404);
        cy.makePrivateNoFinanceAPICall("GET", historyUrl("cash|0|0|1|1999-01-01"), null, 403);
    });
});
