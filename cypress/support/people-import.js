export function visitPeopleImport() {
    cy.visit("/admin/import/people");
    cy.window().should((win) => {
        expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
    });
}
