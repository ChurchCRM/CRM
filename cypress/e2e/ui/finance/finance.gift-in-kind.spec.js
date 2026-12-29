/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";

// A gift in kind (#14138) is property, not money: the deposit lists it apart and the bank
// total leaves it out, the US statement describes it with no value, and nothing asks the
// treasurer to confirm it. The church's own reports count the giver's estimate.
const statements = "/finance/reports/giving-statements";
const year = 1993;
const plain = (text) => text.replace(/\s+/g, " ").trim();
const pdf = (url) =>
    cy.request({ url, encoding: "binary" }).then((response) => {
        expect(response.headers["content-type"]).to.include("application/pdf");
        return pdfText(response.body).then((lines) => plain(lines.join(" ")));
    });

describe("Treasurer records a gift in kind", () => {
    const run = `${Date.now()}`.slice(-6);
    const familyName = `InKind${run}`;
    const keys = {};
    let familyId;
    let depositId;

    const pay = (name, fields, comment = "", amount = 25) =>
        cy
            .makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                type: "Payment", iMethod: "CASH", FYID: 29, FamilyID: String(familyId), Date: `${year}-06-12`, ...fields,
                FundSplit: JSON.stringify([{ FundID: "1", Amount: amount, NonDeductible: 0, Comment: comment }]),
            }, 200)
            .then(({ body }) => {
                keys[name] = body.groupKey;
            });

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/families", {
            family: { name: familyName, address1: "12 Sample Lane", city: "Sample City", state: "MI", zip: "48000", country: "US" },
            members: [{ firstName: "Giver", lastName: familyName, roleId: 1, gender: 2 }],
        }, 201).then(({ body }) => {
            familyId = body.family.id;
        });
        cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: `${familyName} deposit`, depositDate: `${year}-06-13` }, 200)
            .then(({ body }) => {
                depositId = body.Id;
            });
        cy.then(() => {
            pay("cash", { DepositID: depositId });
            pay("check", { DepositID: depositId, iMethod: "CHECK", iCheckNo: "5501" }, "", 40);
            pay("piano", { DepositID: depositId, iMethod: "NONCASH" }, "Upright piano", 300);
        });
    });
    beforeEach(() => cy.setupAdminSession());
    after(() => {
        cy.setupAdminSession();
        cy.then(() => Object.values(keys).forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404])));
        cy.then(() => depositId && cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, [200, 404]));
        cy.then(() => familyId && cy.cleanupFamilies([familyId]));
    });

    it("switches the payment editor to what was given and its estimate, on no deposit", () => {
        cy.intercept("POST", "**/api/payments/pledges").as("save");
        cy.visit(`/finance/payment/new?familyId=${familyId}`);
        cy.get("#giftInKindHint").should("not.be.visible");
        cy.get("#Method").select("NONCASH");
        cy.get("#giftInKindHint").should("be.visible").and("contain", "Bought this for the church? Use an expense request and donate it.");
        cy.get("#allocationAmountLabel").should("have.text", "Value (the giver's estimate)");
        cy.get("#allocationCommentLabel").should("have.text", "What was given");
        cy.get("#allocationCommentRequired").should("be.visible");
        cy.get("#addFundRow").should("not.be.visible");
        cy.get("#CheckNo").should("not.be.visible");
        cy.get("#TransferReference").should("not.be.visible");

        cy.get("#Date").clear().type(`${year}-07-04`);
        cy.get("#DepositID").select("0");
        cy.get(".fund-select").first().select("1");
        cy.get(".fund-amount").first().clear().type("120");
        cy.get("#savePledgeBtn").click();
        cy.contains("Describe what was given.").should("be.visible");
        cy.get("@save.all").should("have.length", 0);

        cy.get(".fund-comment").first().type("Box of hymnals");
        cy.get("#savePledgeBtn").click();
        cy.wait("@save").then(({ response }) => {
            expect(response.statusCode).to.eq(200);
            keys.hymnals = response.body.groupKey;
            cy.visit(`/finance/payment/${encodeURIComponent(response.body.groupKey)}`);
        });
        cy.get("#pledge-method").should("have.text", "Gift in kind: Box of hymnals");
        cy.contains("Value (the giver's estimate)").should("be.visible");
        cy.contains("No deposit").should("not.exist");
    });

    it("puts the fields back for money", () => {
        cy.visit(`/finance/payment/new?familyId=${familyId}`);
        cy.get("#Method").select("NONCASH");
        cy.get("#Method").select("CASH");
        cy.get("#giftInKindHint").should("not.be.visible");
        cy.get("#allocationAmountLabel").should("have.text", "Amount ($)");
        cy.get("#allocationCommentLabel").should("have.text", "Comment");
        cy.get("#addFundRow").should("be.visible");
    });

    it("refuses a gift in kind with no description or more than one fund", () => {
        const payload = (split) => ({
            type: "Payment", iMethod: "NONCASH", FYID: 29, FamilyID: String(familyId), Date: `${year}-08-01`, FundSplit: JSON.stringify(split),
        });
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", payload([{ FundID: "1", Amount: 50, NonDeductible: 0, Comment: "  " }]), 400)
            .its("body").then((body) => expect(JSON.stringify(body)).to.include("Describe what was given."));
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", payload([
            { FundID: "1", Amount: 50, NonDeductible: 0, Comment: "Chairs" },
            { FundID: "2", Amount: 10, NonDeductible: 0, Comment: "Chairs" },
        ]), 400).its("body").then((body) => expect(JSON.stringify(body)).to.include("A gift in kind goes to one fund only."));
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", payload([{ FundID: "1", Amount: 50, NonDeductible: 10, Comment: "Chairs" }]), 400)
            .its("body").then((body) => expect(JSON.stringify(body)).to.include("A gift in kind has no non-deductible amount."));
    });

    it("lists the gift apart on the deposit and leaves it out of the deposit total", () => {
        cy.visit(`/finance/deposit/${depositId}`);
        cy.contains(".card", "Total Deposit").should("contain", "65.00");
        cy.get("#deposit-gifts-in-kind").should("contain", "Gifts in kind, not in the total")
            .and("contain", "Upright piano").and("contain", "300.00").and("contain", familyName);
        cy.get("#payment-count").should("have.text", "2");
        cy.get("#paymentsTable tbody").should("not.contain", "NONCASH").and("not.contain", "300.00");

        pdf(`/api/deposits/${depositId}/pdf`).then((text) => {
            expect(text).to.include("Gifts in kind, not in the total");
            expect(text).to.include("Upright piano");
            expect(text).to.include("65.00");
            expect(text).to.not.include("365.00");
        });
        pdf(`/finance/reports/deposits/download?deposit=${depositId}&output=pdf`).then((text) => {
            expect(text).to.include("Gifts in kind, not in the total");
            expect(text).to.include("Upright piano");
            expect(text).to.not.include("365.00");
        });
    });

    it("describes gifts of property on the US statement with no value and asks for no confirmation", () => {
        cy.visit(`${statements}?preview=1&year=${year}&familyId=${familyId}`);
        cy.get("#previewTotal").should("contain", "65.00");
        cy.get("#previewGiftsInKind").should("contain", "2 gifts in kind").and("contain", "420.00");
        cy.get("#previewCsvReconcile").should("contain", "485.00");
        cy.get("[data-confirm-payment]").should("not.exist");

        pdf(`${statements}/download?output=pdf&year=${year}&familyId=${familyId}`).then((text) => {
            expect(text).to.include("Gifts of property");
            expect(text).to.include("Upright piano");
            expect(text).to.include("Box of hymnals");
            expect(text).to.include("The church provided no goods or services in return.");
            expect(text).to.include("65.00");
            expect(text).to.not.include("300.00");
            expect(text).to.not.include("120.00");
            expect(text).to.not.include("485.00");
        });

        cy.request(`${statements}/download?output=csv&year=${year}&familyId=${familyId}`).then(({ body }) => {
            const [header, ...rows] = String(body).trim().split(/\r?\n/).map((line) => line.split(",").map((field) => field.replace(/^"|"$/g, "")));
            const inKind = rows.filter((row) => row[header.indexOf("plg_method")] === "NONCASH");
            expect(inKind.map((row) => Number(row[header.indexOf("plg_amount")])).sort((a, b) => a - b), "the CSV carries the giver's estimate").to.deep.equal([120, 300]);
        });

        cy.visit(`/finance/reports/year-end?year=${year}`);
        cy.get("#yearGiftsInKind").should("contain", "420.00").and("contain", "not in the total");
    });

    it("shows the gift and its description in the family's giving", () => {
        cy.intercept("GET", `**/api/payments/family/${familyId}/list*fyid=0*`).as("allTime");
        cy.visit(`/people/family/${familyId}?fyid=0#giving-history`);
        cy.wait("@allTime");
        cy.contains("#pledge-payment-v2-table tr", "Gift in kind: Upright piano").should("contain", "300.00").and("contain", "The giver's estimate");
    });
});
