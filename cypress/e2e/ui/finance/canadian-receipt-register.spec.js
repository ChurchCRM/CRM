/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";
import { clearPaymentFund } from "../../../support/receipt-fixtures";

const statements = "/finance/reports/giving-statements";
const issueUrl = `${statements}/issue`;
const register = "/finance/receipts";
const year = 2024;

const sha256 = (binary) =>
    crypto.subtle.digest("SHA-256", Uint8Array.from(binary, (c) => c.charCodeAt(0))).then((digest) =>
        Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, "0")).join(""),
    );
const newKey = () => `cypress-${Date.now()}-${Math.random().toString(16).slice(2, 10)}`;
const csrf = (html) => html.match(/name="csrf_token" value="([^"]+)"/)[1];
const original = (id) => cy.request({ url: `${register}/${id}/original`, encoding: "binary", failOnStatusCode: false });
const copy = (id) => cy.request({ url: `${register}/${id}/copy`, encoding: "binary", failOnStatusCode: false });
// One page whose donor name sits in an annotation, as some earlier systems export receipts.
const pdfWithAnnotation = (annotation, { form = false } = {}) => {
    const content = "BT /F1 12 Tf 72 720 Td (Official receipt) Tj ET";
    const appearance = "0 0 1 rg 0 0 328 20 re f";
    const objects = [
        `<< /Type /Catalog /Pages 2 0 R${form ? " /AcroForm << /Fields [4 0 R] >>" : ""} >>`,
        "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 5 0 R /Resources << /Font << /F1 6 0 R >> >> /Annots [4 0 R] >>",
        annotation,
        `<< /Length ${content.length} >>\nstream\n${content}\nendstream`,
        "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
        `<< /Type /XObject /Subtype /Form /BBox [0 0 328 20] /Length ${appearance.length} >>\nstream\n${appearance}\nendstream`,
    ];
    let pdf = "%PDF-1.4\n";
    const offsets = objects.map((body, index) => {
        const offset = pdf.length;
        pdf += `${index + 1} 0 obj\n${body}\nendobj\n`;
        return offset;
    });
    const xref = pdf.length;
    const rows = offsets.map((offset) => `${String(offset).padStart(10, "0")} 00000 n \n`).join("");
    return `${pdf}xref\n0 ${objects.length + 1}\n0000000000 65535 f \n${rows}trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`;
};

