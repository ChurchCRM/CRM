/// <reference types="cypress" />

const statements = "/finance/reports/giving-statements";
const year = 2022;
const plain = (text) => text.replace(/\s+/g, " ").trim();
const reads = (expected) => ($el) => expect(plain($el.text())).to.eq(expected);
const cents = (text) => Math.round(Number(text.replace(/[^0-9.]/g, "")) * 100);

describe("Treasurer checks each gift before attesting to Canadian receipts", () => {
    const settings = {
        sChurchCountry: "CA",
        sCharityLegalName: "Sample Canadian Charity",
        sCharityRegisteredAddress: "456 Sample Street\nOttawa ON K1A 0A1\nCanada",
        sCharityRegistrationNumber: "123456789RR0001",
        sReceiptIssueLocality: "Ottawa",
        sTaxSigner: "Authorized Treasurer",
        sCurrencySymbol: "$",
    };
    const saved = {};
    const families = {};
    const paymentKeys = [];
    const run = `${Date.now()}`.slice(-6);

    const createFamily = (label) =>
        cy.makePrivateAdminAPICall("POST", "/api/families", {
            family: { name: `Gifts${run}${label}`, address1: "1 rue Exemple", city: "Montréal", state: "QC", zip: "H2X 1Y4", country: "CA" },
            members: [{ firstName: "Donor", roleId: 1, gender: 2 }],
        }, 201).then(({ body }) => { families[label] = body.family.id; });
    const pay = (label, date, method, amount, comment, checkNo) =>
        cy.then(() => cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment", iMethod: method, iCheckNo: checkNo, FYID: 28, FamilyID: String(families[label]), Date: date,
            FundSplit: JSON.stringify([{ FundID: "1", Amount: amount, NonDeductible: 0, Comment: comment }]),
        }, 200)).then(({ body }) => { paymentKeys.push(body.groupKey); return body.groupKey; });
    const review = () => {
        cy.visit(`${statements}?template=canadian`);
        cy.get("#calendarYear").clear().type(String(year));
        cy.get("#canadianFamily").select(Object.values(families).map(String));
        cy.get("#canadianReview").click();
    };
    const giftList = (label) => cy.get(`#canadianReportForm fieldset[data-family-id="${families[label]}"] [data-gift-list]`);

    before(() => {
        Object.entries(settings).forEach(([key, value]) => {
            cy.getSystemConfig(key).then((old) => { saved[key] = old; });
            cy.setSystemConfig(key, value);
        });
        createFamily("Many");
        createFamily("One");
        pay("Many", `${year}-02-06`, "CHECK", 120.5, "Building appeal", "4471").as("checkGift");
        pay("Many", `${year}-11-13`, "CASH", 30, "", undefined);
        pay("One", `${year}-05-01`, "CASH", 45.25, "Mission trip", undefined);
    });
    beforeEach(() => cy.freshAdminFormLogin({ enabled: true }));
    after(() => {
        cy.freshAdminFormLogin({ enabled: true });
        paymentKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404]));
        if (Object.keys(families).length) cy.cleanupFamilies(Object.values(families));
        Object.entries(saved).forEach(([key, value]) => cy.restoreSystemConfig(key, value));
    });

    it("lists every gift with its date, method, fund, memo and amount, closed until opened", () => {
        review();

        giftList("Many").should("not.have.attr", "open");
        giftList("Many").find("summary").should(reads("2 gifts totaling $ 150.50")).click();
        giftList("Many").should("have.attr", "open");
        giftList("Many").find("tr[data-gift-row]").should("have.length", 2).first().within(() => {
            cy.get('td[data-label="Method"]').should(reads("Check Payment #4471"));
            cy.get('td[data-label="Fund"]').invoke("text").should("not.be.empty");
            cy.get('td[data-label="Memo"]').should(reads("Building appeal"));
            cy.get('td[data-label="Amount"]').should(reads("$ 120.50"));
            cy.get("@checkGift").then((key) => cy.get('td[data-label="Date"] a')
                .should("have.attr", "href").and("match", new RegExp(`/finance/payment/${key}$`)));
            cy.get('td[data-label="Date"] a').invoke("text").should("match", /22/);
        });
        giftList("Many").find("tr[data-gift-row]").last().within(() => {
            cy.get('td[data-label="Method"]').should(reads("Cash"));
            cy.get('td[data-label="Memo"]').should(reads(""));
            cy.get('td[data-label="Amount"]').should(reads("$ 30.00"));
        });

        giftList("One").find("summary").should(reads("1 gift totaling $ 45.25")).click();
        giftList("One").find("tr[data-gift-row]").should("have.length", 1)
            .and("contain", "Mission trip").and("contain", "45.25");
    });

    it("sums the listed rows to the family total", () => {
        review();

        Object.keys(families).forEach((label) => {
            giftList(label).find("summary").click();
            giftList(label).find('tr[data-gift-row] td[data-label="Amount"]').then(($cells) => {
                const sum = Array.from($cells, (cell) => cents(cell.textContent)).reduce((total, value) => total + value, 0);
                giftList(label).find("summary").should(($summary) => expect(cents(plain($summary.text()).split("totaling")[1])).to.eq(sum));
            });
        });
    });

    it("asks the treasurer to attest to the listed gifts", () => {
        review();

        cy.get('#canadianReportForm input[name="monetaryOnly"]').parent()
            .should("contain", "Every gift listed for the included families is a monetary gift with no advantage.");
    });

    it("opens a changed family's gifts and asks for the gift ticks again when a gift changes before issuing", () => {
        const csrf = (page) => String(page).match(/name="csrf_token" value="([^"]+)"/)[1];
        const ids = Object.values(families).map(String);
        const answers = {
            template: "canadian", calendarYear: String(year), family: ids,
            donorNames: Object.fromEntries(ids.map((id) => [id, "Donor Gifts"])),
            donorVerified: Object.fromEntries(ids.map((id) => [id, "1"])),
            mixedDonors: Object.fromEntries(ids.map((id) => [id, "no"])),
            signerAuthorized: "1", monetaryOnly: "1", receivedDatesVerified: "1", includeMemo: "1",
        };
        cy.request(`${statements}?template=canadian`).then(({ body: page }) =>
            cy.request({ method: "POST", url: `${statements}?template=canadian`, body: { ...answers, review: "1", csrf_token: csrf(page) } }),
        ).then(({ body: html }) => {
            const snapshot = {};
            for (const [, id, value] of String(html).matchAll(/name="snapshot\[(\d+)\]" value="([a-f0-9]+)"/g)) snapshot[id] = value;
            cy.then(() => cy.makePrivateAdminAPICall("PUT", `/api/payments/${paymentKeys[0]}`, {
                type: "Payment", iMethod: "CHECK", iCheckNo: "4472", FYID: 28, FamilyID: String(families.Many), Date: `${year}-02-06`,
                FundSplit: JSON.stringify([{ FundID: "1", Amount: 120.5, NonDeductible: 0, Comment: "Building appeal" }]),
            }, 200));
            cy.freshAdminFormLogin({ enabled: true });
            cy.request(`${statements}?template=canadian`).then(({ body: page }) => cy.request({
                method: "POST", url: `${statements}/issue`, failOnStatusCode: false,
                body: { ...answers, snapshot, idempotencyKey: `stale${run}`, csrf_token: csrf(page) },
            })).then((response) => {
                expect(response.status).to.eq(400);
                const $page = Cypress.$("<div>").html(response.body);
                const fieldset = (label) => $page.find(`fieldset[data-family-id="${families[label]}"]`);
                expect(fieldset("Many").find("[data-gift-list]").prop("open"), "changed family").to.eq(true);
                expect(fieldset("One").find("[data-gift-list]").prop("open"), "unchanged family").to.eq(false);
                expect(fieldset("Many").find(`input[name="donorVerified[${families.Many}]"]`).prop("checked")).to.eq(false);
                ["monetaryOnly", "receivedDatesVerified", "includeMemo"].forEach((name) => expect($page.find(`input[name="${name}"]`).prop("checked"), name).to.eq(false));
                expect($page.find('input[name="signerAuthorized"]').prop("checked")).to.eq(true);
            });
        });
    });
});
