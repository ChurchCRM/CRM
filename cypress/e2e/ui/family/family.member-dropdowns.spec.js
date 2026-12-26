/// <reference types="cypress" />

// Adding a family member row shows the translated gender, role, month, day,
// classification and grade options, with no window.CRM.i18n bridge (#12443).
const MONTHS = [
    "January",
    "February",
    "March",
    "April",
    "May",
    "June",
    "July",
    "August",
    "September",
    "October",
    "November",
    "December",
];

// Placeholder ("-") and separator ("-----------------------") options are not
// real choices, so any hyphen-only text is excluded.
const optionTexts = ($select) =>
    [...$select[0].options].map((option) => option.text.trim()).filter((text) => text !== "" && !/^-+$/.test(text));

describe("Family editor added member row dropdowns (#12443)", () => {
    beforeEach(() => cy.setupAdminSession());

    it("lists gender, role, month, day, classification and grade options in the added row", () => {
        cy.visit("/people/family/new");
        cy.window().its("CRM.i18n").should("be.undefined");

        cy.get('input[name="FamCount"]')
            .invoke("val")
            .then((count) => {
                const row = Number(count) + 1;
                cy.get("#addFamilyMemberRow").click();
                cy.get(`#Gender${row}`).should("exist");

                cy.get(`#Gender${row} option[value="1"]`).should("have.text", "Male");
                cy.get(`#Gender${row} option[value="2"]`).should("have.text", "Female");

                cy.get(`#Role${row}`).then(($role) => {
                    expect(optionTexts($role), "family role options").to.include("Head of Household");
                });

                MONTHS.forEach((month, index) => {
                    const value = String(index + 1).padStart(2, "0");
                    cy.get(`#BirthMonth${row} option[value="${value}"]`).should("have.text", month);
                });

                cy.get(`#BirthDay${row} option`).should("have.length", 32);
                cy.get(`#BirthDay${row} option[value="01"]`).should("have.text", "1");
                cy.get(`#BirthDay${row} option[value="31"]`).should("have.text", "31");

                cy.get(`#Classification${row}`).then(($classification) => {
                    expect(optionTexts($classification).length, "classification options").to.be.greaterThan(0);
                });

                cy.get(`#Grade${row}`).then(($grade) => {
                    expect(optionTexts($grade).length, "grade options").to.be.greaterThan(0);
                });
            });
    });
});
