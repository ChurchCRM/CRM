describe("Admin adds many properties at once from a pasted list", () => {
    const stamp = Date.now();
    const createdIds = [];

    beforeEach(() => {
        cy.setupAdminSession();
    });

    after(() => {
        createdIds.forEach((id) => {
            cy.makePrivateAdminAPICall("DELETE", `/admin/api/properties/definition/${id}`, null, 200);
        });
        cy.then(() => Cypress.session.clearAllSavedSessions());
    });

    const rememberId = (name) =>
        cy
            .contains("tr", name)
            .find('a[href*="/admin/properties/"]')
            .invoke("attr", "href")
            .then((href) => {
                createdIds.push(Number(href.match(/\/admin\/properties\/(\d+)\/edit$/)[1]));
            });

    it("pastes ten lines with a duplicate and a blank line and gets eight person properties", () => {
        const names = Array.from({ length: 8 }, (_, i) => `Choir Section ${i + 1} ${stamp}`);
        const pasted = [...names.slice(0, 4), "", names[1].toUpperCase(), ...names.slice(4)].join("\n");

        cy.visit("/people/properties/p");
        cy.get("#add-many-properties").click();
        cy.get("#add-many-properties-modal").should("be.visible");
        cy.get("#add-many-type").should("have.value", "1");
        cy.get("#add-many-names").invoke("val", pasted);
        cy.get("#add-many-save").click();

        cy.contains("Properties created: 8. Lines skipped: 2");
        cy.location("pathname").should("match", /\/people\/properties\/p$/);
        names.forEach((name) => {
            cy.contains("tr", name).should("have.length", 1);
            rememberId(name);
        });
    });

    it("skips a name the family list already has and creates the rest as family properties", () => {
        const newName = `Hosts Visiting Missionaries ${stamp}`;

        cy.visit("/people/properties/f");
        cy.get("#add-many-properties").click();
        cy.get("#add-many-names").invoke("val", `single parent\n${newName}`);
        cy.get("#add-many-save").click();

        cy.contains("Properties created: 1. Lines skipped: 1");
        cy.contains("tr", newName);
        rememberId(newName);
        cy.get("tbody td strong")
            .filter((_, cell) => cell.textContent.trim().toLowerCase() === "single parent")
            .should("have.length", 1);
    });

    it("creates group properties from the group list", () => {
        const newName = `Meets Off Site ${stamp}`;

        cy.visit("/people/properties/g");
        cy.get("#add-many-properties").click();
        cy.get("#add-many-type").should("have.value", "3");
        cy.get("#add-many-names").invoke("val", newName);
        cy.get("#add-many-save").click();

        cy.contains("Properties created: 1. Lines skipped: 0");
        cy.contains("tr", newName);
        rememberId(newName);
    });
});