describe("Canadian receipt register", () => {
    const settings = {
        sChurchCountry: "CA",
        // The display letterhead differs from the legal name, so the receipt must not print it.
        sChurchName: "Riverside Fellowship Display Name",
        sChurchPhone: "555 0199",
        sCharityLegalName: "Sample Canadian Charity",
        sCharityRegisteredAddress: "456 Sample Street\nOttawa ON K1A 0A1\nCanada",
        sCharityRegistrationNumber: "123456789RR0001",
        sReceiptIssueLocality: "Ottawa",
        sTaxSigner: "Authorized Treasurer",
        sCurrencySymbol: "$",
        sCanadianReceiptArchivePath: "/tmp/churchcrm-receipt-archive-cypress",
        bEnableSelfRegistration: "1",
    };
    const saved = {};
    const paymentKeys = [];
    const familyIds = [];
    const signature = "iVBORw0KGgoAAAANSUhEUgAAAHgAAAAoCAIAAAC6iKlyAAAAUklEQVR42u3QQQ0AAAgEoOtjJhsZ2hbOBxsJSPVwIApEi0a0aNEWRItGtGjRFkSLRrRo0YgWjWjRohEtGtGiRSNaNKJFi0a0aESLFo1o0Yj+ZwGy/zgts+HrHQAAAABJRU5ErkJggg==";
    // A fresh envelope per run keeps serials unique on a database that is not reset between runs.
    const envelope = 100000 + Math.floor(Math.random() * 800000);
    const secondEnvelope = envelope + 1;
    let familyId;
    let secondFamilyId;
    let firstReceipt;
    // The administrator's own UI language, put back after a test that changed it.
    let staffBefore;
    const staffLocale = (value) => cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value }, 200);
    const firstKey = newKey();

    const createFamily = (name, head) =>
        cy.request({
            method: "POST",
            url: "/api/public/register/family",
            body: {
                Name: name, Address1: "123 rue Exemple", City: "Montréal", State: "QC", Country: "Canada", Zip: "H2X 1Y4",
                people: [{ firstName: head, lastName: name, gender: 2, role: 1 }],
            },
        }).then(({ body }) => {
            familyIds.push(body.Id);
            return cy.makePrivateAdminAPICall("POST", `/api/family/${body.Id}/approve-review`, null, 200).then(() => body.Id);
        });
    const addPayment = (family, date, amount) =>
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment", iMethod: "CASH", FYID: 28, FamilyID: String(family), Date: date,
            FundSplit: JSON.stringify([{ FundID: "1", Amount: amount, NonDeductible: 0 }]),
        }, 200).then(({ body }) => paymentKeys.push(body.groupKey));
    const setEnvelope = (id, value) => {
        cy.freshAdminFormLogin({ enabled: true });
        cy.request("/finance/envelopes").then(({ body: page }) => cy.request({
            method: "POST", url: "/finance/envelopes", form: true,
            body: { csrf_token: csrf(page), action: "save", [`envelopes[${id}]`]: String(value) },
        }));
    };
    const answers = (ids, names) => ({
        template: "canadian", calendarYear: String(year), family: ids.map(String),
        donorNames: Object.fromEntries(ids.map((id, i) => [id, names[i]])),
        donorVerified: Object.fromEntries(ids.map((id) => [id, "1"])),
        mixedDonors: Object.fromEntries(ids.map((id) => [id, "no"])),
        signerAuthorized: "1", monetaryOnly: "1", receivedDatesVerified: "1",
    });
    // Review, then issue what was reviewed, as the review form does.
    const issue = (ids, names, key = newKey(), status = 200, overrides = {}) =>
        cy.request(`${statements}?template=canadian`).then(({ body: page }) => {
            const token = csrf(page);
            return cy.request({ method: "POST", url: `${statements}?template=canadian`, failOnStatusCode: false,
                body: { ...answers(ids, names), ...overrides, review: "1", csrf_token: token } }).then(({ body: html }) => {
                const snapshot = {};
                for (const [, id, value] of String(html).matchAll(/name="snapshot\[(\d+)\]" value="([a-f0-9]+)"/g)) snapshot[id] = value;
                return cy.request({ method: "POST", url: issueUrl, failOnStatusCode: false,
                    body: { ...answers(ids, names), ...overrides, snapshot, idempotencyKey: key, csrf_token: token } }).then((response) => {
                    expect(response.status).to.eq(status);
                    return response;
                });
            });
        });
    const issuedId = (html) => Number(String(html).match(/\/finance\/receipts\/(\d+)\/original/)[1]);
    const detail = (id) => cy.request(`${register}/${id}`).then(({ body }) => Cypress.$("<div>").html(body));
    const registerPost = (path, body, options = {}) =>
        cy.request(register).then(({ body: page }) => cy.request({ method: "POST", url: `${register}${path}`, form: true,
            body: { ...body, csrf_token: csrf(page) }, ...options }));

    before(() => {
        Object.entries(settings).forEach(([key, value]) => {
            cy.getSystemConfig(key).then((old) => { saved[key] = old; });
            cy.setSystemConfig(key, value);
        });
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/tax-signature", { imgBase64: `data:image/png;base64,${signature}` }, 200);
        createFamily("RegisterFixture", "Élodie").then((id) => {
            familyId = id;
            addPayment(id, `${year}-02-10`, 100);
            addPayment(id, `${year}-11-20`, 25);
            setEnvelope(id, envelope);
        });
        createFamily("RegisterSecond", "Second").then((id) => {
            secondFamilyId = id;
            addPayment(id, `${year}-03-01`, 40);
            addPayment(id, `${year}-04-01`, 60);
            setEnvelope(id, secondEnvelope);
        });
        cy.freshAdminFormLogin({ enabled: true });
        registerPost("/reconcile", { year: String(year), acknowledge: "1" });
    });
    beforeEach(() => cy.freshAdminFormLogin({ enabled: true }));
    afterEach(() => {
        if (staffBefore !== undefined) {
            staffLocale(staffBefore);
            staffBefore = undefined;
        }
        if ("sLanguage" in saved) cy.restoreSystemConfig("sLanguage", saved.sLanguage);
    });
    after(() => {
        cy.freshAdminFormLogin({ enabled: true });
        paymentKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404]));
        if (familyIds.length) cy.cleanupFamilies(familyIds);
        cy.makePrivateAdminAPICall("DELETE", "/admin/api/system/tax-signature", null, 200);
        Object.entries(saved).forEach(([key, value]) => cy.restoreSystemConfig(key, value));
    });

    it("issues a numbered receipt and keeps its original byte for byte after the sources change", () => {
        issue([familyId], ["Élodie Marie Tremblay"], firstKey).then(({ body }) => {
            expect(body).to.include(`${year}-${envelope}`).and.include('data-ok="1"');
            firstReceipt = issuedId(body);
            return original(firstReceipt);
        }).then((first) => {
            expect(first.status).to.eq(200);
            expect(first.headers["content-type"]).to.include("application/pdf");
            expect((first.body.match(/\/Type\s*\/Page\b/g) || []).length).to.eq(1);
            pdfText(first.body).then((lines) => {
                const text = lines.join(" ");
                [`${year}-${envelope}`, "Élodie Marie Tremblay", "125.00", "Authorized Treasurer", "Reçu officiel"].forEach((value) => expect(text).to.include(value));
                expect(text).to.not.include("DRAFT");
                expect(text).to.include("Amount of advantages").and.not.include("None / Aucun");
                expect(text).to.include("Sample Canadian Charity").and.not.include("Riverside Fellowship Display Name").and.not.include("555 0199");
            });
            cy.wrap(sha256(first.body)).then((hash) => {
                detail(firstReceipt).then(($page) => expect($page.find("#originalSha").text().trim()).to.eq(hash));
            });
            cy.setSystemConfig("sTaxSigner", "Somebody Else");
            setEnvelope(familyId, envelope + 7);
            addPayment(familyId, `${year}-12-01`, 5);
            cy.freshAdminFormLogin({ enabled: true });
            original(firstReceipt).then((again) => expect(again.body).to.eq(first.body));
            detail(firstReceipt).then(($page) => expect($page.find("[data-review-flag]").text()).to.include("after the receipt was issued"));
            cy.setSystemConfig("sTaxSigner", settings.sTaxSigner);
            setEnvelope(familyId, envelope);
        });
    });

    it("gives the donor a copy marked on every page and leaves the original untouched", () => {
        detail(firstReceipt).then(($page) => {
            expect($page.find("#downloadCopy").attr("href")).to.match(new RegExp(`/finance/receipts/${firstReceipt}/copy$`));
            expect($page.find("#downloadCopy").hasClass("btn-primary")).to.eq(true);
            expect($page.find("#downloadOriginal").hasClass("btn-outline-secondary")).to.eq(true);
            const fingerprint = $page.find("#originalSha").text().trim();
            copy(firstReceipt).then((response) => {
                expect(response.status).to.eq(200);
                expect(response.headers["content-type"]).to.include("application/pdf");
                expect(response.headers["content-disposition"]).to.include("-COPY");
                expect((response.body.match(/\/Type\s*\/Page\b/g) || []).length).to.eq(1);
                pdfText(response.body).then((lines) => {
                    const text = lines.join(" ");
                    ["COPY — not a second receipt / COPIE — pas un second reçu", `${year}-${envelope}`, "Élodie Marie Tremblay", "Reçu officiel"].forEach((value) =>
                        expect(text).to.include(value),
                    );
                });
                cy.wrap(sha256(response.body)).should("not.eq", fingerprint);
            });
            original(firstReceipt).then((response) => {
                cy.wrap(sha256(response.body)).should("eq", fingerprint);
                pdfText(response.body).then((lines) => expect(lines.join(" ")).to.not.include("COPIE"));
            });
            detail(firstReceipt).then(($after) => {
                expect($after.find("#originalSha").text().trim()).to.eq(fingerprint);
                expect($after.text()).to.include("Copy downloaded.");
            });
        });
    });

    it("returns the first result for a repeated request and refuses a second receipt for the same year", () => {
        issue([familyId], ["Élodie Marie Tremblay"], firstKey).then(({ body }) => {
            expect(body).to.include("already issued by this request");
            expect(issuedId(body)).to.eq(firstReceipt);
        });
        // Finishing a receipt another request already issued reports it and changes nothing.
        detail(firstReceipt).then(($before) => {
            const sha = $before.find("#originalSha").text().trim();
            registerPost(`/${firstReceipt}/finish`, {}).then(({ body }) => {
                const $page = Cypress.$("<div>").html(body);
                expect($page.find("#receiptFlash").text()).to.include("already issued by this request").and.not.include("cancelled");
                expect($page.find("#receiptCancelled").length).to.eq(0);
                expect($page.find("#originalSha").text().trim()).to.eq(sha);
            });
        });
        // No serial was cancelled for this family by the repeated requests.
        cy.request(`${register}?year=${year}&state=cancelled`).then(({ body }) => {
            expect(String(body)).to.not.include(`${year}-${envelope}`);
        });
        issue([familyId], ["Élodie Marie Tremblay"], newKey(), 400).then(({ body }) => {
            expect(Cypress.$("<div>").html(body).find("#canadianError").text()).to.include(`receipt No. ${year}-${envelope}`);
        });
        cy.request({ url: issueUrl, failOnStatusCode: false }).its("status").should("be.oneOf", [404, 405]);
        cy.request({ method: "POST", url: issueUrl, body: answers([familyId], ["x"]), failOnStatusCode: false }).its("status").should("eq", 403);
    });

    it("lists the gifts on the replacement form and asks for the gift ticks again when a gift changes before it is sent", () => {
        cy.request(`${register}/${firstReceipt}/replace`).then(({ body: page }) => {
            const html = Cypress.$("<div>").html(page);
            expect(html.find("[data-gift-list]").prop("open")).to.eq(false);
            const listed = Number(html.find("[data-gift-list] summary").text().trim().match(/^\d+/)[0]);
            expect(html.find("[data-gift-list] tr[data-gift-row]").length).to.eq(listed).and.be.above(0);
            const stale = html.find(`[name="snapshot[${familyId}]"]`).val();
            cy.makePrivateAdminAPICall("PUT", `/api/payments/${paymentKeys[0]}`, {
                type: "Payment", iMethod: "CASH", FYID: 28, FamilyID: String(familyId), Date: `${year}-02-10`,
                FundSplit: JSON.stringify([{ FundID: "1", Amount: 100, NonDeductible: 0, Comment: "Changed while replacing" }]),
            }, 200);
            cy.freshAdminFormLogin({ enabled: true });
            cy.request(`${register}/${firstReceipt}/replace`).then(({ body: fresh }) => cy.request({
                method: "POST", url: `${register}/${firstReceipt}/replace`, failOnStatusCode: false,
                body: { ...answers([familyId], ["Élodie Marie Tremblay"]), includeMemo: "1", snapshot: { [familyId]: stale }, reason: "Gift changed", idempotencyKey: newKey(), csrf_token: csrf(fresh) },
            })).then((response) => {
                expect(response.status).to.eq(400);
                const $page = Cypress.$("<div>").html(response.body);
                expect($page.find("#replaceGiftsChanged").length).to.eq(1);
                expect($page.find("[data-gift-list]").prop("open")).to.eq(true);
                expect($page.find("[data-gift-list]").text()).to.include("Changed while replacing");
                [`donorVerified[${familyId}]`, "monetaryOnly", "receivedDatesVerified", "includeMemo"].forEach((name) => expect($page.find(`input[name="${name}"]`).prop("checked"), name).to.eq(false));
                expect($page.find('input[name="signerAuthorized"]').prop("checked")).to.eq(true);
                expect($page.find(`[name="snapshot[${familyId}]"]`).val()).to.not.eq(stale);
            });
        });
    });

    it("replaces a receipt with a new number that names the old one, and keeps both originals", () => {
        cy.request(`${register}/${firstReceipt}/replace`).then(({ body: page }) => {
            const html = Cypress.$("<div>").html(page);
            const help = {
                signerAuthorized: "authorized to sign official receipts",
                monetaryOnly: "anything the donor got back for the gift",
                receivedDatesVerified: "counts from its postmark date",
            };
            Object.entries(help).forEach(([name, phrase]) => {
                const describedBy = html.find(`input[name="${name}"]`).attr("aria-describedby");
                expect(describedBy, name).to.eq(`${name}Help`);
                expect(html.find(`#${describedBy}`).text(), name).to.include(phrase);
            });
            const snapshot = html.find(`[name="snapshot[${familyId}]"]`).val();
            const key = html.find('[name="idempotencyKey"]').val();
            const form = { ...answers([familyId], ["Élodie Marie Tremblay"]), snapshot: { [familyId]: snapshot }, reason: "Gift found after issue", idempotencyKey: key, csrf_token: csrf(page) };
            return cy.request({ method: "POST", url: `${register}/${firstReceipt}/replace`, body: form }).then((response) => {
                const replacement = Number(response.redirects[0].match(/\/finance\/receipts\/(\d+)/)[1]);
                // Sending the same form again returns the same replacement.
                cy.request({ method: "POST", url: `${register}/${firstReceipt}/replace`, body: form }).then((again) => {
                    expect(again.redirects[0]).to.include(`/finance/receipts/${replacement}`);
                });
                return cy.wrap(replacement);
            });
        }).then((replacement) => {
            original(replacement).then(({ body }) => pdfText(body)).then((lines) => {
                const text = lines.join(" ");
                expect(text).to.include(`${year}-${envelope}-02`).and.include(`replaces receipt No. ${year}-${envelope}`).and.include("130.00");
            });
            detail(firstReceipt).then(($page) => {
                expect($page.find("#receiptCancelled").text()).to.include("CANCELLED / ANNULÉ").and.include(`Replaced by receipt No. ${year}-${envelope}-02`);
                expect($page.find("#replacementChain li").length).to.eq(2);
            });
            original(firstReceipt).then((response) => {
                expect(response.status).to.eq(200);
                expect(response.headers["content-disposition"]).to.include("CANCELLED");
            });
            copy(firstReceipt).its("status").should("eq", 409);
            detail(firstReceipt).then(($page) => {
                expect($page.find("#downloadCopy").length).to.eq(0);
                expect($page.find("#downloadOriginal").hasClass("btn-primary")).to.eq(true);
            });
            registerPost(`/${replacement}/cancel`, { reason: "", idempotencyKey: newKey() }).then(({ body }) => {
                expect(Cypress.$("<div>").html(body).find("#receiptFlash").text()).to.include("reason");
            });
            registerPost(`/${replacement}/cancel`, { reason: "Spoiled print", idempotencyKey: newKey() });
            detail(replacement).then(($page) => expect($page.find("#receiptCancelled").text()).to.include("Spoiled print"));
            // Every number stays used: the next receipt for this family takes -03.
            issue([familyId], ["Élodie Marie Tremblay"]).then(({ body }) => expect(body).to.include(`${year}-${envelope}-03`));
        });
    });

    it("reserves an imported receipt's number and blocks receipting its gifts again", () => {
        cy.request(`${register}/import?familyId=${secondFamilyId}&year=${year}`).then(({ body: page }) => {
            const html = Cypress.$("<div>").html(page);
            const first = html.find('#importPayments [name="payments[]"]').first().val();
            return cy.request({ method: "POST", url: `${register}/import`, form: true, body: {
                csrf_token: csrf(page), idempotencyKey: html.find('[name="idempotencyKey"]').val(),
                familyId: String(secondFamilyId), year: String(year), serial: `${year}-${secondEnvelope}`, issueDate: `${year}-05-01`,
                donorName: "Second RegisterSecond", kind: "individual", state: "active", evidence: "Paper copy in the office binder",
                "payments[]": first,
            } });
        }).then((response) => {
            const imported = Number(response.redirects[0].match(/\/finance\/receipts\/(\d+)/)[1]);
            detail(imported).then(($page) => expect($page.find("#noOriginal").length).to.eq(1));
            original(imported).its("status").should("eq", 409);
            issue([secondFamilyId], ["Second RegisterSecond"], newKey(), 400).then(({ body }) => {
                expect(Cypress.$("<div>").html(body).find("#canadianError").text()).to.include(`already on receipt No. ${year}-${secondEnvelope}`);
            });
            registerPost(`/${imported}/cancel`, { reason: "Imported in error", idempotencyKey: newKey() });
            issue([secondFamilyId], ["Second RegisterSecond"]).then(({ body }) => expect(body).to.include(`${year}-${secondEnvelope}-02`));
        });
    });

    it("blocks issuing over an import whose gifts were not in ChurchCRM until they are matched", () => {
        createFamily("RegisterOutside", "Outside").then((id) => {
            const serial = `OUT-${envelope}`;
            cy.freshAdminFormLogin({ enabled: true });
            cy.request(`${register}/import?familyId=${id}&year=${year}`).then(({ body: page }) => cy.request({ method: "POST", url: `${register}/import`, form: true, body: {
                csrf_token: csrf(page), idempotencyKey: Cypress.$("<div>").html(page).find('[name="idempotencyKey"]').val(),
                familyId: String(id), year: String(year), serial, issueDate: `${year}-05-01`, donorName: "Outside RegisterOutside",
                kind: "individual", state: "active", evidence: "Paper copy in the office binder", giftsOutsideLedger: "1",
            } })).then((response) => {
                const imported = Number(response.redirects[0].match(/\/finance\/receipts\/(\d+)/)[1]);
                addPayment(id, `${year}-05-01`, 75);
                cy.freshAdminFormLogin({ enabled: true });
                issue([id], ["Outside RegisterOutside"], newKey(), 400).then(({ body }) => {
                    expect(Cypress.$("<div>").html(body).find("#canadianError").text()).to.include(`${serial} covers gifts that were not in ChurchCRM`);
                });
                cy.visit(`${register}/${imported}`);
                for (const theme of ["light", "dark"]) {
                    for (const width of [1440, 820, 390]) {
                        cy.viewport(width, 1000);
                        cy.document().then((document) => document.documentElement.setAttribute("data-bs-theme", theme));
                        cy.get("#matchCard").should("be.visible");
                        cy.document().then((document) => expect(document.documentElement.scrollWidth).to.be.at.most(width));
                    }
                }
                cy.viewport(1440, 1000);
                cy.get("#matchForm").submit();
                cy.get("#receiptFlash").should("contain", "none of them");
                cy.get('#matchPayments [name="payments[]"]').first().check();
                cy.get("#matchForm").submit();
                cy.get("#receiptFlash").should("contain", "matched");
                cy.get("#matchCard").should("not.exist");
                cy.contains(".list-group-item", "Matched to 1 payment in ChurchCRM.").should("exist");
                issue([id], ["Outside RegisterOutside"], newKey(), 400).then(({ body }) => {
                    expect(Cypress.$("<div>").html(body).find("#canadianError").text()).to.include(`already on receipt No. ${serial}`);
                });
            });
        });
    });

    it("offers no copy of an imported original whose form fields or drawn links a copy would leave out", () => {
        const originals = {
            FLD: pdfWithAnnotation("<< /Type /Annot /Subtype /Widget /FT /Tx /T (donor) /V (Fields RegisterFields) /Rect [72 680 400 700] /P 3 0 R >>", { form: true }),
            LNK: pdfWithAnnotation("<< /Type /Annot /Subtype /Link /Rect [72 680 400 700] /A << /S /URI /URI (https://example.com) >> /AP << /N 7 0 R >> >>"),
        };
        createFamily("RegisterFields", "Fields").then((id) => Object.entries(originals).forEach(([prefix, pdf]) => {
            cy.freshAdminFormLogin({ enabled: true });
            cy.request(`${register}/import?familyId=${id}&year=${year}`).then(({ body: page }) => {
                const boundary = "ChurchCRMReceiptImportBoundary";
                const fields = {
                    csrf_token: csrf(page), idempotencyKey: Cypress.$("<div>").html(page).find('[name="idempotencyKey"]').val(),
                    familyId: String(id), year: String(year), serial: `${prefix}-${envelope}`, issueDate: `${year}-05-01`, donorName: "Fields RegisterFields",
                    kind: "individual", state: "active", evidence: "Fillable PDF from the earlier system", giftsOutsideLedger: "1",
                };
                const parts = Object.entries(fields).map(([name, value]) => `--${boundary}\r\nContent-Disposition: form-data; name="${name}"\r\n\r\n${value}\r\n`);
                const file = `--${boundary}\r\nContent-Disposition: form-data; name="original"; filename="receipt.pdf"\r\nContent-Type: application/pdf\r\n\r\n${pdf}\r\n--${boundary}--\r\n`;
                return cy.request({ method: "POST", url: `${register}/import`, headers: { "Content-Type": `multipart/form-data; boundary=${boundary}` }, body: parts.join("") + file });
            }).then((response) => {
                const imported = Number(response.redirects[0].match(/\/finance\/receipts\/(\d+)/)[1]);
                detail(imported).then(($page) => {
                    expect($page.find("#downloadCopy").length).to.eq(0);
                    expect($page.find("#downloadOriginal").hasClass("btn-primary")).to.eq(true);
                });
                original(imported).its("status").should("eq", 200);
                copy(imported).then(({ status, body }) => {
                    expect(status).to.eq(409);
                    expect(JSON.stringify(body)).to.include("form fields or annotations");
                });
            });
        }));
    });

    it("marks inactive families where a receipt is imported", () => {
        createFamily("RegisterInactive", "Inactive").then((id) => {
            cy.makePrivateAdminAPICall("POST", `/api/family/${id}/activate/false`, null, 200);
            cy.freshAdminFormLogin({ enabled: true });
            cy.visit(`${register}/import`);
            cy.get(`#importFamily option[value="${id}"]`).should("contain", "(Inactive)");
            cy.get(`#importFamily option[value="${familyId}"]`).should("not.contain", "(Inactive)");
        });
    });

    it("previews a draft without a number or signature", () => {
        createFamily("RegisterDraft", "Draft").then((id) => {
            addPayment(id, `${year}-06-01`, 12);
            cy.freshAdminFormLogin({ enabled: true });
            cy.request(`${statements}?template=canadian`).then(({ body: page }) => {
                const token = csrf(page);
                cy.request({ method: "POST", url: `${statements}?template=canadian`, body: { ...answers([id], ["Draft RegisterDraft"]), review: "1", csrf_token: token } }).then(({ body: html }) => {
                    const snapshot = { [id]: String(html).match(new RegExp(`name="snapshot\\[${id}\\]" value="([a-f0-9]+)"`))[1] };
                    cy.request({ method: "POST", url: `${statements}/download`, encoding: "binary",
                        body: { ...answers([id], ["Draft RegisterDraft"]), snapshot, csrf_token: token } }).then(({ body }) => pdfText(body)).then((lines) => {
                        const text = lines.join(" ");
                        expect(text).to.include("DRAFT").and.include("Draft RegisterDraft").and.include("applied when the receipt is issued");
                        expect(text).to.not.include(`${year}-F${id}`);
                    });
                });
            });
            // With no envelope the number falls back to the family ID.
            issue([id], ["Draft RegisterDraft"]).then(({ body }) => expect(body).to.include(`${year}-F${id}`));
        });
    });

    it("prints the DRAFT marker and the fund fallback in the church language, not the staff language", () => {
        // German church, Spanish and then French staff: the receipt says ENTWURF and Nicht zugewiesen.
        cy.getSystemConfig("sLanguage").then((old) => { saved.sLanguage = old; });
        cy.makePrivateAdminAPICall("GET", "/api/user/1/setting/ui.locale", null, 200).then(({ body }) => { staffBefore = body.value; });
        cy.setSystemConfig("sLanguage", "de_DE");
        staffLocale("es_ES");
        createFamily("RegisterLocale", "Locale").then((id) => {
            // A gift with no fund, so the schedule prints the fallback label.
            addPayment(id, `${year}-07-01`, 15).then(() => clearPaymentFund(paymentKeys.at(-1)));
            const names = ["Locale RegisterLocale"];
            cy.freshAdminFormLogin({ enabled: true });
            cy.request(`${statements}?template=canadian`).then(({ body: page }) => {
                const token = csrf(page);
                cy.request({ method: "POST", url: `${statements}?template=canadian`, body: { ...answers([id], names), review: "1", csrf_token: token } }).then(({ body: html }) => {
                    const snapshot = { [id]: String(html).match(new RegExp(`name="snapshot\\[${id}\\]" value="([a-f0-9]+)"`))[1] };
                    cy.request({ method: "POST", url: `${statements}/download`, encoding: "binary",
                        body: { ...answers([id], names), snapshot, csrf_token: token } }).then(({ body }) => pdfText(body)).then((lines) => {
                        const text = lines.join(" ");
                        // The bilingual CRA banner ("DRAFT — NOT AN OFFICIAL RECEIPT / ÉBAUCHE") is fixed text, so DRAFT itself stays.
                        expect(text).to.include("ENTWURF").and.include("Nicht zugewiesen");
                        ["BORRADOR", "No designado", "Undesignated"].forEach((value) => expect(text).to.not.include(value));
                    });
                });
            });
            issue([id], names).then(({ body }) => {
                const receipt = issuedId(body);
                original(receipt).then((issued) => {
                    staffLocale("fr_FR");
                    cy.freshAdminFormLogin({ enabled: true });
                    original(receipt).then((kept) => {
                        expect(kept.status).to.eq(200);
                        expect(kept.body === issued.body, "the original is the document that was issued").to.eq(true);
                        cy.wrap(sha256(kept.body)).then((hash) => {
                            detail(receipt).then(($page) => expect($page.find("#originalSha").text().trim()).to.eq(hash));
                        });
                        pdfText(kept.body).then((lines) => {
                            const text = lines.join(" ");
                            expect(text).to.include("Nicht zugewiesen").and.include(`${year}-F${id}`);
                            ["Non désigné", "No designado", "Undesignated", "ENTWURF", "DRAFT"].forEach((value) => expect(text).to.not.include(value));
                        });
                    });
                });
            });
        });
    });

    it("requires a reconciled year and the archive folder before issuing", () => {
        issue([familyId], ["Élodie Marie Tremblay"], newKey(), 400, { calendarYear: "1995" }).then(({ body }) => {
            expect(Cypress.$("<div>").html(body).find("#canadianError").text()).to.include("Reconcile 1995");
        });
        cy.setSystemConfig("sCanadianReceiptArchivePath", "");
        cy.freshAdminFormLogin({ enabled: true });
        cy.visit(register);
        cy.get("#archiveProblem").should("contain", "receipt archive folder");
        cy.setSystemConfig("sCanadianReceiptArchivePath", settings.sCanadianReceiptArchivePath);
    });

    it("lists the register with states and chains, and exports it with the originals", () => {
        cy.visit(`${register}?year=${year}`);
        cy.get(`#receiptRegister tr[data-serial="${year}-${envelope}"]`).should("contain", "CANCELLED / ANNULÉ").and("contain", `Replaced by ${year}-${envelope}-02`);
        cy.get(`#receiptRegister tr[data-serial="${year}-${envelope}-03"]`).should("contain", "Issued");
        cy.request({ url: `${register}/export`, encoding: "binary" }).then((response) => {
            expect(response.headers["content-type"]).to.include("application/zip");
            expect(response.body.slice(0, 2)).to.eq("PK");
            ["register.csv", "register.json", "events.csv", "SHA256SUMS", "README.txt", `pdf/${year}/`].forEach((name) => expect(response.body).to.include(name));
        });
        cy.get("#registerExport").should("have.attr", "href").and("include", `export?year=${year}`);
        cy.request({ url: `${register}/export?year=${year}`, encoding: "binary" }).its("headers.content-disposition").should("include", `CanadianReceiptRegister-${year}-`);
        cy.get("#restoreLimit").should("contain", "accepts uploads up to");
        for (const theme of ["light", "dark"]) {
            for (const width of [1440, 820, 390]) {
                cy.viewport(width, 1000);
                cy.document().then((document) => document.documentElement.setAttribute("data-bs-theme", theme));
                cy.get("#receiptRegister").should("be.visible");
                cy.document().then((document) => expect(document.documentElement.scrollWidth).to.be.at.most(width));
                cy.screenshot(`receipt-register-${theme}-${width}`, { capture: "viewport" });
            }
        }
    });

    it("resolves receipt closing and questions wording in the church locale when staff locale differs", () => {
        createFamily("LocaleFixture", "Lucie").then((localeFamilyId) => {
            addPayment(localeFamilyId, `${year}-06-15`, 75);
            setEnvelope(localeFamilyId, secondEnvelope + 1);
            cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: "fr_CA" }, 200);
            cy.freshAdminFormLogin({ enabled: true });
            cy.request(`${statements}?template=canadian`).then(({ body: page }) => {
                const token = csrf(page);
                cy.request({
                    method: "POST",
                    url: `${statements}?template=canadian`,
                    body: { ...answers([localeFamilyId], ["Lucie LocaleFixture"]), review: "1", csrf_token: token },
                }).then(({ body: html }) => {
                    const snapshot = { [localeFamilyId]: String(html).match(new RegExp(`name="snapshot\\[${localeFamilyId}\\]" value="([a-f0-9]+)"`))[1] };
                    cy.request({
                        method: "POST",
                        url: `${statements}/download`,
                        encoding: "binary",
                        body: { ...answers([localeFamilyId], ["Lucie LocaleFixture"]), snapshot, csrf_token: token },
                    }).then((response) => {
                        expect(response.status).to.eq(200);
                        expect(response.headers["content-type"]).to.include("application/pdf");
                        return pdfText(response.body);
                    }).then((lines) => {
                        const text = lines.join(" ");
                        expect(text).to.include("Thank you for your help in making a difference");
                    });
                });
            });
            cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value: "en_US" }, 200);
        });
    });

    it("keeps receipts and originals from users without Finance access", () => {
        cy.setupNoFinanceSession();
        cy.visit(register, { failOnStatusCode: false });
        cy.url().should("not.include", "/finance/receipts");
        ["original", "copy"].forEach((kind) =>
            cy.request({ url: `${register}/${firstReceipt}/${kind}`, failOnStatusCode: false, followRedirect: false }).then((response) => {
                expect(response.status).to.not.eq(200);
                expect(String(response.headers["content-type"] || "")).to.not.include("application/pdf");
            }),
        );
    });

    it("keeps the typed receipt and the chosen gifts when an import is refused", () => {
        const taken = `KEEP-${Date.now()}`;
        const typed = {
            importIssueDate: `${year}-12-15`,
            importDonor: "Typed Donor & Family",
            importKind: "individual",
            importState: "cancelled",
            importCancelReason: "Voided before it was mailed",
            importEvidence: "Paper copy, kept in the office safe",
        };
        const fill = (serial) => {
            cy.get("#importSerial").clear().type(serial);
            Object.entries(typed).forEach(([id, value]) => {
                if (id === "importKind" || id === "importState") cy.get(`#${id}`).select(value);
                else cy.get(`#${id}`).clear().type(value);
            });
        };
        const expectKept = (serial) => {
            cy.get("#importSerial").should("have.value", serial);
            Object.entries(typed).forEach(([id, value]) => cy.get(`#${id}`).should("have.value", value));
            cy.get('#importPayments input[name="payments[]"]').eq(0).should("be.checked");
            cy.get('#importPayments input[name="payments[]"]').eq(1).should("not.be.checked");
            cy.get("#importOutsideLedger").should("be.checked");
        };
        const openForm = () => cy.visit(`${register}/import?familyId=${secondFamilyId}&year=${year}`);

        openForm();
        cy.get("#importSerial").type(taken);
        cy.get("#importIssueDate").type(`${year}-12-15`);
        cy.get("#importDonor").type("Earlier Donor");
        cy.get("#importState").select("cancelled");
        cy.get("#importCancelReason").type("Voided");
        cy.get("#importEvidence").type("Paper copy");
        cy.get("#importSubmit").click();
        cy.location("pathname").should("match", /\/finance\/receipts\/\d+$/);

        openForm();
        fill(taken);
        cy.get('#importPayments input[name="payments[]"]').eq(0).check();
        cy.get("#importOutsideLedger").check();
        cy.get("#importSubmit").click();

        expectKept(taken);
        cy.get("#receiptFlash").should("contain", `Receipt No. ${taken} is already in the register.`).and("not.contain", "Choose the PDF again");

        cy.get("#importSerial").clear().type(`${taken}-2`);
        cy.get("#importOriginal").selectFile({ contents: Cypress.Buffer.from("plain text"), fileName: "receipt.pdf", mimeType: "application/pdf" });
        cy.get("#importSubmit").click();

        expectKept(`${taken}-2`);
        cy.get("#receiptFlash").should("contain", "must be a PDF file").and("contain", "Choose the PDF again");

        cy.get("#importSubmit").click();
        cy.location("pathname").should("match", /\/finance\/receipts\/\d+$/);
        cy.contains(`Receipt No. ${taken}-2`);
    });
});
