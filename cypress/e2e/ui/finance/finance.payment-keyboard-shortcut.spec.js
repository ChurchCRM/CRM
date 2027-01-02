/// <reference types="cypress" />

describe("Payment editor Ctrl+Enter shortcut (#8942)", { defaultCommandTimeout: 30000 }, () => {
    beforeEach(() => {
        cy.setupAdminSession();
        cy.intercept("POST", "**/api/payments/pledges").as("submitPayment");
        cy.intercept("POST", "**/api/deposits").as("createDeposit");

        cy.visit("/finance/deposit/search");
        cy.get("[data-bs-target='#newDepositModal']").click();
        cy.get("#depositComment").type(`Shortcut deposit ${Date.now()}`);
        cy.get("#addNewDeposit").click();
        cy.wait("@createDeposit").its("response.statusCode").should("eq", 200);
        cy.location("pathname").should("match", /\/finance\/deposit\/\d+$/);
        cy.location("pathname").then((pathname) => {
            cy.wrap(pathname.split("/").pop()).as("depositId");
        });

        cy.get(".btn-success").click();
        cy.location("pathname").should("include", "/finance/payment/new");
        cy.get("#FamilyName-ts-control").should("exist");
        cy.get(".fund-amount").first().should("be.visible");
    });

    afterEach(() => {
        cy.get("@depositId").then((depositId) => {
            cy.request({ method: "DELETE", url: `/api/deposits/${depositId}`, failOnStatusCode: false })
                .its("status").should("be.oneOf", [200, 404]);
        });
    });

    function fillCashPayment(amount) {
        cy.get("#Method").select("CASH");
        cy.get("#FamilyID").invoke("val", "1");
        cy.get(".fund-select").first().select(1);
        cy.get(".fund-amount").first().clear().type(amount);
    }

    it("focuses the family field on a new payment", () => {
        cy.get("#FamilyName-ts-control").should("have.focus");
    });

    it("Ctrl+Enter saves and opens a fresh form on the same deposit", () => {
        const paymentDate = "2025-02-12";
        cy.intercept("GET", "**/api/fiscalyear?date=" + paymentDate).as("resolveFiscalYear");
        fillCashPayment("123");
        cy.get("#Date").clear().type(paymentDate).trigger("change");
        cy.wait("@resolveFiscalYear").its("response.statusCode").should("eq", 200);
        cy.get(".fund-amount").first().type("{ctrl}{enter}");

        cy.wait("@submitPayment").its("response.statusCode").should("eq", 200);
        cy.get("@depositId").then((depositId) => {
            cy.location("search").should("include", `depositId=${depositId}`);
        });
        cy.location("pathname").should("include", "/finance/payment/new");
        cy.get(".fund-amount").first().should("have.value", "");
        cy.wait("@resolveFiscalYear").its("response.body.fyId").then((fyId) => {
            cy.get("#FYID").should("have.value", String(fyId));
        });
        cy.get("#Date").should("have.value", paymentDate);
        cy.get("#Method").should("have.value", "CASH");
        cy.get("#checkNumberGroup").should("not.be.visible");
        cy.get("#FamilyName-ts-control").should("have.focus");
    });

    it("Cmd+Enter pressed twice posts the payment once", () => {
        fillCashPayment("45");
        cy.get(".fund-amount").first().type("{meta}{enter}{enter}");

        cy.wait("@submitPayment");
        cy.get("#saveAndAddBtn").should("be.disabled");
        cy.get("@submitPayment.all").should("have.length", 1);
    });

    it("Ctrl+Enter waits for the restored date's fiscal year before saving", () => {
        let originalDate;
        let originalFiscalYear;
        cy.get("#Date").invoke("val").then((value) => { originalDate = value; });
        cy.get("#FYID").invoke("val").then((value) => { originalFiscalYear = value; });
        let releaseLookup;
        const lookupReady = new Promise((resolve) => { releaseLookup = resolve; });
        cy.intercept("GET", "**/api/fiscalyear?date=2025-02-12", (req) =>
            lookupReady.then(() => req.reply({ body: { fyId: 29 } })),
        ).as("restoredFiscalYear");
        cy.get("@depositId").then((depositId) => {
            cy.visit(`/finance/payment/new?depositId=${depositId}`, {
                onBeforeLoad(win) {
                    win.sessionStorage.setItem(`churchcrm_deposit_payment_defaults_${depositId}`,
                        JSON.stringify({ date: "2025-02-12", method: "CASH" }));
                },
            });
        });
        cy.get("#FamilyName-ts-control").should("exist");
        cy.get("#Date").should(($date) => { expect($date.val()).to.eq(originalDate); });
        cy.get("#FYID").should(($fy) => { expect($fy.val()).to.eq(originalFiscalYear); });
        fillCashPayment("23");
        cy.get(".fund-amount").first().type("{ctrl}{enter}");
        cy.get("#saveAndAddBtn").should("be.disabled");
        cy.get("@submitPayment.all").should("have.length", 0);
        cy.then(() => releaseLookup());
        cy.wait("@submitPayment").then(({ request, response }) => {
            expect(response.statusCode).to.eq(200);
            expect(request.body.Date).to.eq("2025-02-12");
            expect(request.body.FYID).to.eq(29);
        });
        cy.location("pathname").should("include", "/finance/payment/new");
        cy.get(".fund-amount").first().should("have.value", "");
    });

    it("Save preserves the server date and fiscal year when restoration fails", () => {
        let originalDate;
        let originalFiscalYear;
        cy.get("#Date").invoke("val").then((value) => { originalDate = value; });
        cy.get("#FYID").invoke("val").then((value) => { originalFiscalYear = value; });
        cy.intercept("GET", "**/api/fiscalyear?date=2025-02-12", { statusCode: 503 }).as("failedFiscalYear");
        cy.get("@depositId").then((depositId) => {
            cy.visit(`/finance/payment/new?depositId=${depositId}`, {
                onBeforeLoad(win) {
                    win.sessionStorage.setItem(`churchcrm_deposit_payment_defaults_${depositId}`,
                        JSON.stringify({ date: "2025-02-12", method: "CASH" }));
                },
            });
        });
        cy.get("#FamilyName-ts-control").should("exist");
        cy.wait("@failedFiscalYear");
        cy.get("#Date").should(($date) => { expect($date.val()).to.eq(originalDate); });
        cy.get("#FYID").should(($fy) => { expect($fy.val()).to.eq(originalFiscalYear); });
        cy.get("@submitPayment.all").should("have.length", 0);
        fillCashPayment("24");
        cy.get("#savePledgeBtn").click();
        cy.wait("@submitPayment").then(({ request, response }) => {
            expect(response.statusCode).to.eq(200);
            expect(request.body.Date).to.eq(originalDate);
            expect(request.body.FYID).to.eq(Number(originalFiscalYear));
        });
        cy.location("pathname").should("match", /\/finance\/payment\/[^/]+$/);
    });

    it("does nothing on plain Enter", () => {
        fillCashPayment("67");
        cy.get(".fund-amount").first().type("{enter}");

        cy.get("#saveAndAddBtn").should("not.be.disabled");
        cy.get("@submitPayment.all").should("have.length", 0);
    });



    context("keep amount and fund (#14679)", () => {
        it("leaves the checkbox unchecked by default", () => {
            cy.get("#keepAmountAndFund")
                .should("be.visible")
                .and("not.be.checked");
        });

        it("retains multiple fund allocations and resets giver and check number", () => {
            cy.get("#Method").select("CHECK");
            cy.get("#FamilyID").invoke("val", "1");
            cy.get("#CheckNo").type("12345");

            cy.get(".fund-select").first().select(1);
            cy.get(".fund-amount").first().type("50");
            cy.get(".fund-comment").first().type("Previous payment");

            cy.get("#addFundRow").click();
            cy.get(".fund-select").eq(1).select(2);
            cy.get(".fund-amount").eq(1).type("25");

            cy.get(".fund-select").then(($selects) => {
                const fundIds = [...$selects].map((select) => select.value);

                cy.get("#keepAmountAndFund").check();
                cy.get("#saveAndAddBtn").click();

                cy.wait("@submitPayment")
                    .its("response.statusCode").should("eq", 200);

                cy.get("#saveAndAddBtn").should("not.be.disabled");
                cy.get(".fund-row").should("have.length", 2);
                cy.get(".fund-select").eq(0).should("have.value", fundIds[0]);
                cy.get(".fund-select").eq(1).should("have.value", fundIds[1]);

                cy.get(".fund-amount").eq(0).should("have.value", "50");
                cy.get(".fund-amount").eq(1).should("have.value", "25");
                cy.get("#fundTotal").should("have.text", "75.00");

                cy.get(".fund-comment").first().should("have.value", "");
                cy.get("#FamilyName-ts-control").should("have.value", "");
                cy.get("#FamilyName-ts-control").should("have.focus");
                cy.get("#CheckNo").should("have.value", "");
                cy.get("#keepAmountAndFund").should("be.checked");

                cy.get("@depositId").then((depositId) => {
                    cy.get("#DepositID").should("have.value", depositId);
                });
            });
        });

        it("clears retained allocations when the checkbox is unchecked", () => {
            fillCashPayment("50");
            cy.get("#keepAmountAndFund").check();
            cy.get("#saveAndAddBtn").click();

            cy.wait("@submitPayment")
                .its("response.statusCode").should("eq", 200);

            cy.get("#saveAndAddBtn").should("not.be.disabled");
            cy.get("#keepAmountAndFund").should("be.checked");
            cy.get(".fund-amount").first().should("have.value", "50");

            cy.get("#FamilyID").invoke("val", "1");
            cy.get("#keepAmountAndFund").uncheck();
            cy.get("#saveAndAddBtn").click();

            cy.wait("@submitPayment")
                .its("response.statusCode").should("eq", 200);

            cy.get("#saveAndAddBtn").should("not.be.disabled");
            cy.get("#keepAmountAndFund").should("not.be.checked");
            cy.get(".fund-row").should("have.length", 1);
            cy.get(".fund-select").first().should("have.value", "");
            cy.get(".fund-amount").first().should("have.value", "");
            cy.get("#fundTotal").should("have.text", "0.00");
        });

        it("retains positive allocations when another fund has zero amount", () => {
            fillCashPayment("50");
            cy.get("#addFundRow").click();
            cy.get(".fund-select").eq(1).select(2);
            cy.get(".fund-amount").eq(1).clear().type("0");
            cy.get("#keepAmountAndFund").check();
            cy.get("#saveAndAddBtn").click();

            cy.wait("@submitPayment").its("response.statusCode").should("eq", 200);
            cy.get("#saveAndAddBtn").should("not.be.disabled");
            cy.get("#keepAmountAndFund").should("be.checked");
            cy.get(".fund-row").should("have.length", 1);
            cy.get(".fund-amount").first().should("have.value", "50");
        });

        let otherDepositId;

        afterEach(() => {
            if (otherDepositId) {
                cy.request({
                    method: "DELETE",
                    url: "/api/deposits/" + otherDepositId,
                    failOnStatusCode: false,
                }).its("status").should("be.oneOf", [200, 404]);
                otherDepositId = undefined;
            }
        });

        it("clears inherited allocations when the deposit changes", () => {
            cy.request("POST", "/api/deposits", {
                depositType: "Bank",
                depositComment: "Allocation isolation regression",
            }).then(({ body }) => {
                otherDepositId = body.Id;
                expect(otherDepositId).to.be.ok;
            });

            fillCashPayment("50");
            cy.get("#keepAmountAndFund").check();
            cy.get("#saveAndAddBtn").click();

            cy.wait("@submitPayment").its("response.statusCode").should("eq", 200);
            cy.get("#saveAndAddBtn").should("not.be.disabled");
            cy.get("#keepAmountAndFund").should("be.checked");

            cy.then(() => {
                cy.get("#DepositID").select(String(otherDepositId));
            });

            cy.get("#keepAmountAndFund").should("not.be.checked");
            cy.get(".fund-row").should("have.length", 1);
            cy.get(".fund-select").first().should("have.value", "");
            cy.get(".fund-amount").first().should("have.value", "");
        });

        it("does not reuse a continuation after reloading the form", () => {
            fillCashPayment("50");
            cy.get("#keepAmountAndFund").check();
            cy.get("#saveAndAddBtn").click();

            cy.wait("@submitPayment").its("response.statusCode").should("eq", 200);
            cy.get("#saveAndAddBtn").should("not.be.disabled");
            cy.get("#keepAmountAndFund").should("be.checked");
            cy.get(".fund-amount").first().should("have.value", "50");

            cy.reload();

            cy.get("#keepAmountAndFund").should("not.be.checked");
            cy.get(".fund-amount").first().should("have.value", "");
        });

        it("rejects a continuation belonging to an earlier login session", () => {
            let oldScope;

            cy.get("@depositId").then((depositId) => {
                cy.get(".fund-select").first().select(1).invoke("val").then((fundId) => {
                    cy.window().then((win) => {
                        oldScope = win.CRM.pledgeEditor.paymentDefaultsScope;
                        expect(oldScope).to.be.a("string").and.not.be.empty;

                        win.sessionStorage.setItem(
                            "churchcrm_deposit_payment_defaults_" + depositId,
                            JSON.stringify({
                                scope: oldScope,
                                continuation: "previous-login",
                                method: "CASH",
                                fundSplit: [{ FundID: fundId, Amount: 50 }],
                            }),
                        );
                    });
                });

                cy.adminRequestLogin();
                cy.visit("/finance/payment/new?depositId=" + depositId + "&paymentContinuation=previous-login");
            });

            cy.window().should((win) => {
                expect(win.CRM.pledgeEditor.paymentDefaultsScope).not.to.eq(oldScope);
            });
            cy.get("#keepAmountAndFund").should("not.be.checked");
            cy.get(".fund-amount").first().should("have.value", "");
        });

        it("does not restore allocations from a different deposit", () => {
            cy.get("@depositId").then((depositId) => {
                cy.visit(`/finance/payment/new?depositId=${depositId}`, {
                    onBeforeLoad(win) {
                        win.sessionStorage.setItem(
                            "churchcrm_deposit_payment_defaults_999999999",
                            JSON.stringify({
                                method: "CASH",
                                fundSplit: [{ FundID: 1, Amount: 50 }],
                            }),
                        );
                    },
                });
            });

            cy.get("#keepAmountAndFund").should("not.be.checked");
            cy.get(".fund-amount").first().should("have.value", "");
            cy.get(".fund-select").first().should("have.value", "");
        });
    });

    context("envelope barcode scanning", () => {
        const familyId = 5;
        const envelope = 9502;
        let originalSetting;
        let originalEnvelope;

        beforeEach(() => {
            cy.getSystemConfig("bUseDonationEnvelopes").then((value) => {
                originalSetting = value;
            });

            cy.adminRequestLogin();
            cy.request("/finance/envelopes").then(({ body }) => {
                const page = new DOMParser().parseFromString(body, "text/html");
                const field = page.querySelector(`input[name="envelopes[${familyId}]"]`);
                expect(field).not.to.be.null;
                originalEnvelope = Number(field.value || 0);
            });

            cy.setSystemConfig("bUseDonationEnvelopes", "1");
            cy.setFamilyEnvelope(familyId, envelope);
            cy.adminRequestLogin();
        });

        afterEach(() => {
            if (originalEnvelope !== undefined) {
                cy.setFamilyEnvelope(familyId, originalEnvelope);
            }
            if (originalSetting !== undefined) {
                cy.restoreSystemConfig("bUseDonationEnvelopes", originalSetting);
            }
            cy.adminRequestLogin();
        });

        it("selects the exact envelope match after search completes", () => {
            cy.intercept("GET", `**/givers/search/${envelope}`).as("completedSearch");

            cy.visit("/finance/payment/new");

            cy.get("#FamilyName-ts-control")
                .should("be.focused")
                .type(String(envelope), { delay: 0 });

            cy.wait("@completedSearch").then(({ response }) => {
                expect(response.statusCode).to.eq(200);
                const matches = response.body.givers.filter(
                    (giver) => giver.envelopeMatch === true,
                );
                expect(matches).to.have.length(1);
                expect(matches[0].familyId).to.eq(familyId);
            });

            cy.get(".ts-dropdown .option").should("be.visible");
            cy.get("#FamilyName-ts-control").type("{enter}");
            cy.get("#FamilyID").should("have.value", String(familyId));
        });

        it("does not automatically select ambiguous envelope matches", () => {
            cy.intercept("GET", `**/givers/search/${envelope}`, {
                statusCode: 200,
                delay: 500,
                body: {
                    givers: [
                        {
                            type: "family",
                            familyId: 5,
                            personId: null,
                            text: "First Family",
                            envelopeMatch: true,
                        },
                        {
                            type: "family",
                            familyId: 6,
                            personId: null,
                            text: "Second Family",
                            envelopeMatch: true,
                        },
                    ],
                },
            }).as("ambiguousSearch");

            cy.visit("/finance/payment/new");

            cy.get("#FamilyName-ts-control")
                .should("be.focused")
                .type(`${envelope}{enter}`, { delay: 0 });

            cy.wait("@ambiguousSearch");
            cy.get(".ts-dropdown .option").should("have.length", 2);
            cy.get("#FamilyID").should("have.value", "0");
        });

        function envelopeGiver(id, text, envelopeMatch = true) {
            return {
                type: "family",
                familyId: id,
                personId: null,
                text,
                envelopeMatch,
            };
        }

        function prepareEnvelopePayment() {
            cy.get("#Method").select("CASH");
            cy.get(".fund-select").first().select(1);
            cy.get(".fund-amount").first().clear().type("50");
        }

        it("respects an explicitly highlighted keyboard selection", () => {
            cy.intercept("GET", "**/givers/search/" + envelope, {
                body: {
                    givers: [
                        envelopeGiver(5, "Exact Family"),
                        envelopeGiver(1, "Other Family"),
                    ],
                },
            }).as("keyboardSearch");

            cy.visit("/finance/payment/new");
            cy.get("#FamilyName-ts-control").type(String(envelope), { delay: 0 });
            cy.wait("@keyboardSearch");

            cy.get(".ts-dropdown .option.active")
                .should("have.attr", "data-value", "family:5");

            cy.get("#FamilyName-ts-control").type("{downarrow}");

            cy.get(".ts-dropdown .option.active")
                .should("have.attr", "data-value", "family:1");

            cy.get("#FamilyName-ts-control").type("{enter}");
            cy.get("#FamilyID").should("have.value", "1");
        });

        it("retains exact-match behavior when returning to an earlier query", () => {
            cy.intercept("GET", "**/givers/search/" + envelope, {
                body: { givers: [envelopeGiver(familyId, "Exact Family")] },
            }).as("repeatedSearch");

            cy.intercept("GET", "**/givers/search/" + envelope + "1", {
                body: { givers: [] },
            }).as("longerSearch");

            cy.visit("/finance/payment/new");
            cy.get("#FamilyName-ts-control").type(String(envelope), { delay: 0 });
            cy.wait("@repeatedSearch");
            cy.get(".ts-dropdown .option").should("contain.text", "Exact Family");

            cy.get("#FamilyName-ts-control").type("1");
            cy.wait("@longerSearch");

            cy.get("#FamilyName-ts-control").type("{backspace}");
            cy.wait("@repeatedSearch");
            cy.get(".ts-dropdown .option").should("contain.text", "Exact Family");

            cy.get("#FamilyName-ts-control").type("{enter}");
            cy.get("#FamilyID").should("have.value", String(familyId));
        });

        it("accepts the current result while an older request is outstanding", () => {
            let releaseOldRequest;
            let oldStarted = false;
            const oldRequest = new Promise((resolve) => {
                releaseOldRequest = resolve;
            });

            cy.intercept("GET", "**/givers/search/" + envelope, (req) => {
                oldStarted = true;
                return oldRequest.then(() => req.reply({
                    body: { givers: [envelopeGiver(5, "Old Family")] },
                }));
            }).as("oldSearch");

            cy.intercept("GET", "**/givers/search/" + envelope + "1", {
                body: { givers: [envelopeGiver(6, "Current Family")] },
            }).as("currentSearch");

            cy.visit("/finance/payment/new");
            cy.get("#FamilyName-ts-control").type(String(envelope), { delay: 0 });
            cy.wrap(null).should(() => expect(oldStarted).to.eq(true));

            cy.get("#FamilyName-ts-control").type("1");
            cy.wait("@currentSearch");
            cy.get(".ts-dropdown .option").should("contain.text", "Current Family");

            cy.get("#FamilyName-ts-control").type("{enter}");
            cy.get("#FamilyID").should("have.value", "6");

            cy.then(() => releaseOldRequest());
            cy.wait("@oldSearch");
            cy.get("#FamilyID").should("have.value", "6");
        });

        it("requires confirmation of an automatically selected giver before saving", () => {
            cy.intercept("GET", "**/givers/search/" + envelope, {
                body: { givers: [envelopeGiver(familyId, "Scanned Family")] },
            }).as("confirmationSearch");

            cy.get("@depositId").then((depositId) => {
                cy.visit("/finance/payment/new?depositId=" + depositId);
            });

            cy.get("#FamilyName-ts-control").type(String(envelope) + "{enter}", { delay: 0 });
            cy.wait("@confirmationSearch");
            cy.get("#FamilyID").should("have.value", String(familyId));
            cy.get(".ts-dropdown:visible").should("not.exist");

            cy.get("#Method").select("CASH");
            cy.get(".fund-select").first().select(1);
            cy.get(".fund-amount").first().type("50");

            cy.get("#savePledgeBtn").click();
            cy.get(".bootbox-confirm").should("contain.text", "Scanned Family");
            cy.get("@submitPayment.all").should("have.length", 0);

            cy.get(".bootbox-confirm .bootbox-cancel").click();
            cy.get(".bootbox-confirm").should("not.exist");
            cy.get("#savePledgeBtn").should("not.be.disabled");
            cy.get("@submitPayment.all").should("have.length", 0);

            cy.get("#savePledgeBtn").click();
            cy.get(".bootbox-confirm .bootbox-accept").click();

            cy.wait("@submitPayment").then(({ request, response }) => {
                expect(request.body.FamilyID).to.eq(familyId);
                expect(response.statusCode).to.eq(200);
            });
        });

        it("selects the family when an envelope barcode is followed immediately by Enter", () => {
            cy.intercept("GET", `**/givers/search/${envelope}`, (req) => {
                req.continue((res) => {
                    res.setDelay(500);
                });
            }).as("envelopeSearch");

            cy.visit("/finance/payment/new");

            cy.get("#FamilyName-ts-control")
                .should("be.focused")
                .type(`${envelope}{enter}`, { delay: 0 });

            cy.wait("@envelopeSearch");
            cy.get("#FamilyID").should("have.value", String(familyId));
        });

        it("keeps a delayed scan unresolved after blur and blocks every save shortcut", () => {
            let releaseSearch;
            let searchStarted = false;
            const delayedSearch = new Promise((resolve) => {
                releaseSearch = resolve;
            });

            cy.intercept("GET", `**/givers/search/${envelope}`, (req) => {
                searchStarted = true;
                return delayedSearch.then(() =>
                    req.reply({ body: { givers: [envelopeGiver(familyId, "Scanned Family")] } }),
                );
            }).as("delayedEnvelopeSearch");
            cy.intercept("POST", "**/api/payments/pledges", {
                statusCode: 200,
                body: {},
            }).as("unexpectedSubmit");

            cy.get("@depositId").then((depositId) => {
                cy.visit("/finance/payment/new?depositId=" + depositId);
            });
            prepareEnvelopePayment();
            cy.get("#FamilyName-ts-control").type(String(envelope) + "{enter}", { delay: 0 });
            cy.wrap(null).should(() => expect(searchStarted).to.eq(true));
            cy.get(".fund-amount").first().click();

            cy.get("#savePledgeBtn").click();
            cy.get("#saveAndAddBtn").click();
            cy.document().trigger("keydown", { key: "Enter", ctrlKey: true });
            cy.document().trigger("keydown", { key: "Enter", metaKey: true });
            cy.get("@unexpectedSubmit.all").should("have.length", 0);

            cy.then(() => releaseSearch());
            cy.wait("@delayedEnvelopeSearch");
            cy.get("#FamilyID").should("have.value", String(familyId));
            cy.get("#savePledgeBtn").click();
            cy.get(".bootbox-confirm").should("contain.text", "Scanned Family");
            cy.get(".bootbox-confirm .bootbox-cancel").click();
            cy.get("@unexpectedSubmit.all").should("have.length", 0);
        });

        it("allows retry after an envelope search fails", () => {
            let searchCount = 0;
            cy.intercept("GET", `**/givers/search/${envelope}`, (req) => {
                searchCount++;
                req.reply(
                    searchCount === 1
                        ? { statusCode: 503 }
                        : { body: { givers: [envelopeGiver(familyId, "Retried Family")] } },
                );
            }).as("envelopeRetry");
            cy.intercept("POST", "**/api/payments/pledges", {
                statusCode: 200,
                body: {},
            }).as("unexpectedSubmit");

            cy.get("@depositId").then((depositId) => {
                cy.visit("/finance/payment/new?depositId=" + depositId);
            });
            prepareEnvelopePayment();
            cy.get("#FamilyName-ts-control").type(String(envelope), { delay: 0 });
            cy.wait("@envelopeRetry").its("response.statusCode").should("eq", 503);
            cy.get("#FamilyName-ts-control").type("{enter}");
            cy.wait("@envelopeRetry").its("response.statusCode").should("eq", 200);
            cy.get("#FamilyID").should("have.value", String(familyId));
            cy.get("@unexpectedSubmit.all").should("have.length", 0);
        });

        it("allows manual keyboard selection when an envelope search is ambiguous", () => {
            cy.intercept("GET", `**/givers/search/${envelope}`, {
                body: {
                    givers: [
                        envelopeGiver(familyId, "First Exact Family"),
                        envelopeGiver(1, "Second Exact Family"),
                    ],
                },
            }).as("ambiguousEnvelopeSearch");
            cy.intercept("POST", "**/api/payments/pledges", {
                statusCode: 422,
                body: { error: "Expected test rejection" },
            }).as("manualSubmit");

            cy.get("@depositId").then((depositId) => {
                cy.visit("/finance/payment/new?depositId=" + depositId);
            });
            prepareEnvelopePayment();
            cy.get("#FamilyName-ts-control").type(String(envelope), { delay: 0 });
            cy.wait("@ambiguousEnvelopeSearch");
            cy.get("#FamilyName-ts-control").type("{enter}");
            cy.get("#FamilyID").should("have.value", "0");

            cy.get("#FamilyName-ts-control").type("{ctrl}{enter}");
            cy.get("#FamilyID").should("have.value", "0");
            cy.get("@manualSubmit.all").should("have.length", 0);

            cy.get("#FamilyName-ts-control").type("{meta}{enter}");
            cy.get("#FamilyID").should("have.value", "0");
            cy.get("@manualSubmit.all").should("have.length", 0);

            cy.get("#FamilyName-ts-control").type("{downarrow}{enter}");
            cy.get("#FamilyID").should("have.value", "1");
            cy.get("#savePledgeBtn").click();
            cy.wait("@manualSubmit").then(({ request }) => {
                expect(request.body.FamilyID).to.eq(1);
            });
            cy.get(".bootbox-confirm").should("not.exist");
        });

        it("requires explicit cancellation before saving after a zero-match scan", () => {
            cy.intercept("GET", `**/givers/search/${envelope}`, {
                body: { givers: [] },
            }).as("emptyEnvelopeSearch");
            cy.intercept("POST", "**/api/payments/pledges", {
                statusCode: 422,
                body: { error: "Expected test rejection" },
            }).as("anonymousSubmit");

            cy.get("@depositId").then((depositId) => {
                cy.visit("/finance/payment/new?depositId=" + depositId);
            });
            prepareEnvelopePayment();
            cy.get("#FamilyName-ts-control").type(String(envelope), { delay: 0 });
            cy.wait("@emptyEnvelopeSearch");
            cy.get("#FamilyName-ts-control").type("{enter}");
            cy.get("#savePledgeBtn").click();
            cy.get("@anonymousSubmit.all").should("have.length", 0);

            cy.get("#FamilyName-ts-control").type("{esc}");
            cy.get("#savePledgeBtn").click();
            cy.wait("@anonymousSubmit").then(({ request, response }) => {
                expect(response.statusCode).to.eq(422);
                expect(request.body.FamilyID).to.be.oneOf([null, 0]);
            });
        });
    });

});
