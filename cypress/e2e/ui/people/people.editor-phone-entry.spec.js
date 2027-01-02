/// <reference types="cypress" />

describe("Phone fields accept local and international numbers without losing digits (#15047)", () => {
    const personId = 2;
    const settings = ["sPhoneFormat", "sPhoneFormatCell", "sChurchCountry"];
    const saved = {};

    before(() => {
        cy.setupAdminSession();
        settings.forEach((name) => cy.getSystemConfig(name).then((value) => (saved[name] = value)));
    });

    after(() => {
        cy.setupAdminSession();
        settings.forEach((name) => cy.restoreSystemConfig(name, saved[name]));
    });

    const enter = (format, typed, shown) => {
        cy.setupAdminSession();
        cy.setSystemConfig("sPhoneFormatCell", format);
        cy.visit(`/people/person/${personId}/edit`);
        cy.get("#NoFormat_CellPhone").uncheck();
        cy.get("#CellPhone").clear().type(typed).should("have.value", shown);
        cy.get('button[name="PersonSubmit"]').click();
        cy.url().should("include", `/people/view/${personId}`);
        cy.visit(`/people/person/${personId}/edit`);
        cy.get("#CellPhone").should("have.value", shown);
    };

    [
        ["US", "(999) 999-9999", "5551234567", "(555) 123-4567"],
        ["Norway", "999 99 999", "91234567", "912 34 567"],
        ["Germany", "9999 9999999", "015112345678", "0151 1234567 8"],
        ["Mexico", "99 9999 9999", "5512345678", "55 1234 5678"],
        ["Russia", "+9 (999) 999 99 99", "89123456789", "+8 (912) 345 67 89"],
        ["a one-digit dialing code", "(999) 999-9999", "+1 555 123 4567", "+15551234567"],
        ["a three-digit dialing code", "(999) 999-9999", "+353 87 123 4567", "+353871234567"],
    ].forEach(([country, format, typed, shown]) => {
        it(`keeps every digit of ${country} number ${typed}`, () => enter(format, typed, shown));
    });

    it("saves no mask placeholder for an unfinished number", () => {
        enter("(999) 999-9999", "5551", "(555) 1");
        cy.get("#CellPhone").invoke("val").should("not.match", /[_9]/);
    });

    it("lists the church's country first in the phone-format choices", () => {
        cy.setupAdminSession();
        cy.setSystemConfig("sChurchCountry", "NO");
        cy.visit("/admin/system/localization");
        cy.get("#sPhoneFormat").parent().find("button[data-format]", { timeout: 5000 }).first().should("have.attr", "data-format", "99 99 99 99");
        cy.get("#sPhoneFormatCell").parent().find("button[data-format]").first().should("have.attr", "data-format", "99 99 99 99");
    });
});
