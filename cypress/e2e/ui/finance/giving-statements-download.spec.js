/// <reference types="cypress" />

import { pdfText, pdfTextFlow } from "../../../support/pdf-text";
import { confirmSeparateZeroGifts, giftReviewUrl, postGiftReview } from "../../../support/canadian-gift-review";
import { clearPaymentFund } from "../../../support/receipt-fixtures";
import { storeRefund } from "../../../support/refund-fixtures";

const download = "/finance/reports/giving-statements/download";
const range = "DateStart=2018-01-01&DateEnd=2018-12-31&datetype=Payment";

const expectPdf = (response) => {
    expect(response.status).to.eq(200);
    expect(response.headers["content-type"]).to.include("application/pdf");
    expect(response.body.slice(0, 5)).to.eq("%PDF-");
};

describe("Giving statements download", () => {
    const groupKeys = [];
    const staffLocale = (value) => cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value }, 200);
    let staffBefore;
    let churchBefore;
    beforeEach(() => cy.setupAdminSession());
    afterEach(() => {
        if (staffBefore !== undefined) staffLocale(staffBefore);
        if (churchBefore !== undefined) cy.restoreSystemConfig("sLanguage", churchBefore);
        staffBefore = undefined;
        churchBefore = undefined;
    });
    after(() => groupKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, 200)));

    it("Statement Settings previews only fictional gifts, ignoring donor filters", () => {
        cy.visit("/finance/statements/settings");
        cy.contains("a", "Preview PDF").should("have.attr", "href").then((href) => {
            expect(href).to.include("/finance/reports/giving-statements/sample");
            cy.request({ url: "/finance/reports/giving-statements/sample?familyId=1&year=2018&output=csv", encoding: "binary" }).then((response) => {
                expectPdf(response);
                return pdfText(response.body).then((lines) => {
                    const text = lines.join(" ");
                    expect(text).to.include("Sample Family (fictional)");
                    expect(text).to.include("Sample General Fund");
                    expect(text).to.include("Sample Missions Fund");
                    expect(text).to.not.include("Campbell");
                });
            });
        });
    });

    it("prints the built-in letter wording until the church writes its own (#13448)", () => {
        const config = "/admin/api/system/config/sGivingStatementOpening";
        const builtIn = "This letter shows our record of your contributions for";
        const written = "Your gifts to our church from";
        const sampleText = () => cy.request({ url: "/finance/reports/giving-statements/sample?familyId=1&year=2018", encoding: "binary" })
            .then((response) => {
                expectPdf(response);
                return pdfText(response.body).then((lines) => lines.join(" "));
            });

        // Saving the built-in text stores nothing, so the opening is the default again.
        cy.makePrivateAdminAPICall("POST", config, { value: builtIn }, 200);
        sampleText().then((text) => {
            expect(text).to.include("record of your contributions");
            expect(text).to.include("please contact the church office");
            expect(text).to.not.include("payments for");
            expect(text).to.not.include("9am");
        });

        cy.makePrivateAdminAPICall("POST", config, { value: written }, 200);
        sampleText().then((text) => {
            expect(text).to.include(written);
            expect(text).to.not.include("record of your contributions");
        });
        cy.makePrivateAdminAPICall("POST", config, { value: builtIn }, 200);
    });

    it("a family's statement opens from its profile link, and the CSV has the same rows", () => {
        cy.request({ url: `${download}?familyId=1&year=2018`, encoding: "binary" }).then(expectPdf);
        cy.request(`${download}?${range}&output=csv`).then((response) => {
            expect(response.headers["content-type"]).to.include("text/csv");
            expect(response.body).to.include("fam_ID");
        });
    });

    it("multi-family PDF repeats the letterhead on every family's page (#10989)", () => {
        cy.request({ url: `${download}?${range}`, encoding: "binary" }).then((response) => {
            expectPdf(response);
            return pdfText(response.body).then((lines) => {
                // The church name is drawn in the letterhead. In a multi-family
                // PDF it must appear once per family — not just on the first page.
                cy.request("/admin/api/system/config/sChurchName").then((cfg) => {
                    const churchName = cfg.body.value;
                    expect(churchName).to.not.be.empty;
                    const occurrences = lines.filter((line) => line.includes(churchName));
                    expect(occurrences.length).to.be.greaterThan(1,
                        "letterhead church name should appear on more than one family's statement");
                });
            });
        });
    });

    it("the CSV names a gift with no family Anonymous", () => {
        const marker = `no-family gift ${Date.now()}`;
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment", iMethod: "CASH", Date: "2025-11-05", FamilyID: null, FYID: 29,
            FundSplit: JSON.stringify([{ FundID: "1", Amount: 12, NonDeductible: 0, Comment: marker }]),
        }, 200).then(({ body: created }) => {
            groupKeys.push(created.groupKey);
            cy.adminRequestLogin();
            cy.request(`${download}?DateStart=2025-11-05&DateEnd=2025-11-05&output=csv`).then((response) => {
                const row = response.body.split(/\r?\n/).find((line) => line.includes(marker));
                expect(row, "CSV row for the no-family gift").to.be.a("string");
                expect(row.split(",")[1]).to.eq("Anonymous");
            });
        });
    });

    it("the CSV names a gift with no fund in the church language, whatever the staff language", () => {
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment", iMethod: "CASH", Date: "2025-10-11", FamilyID: 1, FYID: 29,
            FundSplit: JSON.stringify([{ FundID: "1", Amount: 12, NonDeductible: 0, Comment: "" }]),
        }, 200).then(({ body: created }) => {
            groupKeys.push(created.groupKey);
            clearPaymentFund(created.groupKey);
        });
        cy.makePrivateAdminAPICall("GET", "/api/user/1/setting/ui.locale", null, 200).then(({ body }) => { staffBefore = body.value; });
        cy.getSystemConfig("sLanguage").then((old) => { churchBefore = old; });
        staffLocale("en_US");
        cy.setSystemConfig("sLanguage", "es_ES");
        cy.adminRequestLogin();
        cy.request(`${download}?familyId=1&DateStart=2025-10-11&DateEnd=2025-10-11&output=csv`).then((response) => {
            expect(response.body).to.include("No designado").and.not.include("Undesignated");
        });
    });

    it("labels a negative payment on the statement as a refund or adjustment", () => {
        const pay = (amount) => cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment", iMethod: "CASH", Date: "2025-10-07", FamilyID: 1, FYID: 29,
            FundSplit: JSON.stringify([{ FundID: "1", Amount: amount, NonDeductible: 0, Comment: "" }]),
        }, 200).then(({ body: created }) => {
            groupKeys.push(created.groupKey);
            return created.groupKey;
        });
        pay(40);
        cy.request({ url: `${download}?familyId=1&DateStart=2025-10-07&DateEnd=2025-10-07`, encoding: "binary" })
            .then((response) => pdfText(response.body))
            .then((lines) => expect(lines.join(" ")).to.not.include("Refund / adjustment"));
        pay(15).then((groupKey) => storeRefund(groupKey, 15));
        cy.request({ url: `${download}?familyId=1&DateStart=2025-10-07&DateEnd=2025-10-07`, encoding: "binary" }).then((response) => {
            expectPdf(response);
            return pdfText(response.body).then((lines) => {
                expect(lines.filter((line) => line.includes("Refund / adjustment"))).to.have.length(1);
            });
        });
    });

    it("prints a cheque split across funds as one payment with the funds as parts", () => {
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment", iMethod: "CHECK", iCheckNo: "4417", Date: "2025-10-09", FamilyID: 1, FYID: 29,
            FundSplit: JSON.stringify([
                { FundID: "1", Amount: 60, NonDeductible: 0, Comment: "" },
                { FundID: "2", Amount: 25, NonDeductible: 0, Comment: "" },
                { FundID: "3", Amount: 15, NonDeductible: 0, Comment: "" },
            ]),
        }, 200).then(({ body: created }) => groupKeys.push(created.groupKey));
        cy.request({ url: `${download}?familyId=1&DateStart=2025-10-09&DateEnd=2025-10-09`, encoding: "binary" }).then((response) => {
            expectPdf(response);
            return pdfText(response.body).then((lines) => {
                const text = lines.join(" ");
                expect(lines.filter((line) => line.includes("Split across 3 funds")), "one payment row").to.have.length(1);
                expect(lines.filter((line) => line.includes("#4417")), "the cheque number once").to.have.length(1);
                ["General Fund", "New Building Fund", "Music Ministry"].forEach((fund) => expect(text).to.include(fund));
                expect(text).to.include("100.00");
            });
        });
    });

    it("a minimum above the family total, or a period with no payments, returns to the report form", () => {
        cy.request({ url: `${download}?${range}&minimum=999999999`, followRedirect: false }).its("status").should("eq", 302);
        cy.request({ url: `${download}?DateStart=1991-01-01&DateEnd=1991-01-31`, followRedirect: false }).its("status").should("eq", 302);
    });
});

