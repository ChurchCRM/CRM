/// <reference types="cypress" />

// finance-deposits.spec.js
{
describe("API Private Deposit Operations", () => {
    let depositID = 1; // Use existing deposit ID for testing

    describe("Deposit Retrieval Operations", () => {
        it("Get all deposits", () => {
            // Test retrieving all deposits
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits?fyid=0`,
                null,
                200
            ).then((resp) => {
                expect(resp.body).to.be.an("object");
                expect(resp.body).to.have.property("Deposits");
                expect(resp.body.Deposits).to.be.an("array");
                // Each deposit should have properties like Id, Type, Comment, Date (capitalized by Propel)
                if (resp.body.Deposits.length > 0) {
                    const deposit = resp.body.Deposits[0];
                    expect(deposit).to.have.property("Id");
                }
            });
        });

        it("Lists the current fiscal year by default and all time for fyid=0", () => {
            // A deposit dated long ago is outside the current fiscal year.
            cy.makePrivateAdminAPICall(
                "POST",
                `/api/deposits`,
                { depositType: "Bank", depositComment: "Old deposit 14030", depositDate: "2001-02-03" },
                200
            ).then(({ body }) => {
                const oldId = body.Id;
                const ids = (resp) => resp.body.Deposits.map((deposit) => deposit.Id);

                cy.makePrivateAdminAPICall("GET", `/api/deposits`, null, 200).then((resp) => {
                    expect(ids(resp)).not.to.include(oldId);
                });
                cy.makePrivateAdminAPICall("GET", `/api/deposits?fyid=0`, null, 200).then((resp) => {
                    expect(ids(resp)).to.include(oldId);
                });
                cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${oldId}`, null, 200);
            });
        });

        it("Get specific deposit by ID", () => {
            // Test retrieving a specific deposit
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits/${depositID}`,
                null,
                [200, 404]
            ).then((resp) => {
                if (resp.status === 200) {
                    expect(resp.body).to.have.property("Id");
                    expect(resp.body).to.have.property("Type");
                }
            });
        });

        it("Get deposit pledges/payments", () => {
            // Test retrieving pledges in a deposit
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits/${depositID}/pledges`,
                null,
                [200, 404]
            ).then((resp) => {
                if (resp.status === 200) {
                    expect(resp.body).to.be.an("array");
                }
            });
        });

        it("Get deposit CSV export", () => {
            // Test exporting deposit as CSV
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits/${depositID}/csv`,
                null,
                [200, 404]
            ).then((resp) => {
                if (resp.status === 200) {
                    expect(resp.body).to.exist;
                }
            });
        });

        it("Get deposit PDF export", () => {
            // Test generating deposit PDF
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits/${depositID}/pdf`,
                null,
                [200, 404]
            ).then((response) => {
                if (response.status === 200) {
                    expect(response.headers["content-type"]).to.include("application/pdf");
                }
            });
        });

        it("Get deposit OFX format", () => {
            // Test getting deposit in OFX format
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits/${depositID}/ofx`,
                null,
                [200, 404]
            ).then((resp) => {
                if (resp.status === 200) {
                    expect(resp.body).to.have.property("content");
                }
            });
        });
    });

    describe("Deposit CRUD Operations", () => {
        it("Create new deposit", () => {
            // Test creating a new deposit
            const today = new Date().toISOString().split("T")[0];
            cy.makePrivateAdminAPICall(
                "POST",
                `/api/deposits`,
                {
                    depositType: "Bank",
                    depositComment: "Test Deposit",
                    depositDate: today,
                },
                200
            ).then((resp) => {
                expect(resp.body).to.exist;
                expect(resp.body).to.have.property("Id");
            });
        });

        it("Update existing deposit", () => {
            // Test updating a deposit
            const today = new Date().toISOString().split("T")[0];
            cy.makePrivateAdminAPICall(
                "POST",
                `/api/deposits/${depositID}`,
                {
                    depositType: "Bank",
                    depositComment: "Updated Test Deposit",
                    depositDate: today,
                    depositClosed: false,
                },
                [200, 404]
            );
        });

        it("Rejects a deposit date that is not YYYY-MM-DD and keeps the stored date", () => {
            cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: "Date guard", depositDate: "2025-10-25" }, 200).then(({ body }) => {
                ["10/25/2025", "tomorrow"].forEach((depositDate) => {
                    cy.makePrivateAdminAPICall("POST", `/api/deposits/${body.Id}`, { depositType: "Bank", depositComment: "Date guard", depositDate, depositClosed: false }, 400);
                });
                cy.makePrivateAdminAPICall("GET", `/api/deposits/${body.Id}`, null, 200).its("body.Date").should("eq", "2025-10-25");
                cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${body.Id}`, null, 200);
            });
        });

        it("Rejects a new deposit whose date is not YYYY-MM-DD and creates nothing", () => {
            ["10/25/2025", "tomorrow"].forEach((depositDate) => {
                cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: "Create date guard", depositDate }, 400);
            });
            cy.makePrivateAdminAPICall("GET", "/api/deposits?fyid=0", null, 200)
                .its("body.Deposits")
                .then((deposits) => {
                    expect(deposits.filter((deposit) => deposit.Comment === "Create date guard")).to.have.length(0);
                });
        });

        it("Rejects an update with an unknown type or a bad date and keeps the stored type", () => {
            cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: "Type guard", depositDate: "2025-10-25" }, 200).then(({ body }) => {
                cy.makePrivateAdminAPICall("POST", `/api/deposits/${body.Id}`, { depositType: "Cash", depositComment: "Type guard", depositDate: "2025-10-25", depositClosed: false }, 400);
                cy.makePrivateAdminAPICall("POST", `/api/deposits/${body.Id}`, { depositType: "CreditCard", depositComment: "Type guard", depositDate: "tomorrow", depositClosed: false }, 400);
                cy.makePrivateAdminAPICall("GET", `/api/deposits/${body.Id}`, null, 200).its("body.Type").should("eq", "Bank");
                cy.makePrivateAdminAPICall("POST", `/api/deposits/${body.Id}`, { depositType: "CreditCard", depositComment: "Type guard", depositDate: "2025-10-25", depositClosed: false }, 200)
                    .its("body.Type")
                    .should("eq", "CreditCard");
                cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${body.Id}`, null, 200);
            });
        });

        it("Delete deposit", () => {
            // Test deleting a deposit
            cy.makePrivateAdminAPICall(
                "DELETE",
                `/api/deposits/9999`,
                null,
                [200, 404]
            );
        });

        it("Get deposit dashboard data", () => {
            // Test getting dashboard data for deposits
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits/dashboard`,
                null,
                200
            ).then((resp) => {
                expect(resp.body).to.be.an("array");
            });
        });

        it("Get deposit dashboard data with days=30", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits/dashboard?days=30`,
                null,
                200
            ).then((resp) => {
                expect(resp.body).to.be.an("array");
            });
        });

        it("Get deposit dashboard data with days=365", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits/dashboard?days=365`,
                null,
                200
            ).then((resp) => {
                expect(resp.body).to.be.an("array");
            });
        });

        it("Get deposit dashboard data with invalid days defaults to 90", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits/dashboard?days=7`,
                null,
                200
            ).then((resp) => {
                expect(resp.body).to.be.an("array");
            });
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits/dashboard?days=90`,
                null,
                200
            ).then((defaultResp) => {
                cy.makePrivateAdminAPICall(
                    "GET",
                    `/api/deposits/dashboard?days=7`,
                    null,
                    200
                ).then((invalidResp) => {
                    expect(invalidResp.body).to.deep.equal(defaultResp.body);
                });
            });
        });
    });

    describe("Deposit Operations", () => {
        before(() => {
            cy.setSystemConfig('bEnableDepositPostedNotification', "false");
        });

        [
            { depositType: "CreditCard", method: "CREDITCARD" },
            { depositType: "BankDraft", method: "BANKDRAFT" },
        ].forEach(({ depositType, method }) => {
            it(`Closing a ${depositType} deposit keeps its payments`, () => {
                const date = "2025-10-25";
                const item = (depositId, type) => ({
                    type,
                    iMethod: method,
                    Date: date,
                    FamilyID: "1",
                    FYID: 29,
                    DepositID: depositId,
                    tScanString: "",
                    FundSplit: JSON.stringify([
                        { FundID: "1", Amount: 15, NonDeductible: 0, Comment: "" },
                    ]),
                });
                const update = (id, depositClosed) =>
                    cy.makePrivateAdminAPICall("POST", `/api/deposits/${id}`, {
                        depositType,
                        depositComment: "Close keeps payments",
                        depositDate: date,
                        depositClosed,
                    }, 200);

                cy.makePrivateAdminAPICall("POST", "/api/deposits", {
                    depositType,
                    depositComment: "Close keeps payments",
                    depositDate: date,
                }, 200).then((created) => {
                    const id = created.body.Id;
                    cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", item(id, "Payment"), 200);
                    cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", item(null, "Pledge"), 200).as("pledge");
                    update(id, true).then((closed) => {
                        expect(closed.body.Closed).to.be.oneOf([true, 1, "1"]);
                    });
                    cy.makePrivateAdminAPICall("GET", `/api/deposits/${id}/payments`, null, 200).then((payments) => {
                        expect(payments.body).to.have.length(1);
                        expect(Number(payments.body[0].sumAmount)).to.equal(15);
                    });
                    cy.makePrivateAdminAPICall("GET", `/api/deposits/${id}/pledges`, null, 200).its("body").should("have.length", 0);
                    cy.get("@pledge").then((pledge) => {
                        const key = encodeURIComponent(pledge.body.groupKey);
                        cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${key}`, null, 200);
                        cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, 200);
                    });

                    cy.reopenDeposit(id);
                    cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, 200);
                });
            });
        });

        it("Closing a Bank deposit keeps its payments", () => {
            const today = new Date().toISOString().split("T")[0];
            cy.makePrivateAdminAPICall("POST", "/api/deposits", {
                depositType: "Bank",
                depositComment: "Bank close",
                depositDate: today,
            }, 200).then((created) => {
                const id = created.body.Id;
                cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                    type: "Payment",
                    iMethod: "CASH",
                    Date: today,
                    FamilyID: "1",
                    FYID: 29,
                    DepositID: id,
                    tScanString: "",
                    FundSplit: JSON.stringify([
                        { FundID: "1", Amount: 12, NonDeductible: 0, Comment: "" },
                    ]),
                }, 200);
                cy.makePrivateAdminAPICall("POST", `/api/deposits/${id}`, {
                    depositType: "Bank",
                    depositComment: "Bank closed",
                    depositDate: today,
                    depositClosed: true,
                }, 200);
                cy.makePrivateAdminAPICall("GET", `/api/deposits/${id}/payments`, null, 200).then((payments) => {
                    expect(payments.body.length).to.be.greaterThan(0);
                });
            });
        });
    });

    describe("Middleware Validation Tests", () => {
        it("Rejects missing depositType with 400", () => {
            const today = new Date().toISOString().split("T")[0];
            cy.makePrivateAdminAPICall(
                "POST",
                `/api/deposits`,
                { depositComment: "No type given", depositDate: today },
                400
            ).then((resp) => {
                expect(resp.body).to.have.property("error");
                expect(resp.body).to.have.property("allowed");
                expect(resp.body.allowed).to.include("Bank");
            });
        });

        it("Rejects invalid depositType with 400", () => {
            const today = new Date().toISOString().split("T")[0];
            cy.makePrivateAdminAPICall(
                "POST",
                `/api/deposits`,
                { depositType: "Cash", depositDate: today },
                400
            ).then((resp) => {
                expect(resp.body).to.have.property("error");
                expect(resp.body.error).to.include("Cash");
                expect(resp.body).to.have.property("allowed");
            });
        });

        it("Sanitizes XSS in depositComment before saving", () => {
            const today = new Date().toISOString().split("T")[0];
            cy.makePrivateAdminAPICall(
                "POST",
                `/api/deposits`,
                {
                    depositType: "Bank",
                    depositComment: "<script>alert('xss')</script>Test",
                    depositDate: today,
                },
                200
            ).then((resp) => {
                expect(resp.body).to.have.property("Comment");
                expect(resp.body.Comment).to.not.include("<script>");
            });
        });
    });

    describe("Data Structure Validation", () => {
        it("Verify deposit data structure", () => {
            // Ensure deposit operations return proper structure
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits?fyid=0`,
                null,
                200
            ).then((resp) => {
                expect(resp.body).to.be.an("object");
                expect(resp.body).to.have.property("Deposits");
                expect(resp.body.Deposits).to.be.an("array");
                if (resp.body.Deposits.length > 0) {
                    const deposit = resp.body.Deposits[0];
                    expect(deposit).to.have.property("Id");
                    expect(deposit).to.have.property("Type");
                    expect(deposit).to.have.property("Comment");
                    expect(deposit).to.have.property("Date");
                }
            });
        });

        it("Verify pledge/payment data structure", () => {
            // Ensure pledge retrieval returns proper structure
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits/${depositID}/pledges`,
                null,
                [200, 404]
            ).then((resp) => {
                if (resp.status === 200) {
                    expect(resp.body).to.be.an("array");
                    if (resp.body.length > 0) {
                        const pledge = resp.body[0];
                        expect(pledge).to.have.property("GroupKey");
                        expect(pledge).to.have.property("sumAmount");
                        // Phase 4: *_formatted siblings must be present
                        expect(pledge).to.have.property("sumAmount_formatted");
                        expect(pledge.sumAmount_formatted).to.be.a("string");
                    }
                }
            });
        });
    });

    describe("Open Deposit Count Badge Endpoint", () => {
        it("Get open deposit count - Finance enabled user", () => {
            // Test that authenticated users with Finance enabled can get the open deposit count
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits/open-count`,
                null,
                200
            ).then((resp) => {
                expect(resp.body).to.be.an("object");
                expect(resp.body).to.have.property("count");
                expect(resp.body.count).to.be.a("number");
                expect(resp.body.count).to.be.gte(0);
            });
        });

        it("Verify open deposit count is accurate", () => {
            // Test that the count returned matches actual open deposits in the database
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits/open-count`,
                null,
                200
            ).then((openResp) => {
                const expectedCount = openResp.body.count;
                // Verify against the full deposit list (count deposits where Closed is false/0).
                // fyid=0 lists all time; without it the list is the current fiscal year only.
                cy.makePrivateAdminAPICall(
                    "GET",
                    `/api/deposits?fyid=0`,
                    null,
                    200
                ).then((allResp) => {
                    const openDeposits = allResp.body.Deposits.filter(d => !d.Closed);
                    expect(openDeposits.length).to.equal(expectedCount);
                });
            });
        });

        it("Response structure matches dashboard badge requirements", () => {
            // Test that the response structure is correct for the badge loader
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/deposits/open-count`,
                null,
                200
            ).then((resp) => {
                // Verify the response has exactly the expected keys and types
                expect(Object.keys(resp.body)).to.deep.equal(["count"]);
                expect(resp.body.count).to.be.a("number").and.gte(0);
                expect(resp.headers).to.have.property("content-type");
                expect(resp.headers["content-type"]).to.include("application/json");
            });
        });
    });
});
}

