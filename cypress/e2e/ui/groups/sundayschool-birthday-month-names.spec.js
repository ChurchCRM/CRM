/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";
import { savePersonEditor } from "../../../support/person-editor";

// Seed: students of class 1. Albert Campbell was born 9 September, Jean Hart 7 June 2015.
const NO_YEAR_STUDENT = 5;
const NO_YEAR_STUDENT_BIRTH_YEAR = "2013";
const YEAR_STUDENT = 9;
const CLASS_LIST = "groups/sundayschool/reports/class-list?GroupID=1";
const REPORTS = {
    "class list": { url: CLASS_LIST, storedYear: /7 Juin 2015/ },
    "photo book": { url: "groups/reports/photo-book?GroupID=1", storedYear: /7 Juin(?! ?\d)/ },
};
const SETTINGS = { sLanguage: "fr_FR", sDateFormatLong: "j M Y", sDateFormatNoYear: "j F" };

describe("Sunday School PDF birthdays name months in the church's language", () => {
    const original = {};

    before(() => {
        cy.setupAdminSession();
        Object.keys(SETTINGS).forEach((key) => cy.getSystemConfig(key).then((value) => { original[key] = value; }));
        Object.entries(SETTINGS).forEach(([key, value]) => cy.setSystemConfig(key, value));
        savePersonEditor(NO_YEAR_STUDENT, { BirthYear: "" }).its("status").should("eq", 302);
    });

    after(() => {
        savePersonEditor(YEAR_STUDENT, { HideAge: false }).its("status").should("eq", 302);
        savePersonEditor(NO_YEAR_STUDENT, { BirthYear: NO_YEAR_STUDENT_BIRTH_YEAR }).its("status").should("eq", 302);
        Object.keys(SETTINGS).forEach((key) => cy.restoreSystemConfig(key, original[key]));
    });

    const pdfLine = (url) =>
        cy
            .downloadExport({ url, encoding: "binary" })
            .then((response) => pdfText(response.body))
            .then((lines) => lines.join(" ").replace(/\s+/g, " "));

    Object.entries(REPORTS).forEach(([name, { url, storedYear }]) => {
        it(`${name}: textual months are French, with and without a stored year`, () => {
            cy.setupAdminSession();
            pdfLine(url).then((text) => {
                expect(text).to.include("9 Septembre");
                expect(text).to.not.include("9 Septembre 2");
                expect(text).to.match(storedYear);
                expect(text).to.not.match(/September|\bJun\b/);
            });
        });
    });

    it("class list: a stored year stays hidden when the student's age is hidden", () => {
        savePersonEditor(YEAR_STUDENT, { HideAge: true }).its("status").should("eq", 302);
        cy.setupAdminSession();
        pdfLine(CLASS_LIST).then((text) => {
            expect(text).to.match(/7 Juin(?! ?\d)/);
            expect(text).to.not.include("2015");
        });
    });
});