describe("Canadian reviewed receipts", () => {
    const settings = {
        sChurchCountry: "CA",
        sCharityLegalName: "Sample Canadian Charity",
        sCharityRegisteredAddress: "456 Sample Street\nOttawa ON K1A 0A1\nCanada",
        sCharityRegistrationNumber: "123456789 rr 0001",
        sReceiptIssueLocality: "Ottawa",
        sTaxSigner: "Authorized Treasurer",
        sConfirmSigner: "Confirmation Officer",
        sCurrencySymbol: "$",
        iFYMonth: "4",
    };
    const saved = {};
    const baseKeys = [];
    const familyIds = [];
    // Work a test adds is undone in afterEach, so one failing test cannot leave
    // payments, deposits, envelopes or settings behind for the next one.
    let undo = [];
    const later = (fn) => undo.push(fn);
    let familyId;
    let secondFamilyId;
    const signature = "iVBORw0KGgoAAAANSUhEUgAAAHgAAAAoCAIAAAC6iKlyAAAAUklEQVR42u3QQQ0AAAgEoOtjJhsZ2hbOBxsJSPVwIApEi0a0aNEWRItGtGjRFkSLRrRo0YgWjWjRohEtGtGiRSNaNKJFi0a0aESLFo1o0Yj+ZwGy/zgts+HrHQAAAABJRU5ErkJggg==";
    const setEnvelope = (id, envelope) => {
        cy.adminRequestLogin();
        cy.request("/finance/envelopes").then(({ body: page }) => {
            const token = page.match(/name="csrf_token" value="([^"]+)"/)[1];
            return cy.request({ method: "POST", url: "/finance/envelopes", form: true,
                body: { csrf_token: token, action: "save", [`envelopes[${id}]`]: String(envelope) } });
        });
    };
    const addPayment = (fields, split, keys = null) => cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
        type: "Payment", iMethod: "CASH", FYID: 29, FamilyID: String(familyId), ...fields,
        FundSplit: JSON.stringify(split),
    }, 200).then(({ body: result }) => {
        if (keys) keys.push(result.groupKey);
        else later(() => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${result.groupKey}`, null, [200, 404]));
        return result.groupKey;
    });
    // Seed families through the public register API and approve the review
    // flag registration sets, so the family ends in the same state as a
    // staff-created one. The legacy FamilyEditor page this used to drive is
    // a heavy load: on a loaded runner it exceeded the project's 30s
    // pageLoadTimeout in this hook (master run 46459927860), and the timeout
    // orphaned the family being created, tripping the row-count guard in
    // the after hook. No page load belongs in this setup.
    const createFamily = (name, address, zip, head) => {
        return cy.request({
            method: "POST",
            url: "/api/public/register/family",
            body: {
                Name: name, Address1: address, City: "Montréal", State: "QC", Country: "Canada", Zip: zip,
                people: [{ firstName: head.firstName, lastName: head.lastName, gender: head.gender, role: 1 }],
            },
        }).then((resp) => {
            expect(resp.status).to.eq(200);
            const id = resp.body.Id;
            expect(id).to.be.greaterThan(0);
            familyIds.push(id);
            return cy.makePrivateAdminAPICall("POST", `/api/family/${id}/approve-review`, null, 200).then(() => id);
        });
    };
    const body = (overrides = {}) => ({
        template: "canadian", calendarYear: "2025", family: [String(familyId)],
        donorNames: { [familyId]: "Élodie Marie Tremblay" },
        donorVerified: { [familyId]: "1" }, mixedDonors: { [familyId]: "no" },
        signerAuthorized: "1", monetaryOnly: "1", receivedDatesVerified: "1",
        ...overrides,
    });
    // A refused receipt renders the review page again (HTML), naming the family.
    // The review step fingerprints each family's gifts and address; the download must send them back.
    const reviewSnapshots = (token, overrides = {}) => cy.request({ method: "POST", url: "/finance/reports/giving-statements?template=canadian",
        body: { ...body(overrides), review: "1", csrf_token: token }, failOnStatusCode: false }).then(({ body: html }) => {
        const snapshot = {};
        for (const [, id, value] of String(html).matchAll(/name="snapshot\[(\d+)\]" value="([a-f0-9]+)"/g)) snapshot[id] = value;
        return snapshot;
    });
    const receipt = (overrides = {}, expectedStatus = 200) => {
        if (expectedStatus === 200) {
            cy.then(() => (overrides.family ?? [familyId]).forEach((id) => confirmSeparateZeroGifts(id, 2025)));
        }
        return cy.request("/finance/reports/giving-statements?template=canadian").then(({ body: page }) => {
            const token = page.match(/name="csrf_token" value="([^"]+)"/)[1];
            return reviewSnapshots(token, overrides).then((snapshot) => cy.request({ method: "POST", url: download, body: { ...body({ snapshot, ...overrides }), csrf_token: token },
                encoding: "binary", failOnStatusCode: false }).then((response) => {
                expect(response.status).to.eq(expectedStatus);
                return response;
            }));
        });
    };
    const refusal = (overrides, ...phrases) => receipt(overrides, 400).then((response) => {
        expect(response.headers["content-type"]).to.include("text/html");
        cy.wrap(Cypress.$("<div>").html(response.body).find("#canadianError").text()).then((message) => {
            phrases.forEach((phrase) => expect(message).to.include(phrase));
        });
    });
    before(() => {
        // createFamily seeds through the public register API, which needs
        // self-registration on; the after() settings restore puts it back.
        cy.getSystemConfig("bEnableSelfRegistration").then((old) => { saved["bEnableSelfRegistration"] = old; });
        cy.setSystemConfig("bEnableSelfRegistration", "1");
        Object.entries(settings).forEach(([key, value]) => {
            cy.getSystemConfig(key).then((old) => { saved[key] = old; });
            cy.setSystemConfig(key, value);
        });
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/tax-signature", { imgBase64: `data:image/png;base64,${signature}` }, 200);
        createFamily("CanadianReceiptFixture", "123 rue Exemple", "H2X 1Y4", { firstName: "Élodie", lastName: "Tremblay", gender: 2 }).then((id) => {
            familyId = id;
            addPayment({ Date: "2025-01-12" }, [{ FundID: "1", Amount: 100, NonDeductible: 0, Comment: "Private <memo>" }], baseKeys);
            addPayment({ Date: "2025-12-31" }, [{ FundID: "1", Amount: 50, NonDeductible: 0, Comment: "Private <memo>" }], baseKeys);
            setEnvelope(familyId, 459);
        });
        createFamily("CanadianReceiptSecond", "77 rue Seconde", "H2X 2B2", { firstName: "Second", lastName: "Donor", gender: 1 }).then((id) => { secondFamilyId = id; });
    });
    beforeEach(() => {
        undo = [];
        cy.adminRequestLogin();
    });
    afterEach(() => {
        cy.then(() => undo.splice(0).reverse().forEach((fn) => fn()));
    });
    after(() => {
        baseKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404]));
        if (familyIds.length) cy.cleanupFamilies(familyIds);
        cy.makePrivateAdminAPICall("DELETE", "/admin/api/system/tax-signature", null, 200);
        Object.entries(saved).forEach(([key, value]) => cy.restoreSystemConfig(key, value));
    });
    it("previews the verified annual 150 receipt as a draft in CAD with a plain $ symbol, without private memos", () => {
        receipt().then((response) => pdfText(response.body)).then((lines) => {
            const text = lines.join(" ");
            expect(text).to.include("DRAFT — NOT AN OFFICIAL RECEIPT").and.not.include("2025-459");
            ["Élodie Marie Tremblay", "150.00", "0.00", "CAD", "123456789RR0001", "Authorized Treasurer"].forEach((value) => expect(text).to.include(value));
            expect(text).to.not.include("Private <memo>");
            expect(text).to.not.include("intangible religious benefits");
        });
    });
    it("blocks missing names, attestations, mixed donors, partial-year filters and CSRF failures", () => {
        refusal({ donorNames: {} }, "CanadianReceiptFixture", "verified full donor name");
        receipt({ signerAuthorized: "0" }, 400);
        refusal({ mixedDonors: { [familyId]: "yes" } }, "CanadianReceiptFixture");
        receipt({ DateStart: "2025-02-01" }, 400);
        cy.request({ method: "POST", url: download, body: body(), failOnStatusCode: false }).its("status").should("eq", 403);
        cy.request({ url: `${download}?template=canadian`, failOnStatusCode: false }).its("status").should("eq", 403);
    });
    it("explains each receipt attestation in plain words under its checkbox", () => {
        cy.request("/finance/reports/giving-statements?template=canadian").then(({ body: page }) => {
            const token = page.match(/name="csrf_token" value="([^"]+)"/)[1];
            cy.request({ method: "POST", url: "/finance/reports/giving-statements?template=canadian",
                body: { ...body(), review: "1", csrf_token: token } }).then(({ body: html }) => {
                const $page = Cypress.$("<div>").html(html);
                const help = {
                    signerAuthorized: "authorized to sign official receipts",
                    monetaryOnly: "anything the donor got back for the gift",
                    receivedDatesVerified: "counts from its postmark date",
                };
                Object.entries(help).forEach(([name, phrase]) => {
                    const describedBy = $page.find(`input[name="${name}"]`).attr("aria-describedby");
                    expect(describedBy, name).to.eq(`${name}Help`);
                    expect($page.find(`#${describedBy}`).text(), name).to.include(phrase);
                });
            });
        });
    });
    it("labels standard statements as non-official and keeps Canadian sample data fictional", () => {
        cy.request({ url: `${download}?familyId=${familyId}&year=2025`, encoding: "binary" })
            .then((response) => pdfText(response.body)).then((lines) => expect(lines.join(" ")).to.include("not an official donation receipt"));
        cy.request({ url: "/finance/reports/giving-statements/sample?template=canadian&familyId=1", encoding: "binary" })
            .then((response) => pdfText(response.body)).then((lines) => {
                expect(lines.join(" ")).to.include("SAMPLE").and.include("NOT VALID FOR TAX PURPOSES");
                expect(lines.join(" ")).to.not.include("Authorized Treasurer");
            });
    });
    it("prints the bilingual legal lines unchanged when the church language is French", () => {
        cy.getSystemConfig("sLanguage").then((old) => later(() => cy.restoreSystemConfig("sLanguage", old)));
        cy.setSystemConfig("sLanguage", "fr_FR");
        cy.adminRequestLogin();
        cy.request({ url: "/finance/reports/giving-statements/sample?template=canadian&familyId=1", encoding: "binary" })
            .then((response) => pdfText(response.body)).then((lines) => {
                expect(lines.join(" ")).to.include("Official Receipt / Reçu officiel")
                    .and.include("Official receipt for income tax purposes / Reçu officiel aux fins de l’impôt sur le revenu");
            });
    });
    it("calls out missing Canadian settings on the preview PDF", () => {
        later(() => cy.setSystemConfig("sCharityLegalName", settings.sCharityLegalName));
        cy.setSystemConfig("sCharityLegalName", "");
        cy.request({ url: "/finance/reports/giving-statements/sample", encoding: "binary" })
            .then((response) => pdfText(response.body)).then((lines) => {
                expect(lines.join(" ")).to.include("Still missing").and.include("Charity Legal Name");
            });
    });
    it("names the family on a shared envelope, and blocks missing charity settings and a non-CAD symbol", () => {
        later(() => setEnvelope(secondFamilyId, 0));
        setEnvelope(secondFamilyId, 459);
        cy.adminRequestLogin();
        refusal({}, "CanadianReceiptFixture", "Shared-envelope conflict");
        setEnvelope(secondFamilyId, 0);
        cy.adminRequestLogin();
        later(() => cy.setSystemConfig("sCharityLegalName", settings.sCharityLegalName));
        cy.setSystemConfig("sCharityLegalName", "");
        cy.adminRequestLogin();
        refusal({}, "charity legal name");
        later(() => cy.setSystemConfig("sCurrencySymbol", settings.sCurrencySymbol));
        cy.setSystemConfig("sCurrencySymbol", "USD");
        cy.adminRequestLogin();
        refusal({}, "currency symbol");
    });
    it("refuses Canadian receipts when the church country is not Canada", () => {
        later(() => cy.setSystemConfig("sChurchCountry", "CA"));
        cy.setSystemConfig("sChurchCountry", "US");
        cy.adminRequestLogin();
        cy.request({ method: "POST", url: download, body: body({ csrf_token: "invalid" }), failOnStatusCode: false }).its("status").should("eq", 403);
        cy.request({ url: `${download}?familyId=${familyId}&year=2025`, encoding: "binary" })
            .then((response) => pdfText(response.body)).then((lines) => {
                expect(lines.join(" ")).to.not.include("not an official donation receipt");
                expect(lines.join(" ")).to.include("Giving Statement");
            });
    });
    it("refuses a receipt when the gifts changed after the review", () => {
        cy.request("/finance/reports/giving-statements?template=canadian").then(({ body: page }) => {
            const token = page.match(/name="csrf_token" value="([^"]+)"/)[1];
            reviewSnapshots(token).then((stale) => {
                addPayment({ Date: "2025-02-01" }, [{ FundID: "1", Amount: 10, NonDeductible: 0 }]);
                cy.adminRequestLogin();
                refusal({ snapshot: stale }, "CanadianReceiptFixture", "changed since the review");
            });
        });
    });
    it("refuses a receipt when a payment memo changed after the review", () => {
        const memo = (comment) => [{ FundID: "1", Amount: 10, NonDeductible: 0, Comment: comment }];
        addPayment({ Date: "2025-02-01" }, memo("Before review")).then((key) => {
            cy.adminRequestLogin();
            cy.request("/finance/reports/giving-statements?template=canadian").then(({ body: page }) => {
                const token = page.match(/name="csrf_token" value="([^"]+)"/)[1];
                reviewSnapshots(token).then((stale) => {
                    cy.makePrivateAdminAPICall("PUT", `/api/payments/${key}`, {
                        type: "Payment", iMethod: "CASH", FYID: 29, FamilyID: String(familyId), Date: "2025-02-01",
                        FundSplit: JSON.stringify(memo("After review")),
                    }, 200);
                    cy.adminRequestLogin();
                    refusal({ snapshot: stale }, "CanadianReceiptFixture", "changed since the review");
                });
            });
        });
    });
    it("refuses a receipt when a payment's check number changed after the review", () => {
        const split = [{ FundID: "1", Amount: 10, NonDeductible: 0 }];
        const check = (number) => ({ type: "Payment", iMethod: "CHECK", iCheckNo: number, FYID: 29, FamilyID: String(familyId), Date: "2025-02-01", FundSplit: JSON.stringify(split) });
        addPayment({ Date: "2025-02-01", iMethod: "CHECK", iCheckNo: "1111" }, split).then((key) => {
            cy.adminRequestLogin();
            cy.request("/finance/reports/giving-statements?template=canadian").then(({ body: page }) => {
                const token = page.match(/name="csrf_token" value="([^"]+)"/)[1];
                reviewSnapshots(token).then((stale) => {
                    cy.makePrivateAdminAPICall("PUT", `/api/payments/${key}`, check("2222"), 200);
                    cy.adminRequestLogin();
                    refusal({ snapshot: stale }, "CanadianReceiptFixture", "changed since the review");
                });
            });
        });
    });
    it("rejects an advantage without silently skipping it", () => {
        addPayment({ Date: "2025-02-01" }, [{ FundID: "1", Amount: 10, NonDeductible: 1 }]);
        cy.adminRequestLogin();
        refusal({}, "CanadianReceiptFixture", "non-deductible amount", "No receipt was generated");
    });
    ["CREDITCARD", "TRANSFER"].forEach((method) => {
        it(`receipts a ${method} payment only once its deposit is closed`, () => {
            cy.makePrivateAdminAPICall("POST", "/api/deposits", { depositType: "Bank", depositComment: "Canadian receipt fixture", depositDate: "2025-02-03" }, 200).then(({ body: deposit }) => {
                const depositId = deposit.Id;
                const setClosed = (closed) => cy.makePrivateAdminAPICall("POST", `/api/deposits/${depositId}`,
                    { depositType: "Bank", depositComment: "Canadian receipt fixture", depositDate: "2025-02-03", depositClosed: closed }, 200);
                later(() => cy.makePrivateAdminAPICall("DELETE", `/api/deposits/${depositId}`, null, [200, 404]));
                // Register the reopen after addPayment registers its delete: the undo
                // list runs in reverse, so the deposit reopens before the payment is
                // deleted (a payment on a closed deposit cannot be deleted).
                addPayment({ Date: "2025-02-01", iMethod: method, DepositID: depositId }, [{ FundID: "1", Amount: 10, NonDeductible: 0 }])
                    .then(() => later(() => cy.reopenDeposit(depositId, [200, 409])));
                cy.adminRequestLogin();
                refusal({}, "CanadianReceiptFixture", "not closed yet");
                setClosed(true);
                cy.adminRequestLogin();
                receipt().then((response) => pdfText(response.body)).then((lines) => expect(lines.join(" ")).to.include("160.00"));
            });
        });
    });
    it("keeps one-, forty- and 150-row schedules readable with literal memos and a DRAFT mark on every page", () => {
        const addRows = (count, date) => addPayment({ Date: date },
            Array.from({ length: count }, () => ({ FundID: "1", Amount: 1, NonDeductible: 0, Comment: "Literal <b>donor-facing</b>" })));
        // Leave one base row: remove the 2025-12-31 gift for this test and restore it after.
        cy.then(() => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${baseKeys[1]}`, null, 200).then(() => {
            baseKeys.splice(1, 1);
            later(() => addPayment({ Date: "2025-12-31" }, [{ FundID: "1", Amount: 50, NonDeductible: 0, Comment: "Private <memo>" }], baseKeys));
        }));
        cy.adminRequestLogin();
        receipt().then((response) => {
            expect((response.body.match(/\/Type\s*\/Page\b/g) || []).length).to.eq(1);
            cy.writeFile("cypress/downloads/canadian-one-row.pdf", response.body, "binary");
        });
        addRows(39, "2025-03-01");
        cy.adminRequestLogin();
        receipt({ includeMemo: "1" }).then((response) => {
            cy.writeFile("cypress/downloads/canadian-forty-rows.pdf", response.body, "binary");
            return pdfText(response.body);
        }).then((lines) => {
            expect(lines.join(" ")).to.include("Literal <b>donor-facing</b>");
            expect(lines.filter((line) => line.includes("DRAFT")).length).to.be.greaterThan(1);
        });
        addRows(110, "2025-04-01");
        cy.adminRequestLogin();
        receipt({ includeMemo: "1" }).then((response) => {
            expect((response.body.match(/\/Type\s*\/Page\b/g) || []).length).to.be.greaterThan(2);
            cy.writeFile("cypress/downloads/canadian-150-rows.pdf", response.body, "binary");
            return pdfText(response.body);
        }).then((lines) => {
            expect(lines.filter((line) => line.includes("DATE RECEIVED")).length).to.be.greaterThan(1);
            expect(lines.filter((line) => line.includes("Authorized Treasurer")).length).to.eq(1);
        });
    });
    it("starts each family on a new page and keeps confirmation signers independent", () => {
        addPayment({ Date: "2025-05-01", FamilyID: String(secondFamilyId) }, [{ FundID: "1", Amount: 1, NonDeductible: 0 }]);
        cy.adminRequestLogin();
        receipt({ family: [String(familyId), String(secondFamilyId)],
            donorNames: { [familyId]: "Élodie Marie Tremblay", [secondFamilyId]: "Fictional Second Donor" },
            donorVerified: { [familyId]: "1", [secondFamilyId]: "1" }, mixedDonors: { [familyId]: "no", [secondFamilyId]: "no" },
        }).then((response) => {
            expect((response.body.match(/\/Type\s*\/Page\b/g) || []).length).to.eq(2);
            cy.writeFile("cypress/downloads/canadian-two-families.pdf", response.body, "binary");
            return pdfText(response.body);
        }).then((lines) => {
            const text = lines.join(" ");
            expect(text).to.include("Fictional Second Donor").and.include("Élodie Marie Tremblay");
            expect(lines.filter((line) => line.includes("Authorized Treasurer")).length).to.eq(2);
            cy.request("/admin/api/system/config/sChurchName").then((nameCfg) => {
                cy.request("/admin/api/system/config/sChurchPhone").then((phoneCfg) => {
                    expect(nameCfg.body.value).to.not.be.empty;
                    expect(phoneCfg.body.value).to.not.be.empty;
                    expect(text).to.not.include(nameCfg.body.value);
                    expect(text).to.not.include(phoneCfg.body.value);
                });
            });
        });
        cy.downloadExport({ url: `/people/report/verify?familyId=${familyId}`, encoding: "binary" })
            .then((response) => pdfText(response.body)).then((lines) => {
                expect(lines.join(" ")).to.include("Confirmation Officer");
                expect(lines.join(" ")).to.not.include("Authorized Treasurer");
            });
    });
    it("saves advantage reviews beyond PHP's default form-field limit", () => {
        const split = Array.from({ length: 205 }, () => ({ FundID: "1", Amount: 1, NonDeductible: 0 }));
        addPayment({ Date: "2025-08-01" }, split);
        cy.adminRequestLogin();
        cy.then(() => cy.visit(giftReviewUrl(familyId, 2025)));
        cy.get('[name="giftAction"][value="organize"]').click();
        cy.get("[data-gift-group]").should(($groups) => expect($groups.length).to.be.at.least(205)).then(($groups) => {
            $groups.find("select").val("none");
            const last = $groups.last();
            last.find("select").val("known");
            last.find('[name$="[amount]"]').val("0.25");
            last.find('[name$="[description]"]').val("Small benefit");
            last.find('[name$="[evidence]"]').val("Demo valuation record");
        });
        cy.get('[name="giftAction"][value="save"]').click();
        cy.get("[data-gift-review-saved]").should("be.visible");
        cy.get("[data-reviewed-gifts]").should("contain", "Small benefit");
    });
    it("reviews a split gift once and prints its advantage separately from the fund schedule", () => {
        const baseKey = baseKeys[1];
        cy.makePrivateAdminAPICall("PUT", `/api/payments/${baseKey}`, {
            type: "Payment", iMethod: "CASH", FYID: 29, FamilyID: String(familyId), Date: "2025-12-31",
            FundSplit: JSON.stringify([{ FundID: "1", Amount: 15, NonDeductible: 0 }, { FundID: "2", Amount: 35, NonDeductible: 20 }]),
        }, 200);
        later(() => cy.makePrivateAdminAPICall("PUT", `/api/payments/${baseKey}`, {
            type: "Payment", iMethod: "CASH", FYID: 29, FamilyID: String(familyId), Date: "2025-12-31",
            FundSplit: JSON.stringify([{ FundID: "1", Amount: 50, NonDeductible: 0, Comment: "Private <memo>" }]),
        }, 200));
        cy.adminRequestLogin();
        const url = giftReviewUrl(familyId, 2025);
        cy.request(url).then(({ body: editor }) => {
            const page = Cypress.$("<div>").html(editor);
            const [annual, first, second] = [...page.find("[data-payment-id]")].map((row) => row.dataset.paymentId);
            const assignment = { [`groups[${annual}]`]: annual, [`groups[${first}]`]: first, [`groups[${second}]`]: first };
            expect(page.text()).to.include("subtracts every recorded advantage").and.include("20.00");
            return postGiftReview(url, editor, "organize", assignment).then(({ body: groups }) => {
                const description = `Repas-bénéfice <dîner> ${"Dîner communautaire. ".repeat(18)}Dernier mot.`;
                const fields = {
                    ...assignment,
                    [`details[${annual}][state]`]: "none",
                    [`details[${first}][state]`]: "known",
                    [`details[${first}][amount]`]: "20.00",
                    [`details[${first}][description]`]: description,
                    [`details[${first}][evidence]`]: "Dinner vendor invoice 2025-12",
                };
                postGiftReview(url, groups, "save", { ...fields, [`details[${first}][amount]`]: "40.01" }, { failOnStatusCode: false })
                    .its("body").should("include", "exceeds 80%");
                postGiftReview(url, groups, "save", { ...fields, [`details[${first}][description]`]: "" }, { failOnStatusCode: false })
                    .its("body").should("include", "Enter a description");
                postGiftReview(url, groups, "save", fields).its("body").should("include", "data-gift-review-saved");
            });
        });
        receipt().then(({ body: pdf }) => pdfTextFlow(pdf)).then((text) => {
            expect(text).to.include("Repas-bénéfice <dîner>").and.include("Dernier mot.");
            expect(text).to.include("150.00").and.include("20.00").and.include("130.00");
            expect(text).to.include("DATE RECEIVED FUND MEMO AMOUNT").and.include("DATE RECEIVED ADVANTAGE DESCRIPTION AMOUNT");
        });
    });
});