// finance-deposit-ofx.spec.js
{
describe("Deposit OFX export", () => {
    const date = "2024-06-03";
    const amount = "123.45";
    const secondAmount = "10.00";
    const total = "133.45";
    const familyId = 9;
    const createdDeposits = [];
    let fyId;

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then((resp) => {
            fyId = resp.body.fyId;
        });
    });

    after(() => {
        createdDeposits.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404]));
    });

    it("writes a balanced statement that accounting software can import", () => {
        const comment = "OFX structure & escaping";
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/deposits",
            { depositType: "Bank", depositComment: comment, depositDate: date },
            200
        ).then((resp) => {
            const depositId = resp.body.Id;
            createdDeposits.push(depositId);
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                {
                    type: "Payment",
                    iMethod: "CASH",
                    FamilyID: familyId,
                    Date: date,
                    FYID: fyId,
                    schedule: "Once",
                    DepositID: depositId,
                    FundSplit: JSON.stringify([
                        { FundID: "1", Amount: Number(amount), NonDeductible: 0, Comment: "" },
                        { FundID: "2", Amount: Number(secondAmount), NonDeductible: 0, Comment: "" },
                    ]),
                },
                200
            );
            cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}/ofx`, null, 200).then(({ body }) => {
                const content = body.content;
                expect(content).to.match(/^OFXHEADER:100/);
                expect(content).to.include(`<TRNUID>deposit-${depositId}`);
                expect(content).to.include(`<ACCTID>deposit-${depositId}`);
                expect(content).to.include(`<FITID>deposit-${depositId}-1`);
                expect(content).to.include(`<FITID>deposit-${depositId}-2`);
                expect(content).to.include("<DTSTART>20240603");
                expect(content).to.include("<DTEND>20240603");
                expect(content).to.include(`<TRNAMT>${amount}`);
                expect(content).to.include(`<TRNAMT>${secondAmount}`);
                expect(content).to.include(`<BALAMT>${total}`);
                // The seeded church uses the default $ symbol, so the statement is labelled USD.
                expect(content).to.include("<CURDEF>USD");
                expect(content).to.include("<NAME>OFX structure &amp; escaping");
                expect(content).to.not.include("&amp;amp;");
                expect(content).to.not.include("</STMTTRNRS></BANKTRANLIST>");

                for (const tag of [
                    "<BANKTRANLIST>",
                    "</BANKTRANLIST>",
                    "<STMTRS>",
                    "</STMTRS>",
                    "<STMTTRNRS>",
                    "</STMTTRNRS>",
                    "<LEDGERBAL>",
                    "</LEDGERBAL>",
                ]) {
                    expect(content.split(tag), tag).to.have.length(2);
                }
                for (const tag of ["<STMTTRN>", "</STMTTRN>"]) {
                    expect(content.split(tag), tag).to.have.length(3);
                }

                let previous = -1;
                for (const tag of [
                    "<CURDEF>",
                    "<BANKACCTFROM>",
                    "</BANKACCTFROM>",
                    "<BANKTRANLIST>",
                    "<DTSTART>",
                    "<DTEND>",
                    "<STMTTRN>",
                    "</STMTTRN>",
                    "</BANKTRANLIST>",
                    "<LEDGERBAL>",
                    "<BALAMT>",
                    "<DTASOF>",
                    "</LEDGERBAL>",
                    "</STMTRS>",
                    "</STMTTRNRS>",
                    "</BANKMSGSRSV1>",
                    "</OFX>",
                ]) {
                    const index = content.indexOf(tag);
                    expect(index, tag).to.be.greaterThan(previous);
                    previous = index;
                }
            });
        });
    });
});
}

// finance-deposit-ofx-currency.spec.js
{
describe("Deposit OFX export currency", () => {
    const date = "2024-06-03";
    const familyId = 9;
    const createdDeposits = [];
    let fyId;
    let originalSymbol;

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then((resp) => {
            fyId = resp.body.fyId;
        });
        cy.getSystemConfig("sCurrencySymbol").then((value) => {
            originalSymbol = value;
        });
    });

    beforeEach(() => {
        cy.setSystemConfig("sCurrencySymbol", "€");
    });

    after(() => {
        createdDeposits.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404]));
        cy.restoreSystemConfig("sCurrencySymbol", originalSymbol);
    });

    it("labels the statement with the church's configured currency, not USD", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/deposits",
            { depositType: "Bank", depositComment: "OFX currency label", depositDate: date },
            200
        ).then((resp) => {
            const depositId = resp.body.Id;
            createdDeposits.push(depositId);
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                {
                    type: "Payment",
                    iMethod: "CASH",
                    FamilyID: familyId,
                    Date: date,
                    FYID: fyId,
                    schedule: "Once",
                    DepositID: depositId,
                    FundSplit: JSON.stringify([{ FundID: "1", Amount: 25, NonDeductible: 0, Comment: "" }]),
                },
                200
            );
            cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}/ofx`, null, 200).then(({ body }) => {
                expect(body.content).to.include("<CURDEF>EUR");
                expect(body.content).to.not.include("<CURDEF>USD");
            });
        });
    });
});

