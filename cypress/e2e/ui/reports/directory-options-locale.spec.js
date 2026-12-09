/// <reference types="cypress" />

describe("Directory options in a non-English language", () => {
    const setAdminLanguage = (value) => cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value }, 200);

    before(() => setAdminLanguage("es_ES"));
    after(() => setAdminLanguage(""));

    it("labels columns with numbers and keeps the submitted values", () => {
        cy.setupAdminSession({ forceLogin: true });
        cy.visit("/people/reports/directory");
        cy.contains("label", "Columnas por página");
        [1, 2, 3].forEach((n) => {
            cy.get(`label[for="NumCols${n}"]`).invoke("text").invoke("trim").should("eq", String(n));
            cy.get(`#NumCols${n}`).should("have.value", String(n));
        });
        cy.get("#NumCols2").should("be.checked");
        ["letter", "legal", "a4"].forEach((size) => {
            cy.get(`#PageSize${size}`).should("have.value", size);
            cy.get(`label[for="PageSize${size}"]`).invoke("text").should("not.be.empty");
        });
        cy.get("#PageSizeletter").should("be.checked");
    });
});
