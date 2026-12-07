/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";
import { savePersonEditor } from "../../../support/person-editor";

// Seed: students of class 1. Albert Campbell was born 9 September, Jean Hart 7 June 2015.
const NO_YEAR_STUDENT = 5;
const NO_YEAR_STUDENT_BIRTH_YEAR = "2013";
const REPORTS = {
    "class list": { url: "groups/sundayschool/reports/class-list?GroupID=1", withYear: "7 Juin 2015" },
    "photo book": { url: "groups/reports/photo-book?GroupID=1", withYear: "7 Juin" },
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
        savePersonEditor(NO_YEAR_STUDENT, { BirthYear: NO_YEAR_STUDENT_BIRTH_YEAR }).its("status").should("eq", 302);
        Object.keys(SETTINGS).forEach((key) => cy.restoreSystemConfig(key, original[key]));
    });

    Object.entries(REPORTS).forEach(([name, { url, withYear }]) => {
        it(`${name}: textual months are French, with and without a stored year`, () => {
            cy.setupAdminSession();
            cy.request({ url, encoding: "binary" })
                .then((response) => pdfText(response.body))
                .then((lines) => {
                    const text = lines.join(" ").replace(/\s+/g, " ");
                    expect(text).to.include("9 Septembre");
                    expect(text).to.not.include("9 Septembre 2");
                    expect(text).to.include(withYear);
                    expect(text).to.not.match(/September|\bJun\b/);
                });
        });
    });
});