describe("Adding payments that are on no deposit to a deposit", () => {
    const date = "2024-08-04";
    const familyId = 9;
    const keys = [];
    const deposits = [];
    let fyId;

    const payment = (fields = {}) =>
        cy
            .makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                type: "Payment", iMethod: "CASH", FamilyID: familyId, Date: date, FYID: fyId,
                FundSplit: JSON.stringify([{ FundID: "1", Amount: 15, NonDeductible: 0, Comment: "" }]),
                ...fields,
            }, 200)
            .then(({ body }) => {
                keys.push(body.groupKey);
                return body.groupKey;
            });
    const deposit = () =>
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: "Payments on no deposit", depositDate: date }, 200).then(({ body }) => {
            deposits.push(body.Id);
            return body.Id;
        });
    const add = (depositId, groupKeys, status) => cy.makePrivateAdminAPICall("POST", `/api/deposits/${depositId}/payments`, { groupKeys }, status);
    const depositOf = (key) =>
        cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${encodeURIComponent(key)}`, null, 200).then(({ body }) => body.depositId ?? null);

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then(({ body }) => {
            fyId = body.fyId;
        });
    });
    after(() => {
        deposits.forEach((id) => cy.reopenDeposit(id, [200, 404, 409]));
        keys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
        deposits.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${id}`, null, [200, 404]));
    });

    it("adds every payment or none, and records the move in each payment's history", () => {
        deposit().then((depositId) => {
            payment().then((first) => {
                payment({ iMethod: "CHECK", iCheckNo: "5150" }).then((second) => {
                    payment({ type: "Pledge", schedule: "Once" }).then((pledge) => {
                        add(depositId, [first, pledge], 400).its("body.message").should("eq", "A pledge cannot be added to a deposit.");
                        add(depositId, [first, "no-such-payment"], 404);
                        add(depositId, [], 400);
                        add(depositId, "not-a-list", 400);
                        depositOf(first).should("be.null");

                        add(depositId, [first, second], 200).its("body").should("deep.equal", { success: true, added: 2 });
                        depositOf(first).should("eq", depositId);
                        depositOf(second).should("eq", depositId);
                        cy.makePrivateAdminAPICall("GET", `/api/deposits/${depositId}/payments`, null, 200).its("body").should("have.length", 2);
                        cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${encodeURIComponent(second)}/history`, null, 200).then(({ body }) => {
                            const update = body.history.find((entry) => entry.action === "payment.update");
                            expect(update.before[0].depositId).to.be.null;
                            expect(update.after[0].depositId).to.eq(depositId);
                        });
                        add(depositId, [first], 409).its("body.message").should("eq", "This payment is already on a deposit.");
                    });
                });
            });
        });
    });

    it("refuses a closed deposit and an unknown deposit", () => {
        deposit().then((depositId) => {
            payment({ Date: "2024-08-11" }).then((key) => {
                cy.makePrivateAdminAPICall("POST", `/api/deposits/${depositId}`, { depositType: "Bank", depositComment: "Payments on no deposit", depositDate: date, depositClosed: true }, 200);
                add(depositId, [key], 409).its("body.message").should("eq", "Cannot add a payment to a closed deposit");
                add(999999, [key], 404);
                depositOf(key).should("be.null");
            });
        });
    });

    it("needs a signed-in finance user", () => {
        cy.apiRequest({ method: "POST", url: "/api/deposits/1/payments", body: { groupKeys: ["x"] }, failOnStatusCode: false }).its("status").should("eq", 401);
        cy.makePrivateNoFinanceAPICall("POST", "/api/deposits/1/payments", { groupKeys: ["x"] }, 403);
    });
});
}
