/// <reference types="cypress" />

import localesJson from "../../../../src/locale/locales.json";
import { pdfText } from "../../../support/pdf-text";

/**
 * A report renders in the church's language, not the signed-in user's. Envelope Numbers is the simplest mPDF report,
 * and the seed has no envelopes, so it shows the translated empty-state message.
 *
 * Latin locales are read back as text. Every non-Latin locale must embed the font locales.json names
 * for it (pdfFont): a PDF with no font file for its script is the "empty squares" failure.
 */
const ADMIN_PERSON = 1;
const LOCALE_URL = `/api/user/${ADMIN_PERSON}/setting/ui.locale`;
const REPORT = "finance/reports/envelope-numbers";
const MESSAGE = "No records were returned from the previous report. Please adjust your filters or date range and try again.";

const LATIN = ["fr_FR", "es_ES"];
const OTHER_SCRIPTS = Object.values(localesJson).filter((entry) => !entry.scripts.includes("Latin"));

const embeddedFonts = (body) => [...body.matchAll(/\/BaseFont \/(?:[A-Z]{6}\+)?([^\s/]+)/g)].map((m) => m[1].toLowerCase());

const post = (url, value) => cy.makePrivateAPICall(Cypress.testEnv("admin.api.key"), "POST", url, { value }, 200);
const setUserLocale = (value) => post(LOCALE_URL, value);
const setChurchLocale = (value) => post("/admin/api/system/config/sLanguage", value);

const translation = (locale) =>
    cy.readFile(`src/locale/textdomain/${locale}/LC_MESSAGES/messages.po`).then((po) => {
        const quoted = MESSAGE.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
        const match = new RegExp(`^msgid "${quoted}"\\nmsgstr "(.*)"$`, "m").exec(po);
        return match ? match[1] : "";
    });

const fetchReport = () => cy.downloadExport({ url: REPORT, encoding: "binary" });

describe("mPDF reports follow the church's language", () => {
    before(() => cy.rememberTestEnv(["admin.api.key"]));
    beforeEach(() => cy.setupAdminSession());
    after(() => {
        setChurchLocale("en_US");
        setUserLocale("en_US");
    });

    it("ignores the signed-in user's language", () => {
        setChurchLocale("en_US");
        setUserLocale("fr_FR");
        fetchReport().then((response) =>
            pdfText(response.body).then((lines) => {
                expect(lines.join(" ")).to.include(MESSAGE.slice(0, 20));
            }),
        );
    });

    LATIN.forEach((locale) => {
        it(`${locale}: the message is translated in the PDF`, () => {
            setChurchLocale(locale);
            translation(locale).then((msgstr) => {
                expect(msgstr, `${locale} catalogue has the message`).to.not.eq("");
                fetchReport().then((response) => {
                    expect(response.headers["content-type"]).to.include("application/pdf");
                    return pdfText(response.body).then((lines) => {
                        expect(lines.join(" ")).to.include(msgstr.slice(0, 20));
                    });
                });
            });
        });
    });

    OTHER_SCRIPTS.forEach(({ locale, pdfFont }) => {
        it(`${locale}: a valid PDF embedding its ${pdfFont} font`, () => {
            setChurchLocale(locale);
            fetchReport().then((response) => {
                expect(response.headers["content-type"]).to.include("application/pdf");
                expect(response.body.slice(0, 5)).to.eq("%PDF-");
                expect(response.body).to.include("/FontFile2");
                expect(embeddedFonts(response.body).some((name) => name.includes(pdfFont))).to.eq(true);
            });
        });
    });
});
