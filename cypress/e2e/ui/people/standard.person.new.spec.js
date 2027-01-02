const personEditorPath = "/people/person/new";
const personViewPath = "people/view/";

describe("Standard Person", () => {
    const uniqueSeed = Date.now().toString();

    // People this spec adds through PersonEditor, removed again in after() so
    // the seeded database does not grow with every run (#9769). The third test
    // also creates a family from the person's last name, and deleting a person
    // does not take their family with them — so the family id is read back off
    // each person before anything is deleted.
    const createdPersonIds = [];

    after(() => {
        const familyIds = [];

        createdPersonIds.forEach((personId) => {
            cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, [
                200, 404,
            ]).then((resp) => {
                const familyId = Number(resp.body?.FamId || 0);
                if (familyId > 0) {
                    familyIds.push(familyId);
                }
            });
        });

        cy.then(() => {
            // deleteMembers takes the person with the family; whatever is left
            // over is an unaffiliated person.
            cy.cleanupFamilies(familyIds);
            cy.cleanupPeople(createdPersonIds);
        });
    });

    beforeEach(() => cy.setupStandardSession());

    it("Add Full Person", () => {
        const name = "Bobby " + uniqueSeed;

        cy.visit(personEditorPath);
        cy.get("#Gender").select("1");
        cy.get("#FirstName").type(name);
        cy.get("#LastName").type("Hall");
        // Use zero-padded single-digit month/day values ("09") to guard against
        // regression of issue #9623 where filterInt() collapsed "09" to 0 via
        // FILTER_VALIDATE_INT treating the leading zero as an octal prefix.
        cy.get("#BirthMonth").select("09");
        cy.get("#BirthDay").select("09");
        cy.get("#BirthYear").clear().type("1950");
        cy.get("#Email").type("boby@example.com");
        cy.get("#Classification").select("1");
        // Click FAB save button
        cy.get('button[name="PersonSubmit"]').click();

        cy.url().should("contain", personViewPath);
        cy.trackPersonFromUrl(createdPersonIds);
        cy.contains(name);

        // Re-open editor and verify the zero-padded month/day were saved correctly.
        // With the bug the saved month and day are 0 and the selects show "-" (value "0").
        cy.contains('a.btn', 'Edit').first().click();
        cy.location("pathname").should("match", /\/people\/person\/\d+\/edit$/);
        cy.get("#BirthMonth").should("have.value", "09");
        cy.get("#BirthDay").should("have.value", "09");

        cy.get("#BirthYear").clear().type("1980");
        cy.get("#Email").clear().type(`bobby${uniqueSeed}@example.com`);
        // Click FAB save button
        cy.get('button[name="PersonSubmit"]').click();

        cy.url().should("contain", personViewPath);
        cy.contains(name);

    });

    it("Add Person only first and last name", () => {
        const name = "Robby " + uniqueSeed;

        cy.visit(personEditorPath);
        cy.get("#FirstName").type(name);
        cy.get("#LastName").type("Hall");
        // Click FAB save button
        cy.get('button[name="PersonSubmit"]').click();

        cy.url().should("contain", personViewPath);
        cy.trackPersonFromUrl(createdPersonIds);
        cy.contains(name);

        // make sure edit works - click Edit button in toolbar
        cy.contains('a.btn', 'Edit').first().click();

        cy.location("pathname").should("match", /\/people\/person\/\d+\/edit$/);

        cy.get("#Email").clear().type(`robby${uniqueSeed}@example.com`);
        // Click FAB save button
        cy.get('button[name="PersonSubmit"]').click();

        cy.url().should("contain", personViewPath);
        cy.contains(name);
    });

    it("Add Person with Create New Family option", () => {
        // Tests fix for issue #7895 - setWorkPhone error when creating new family
        const firstName = "NewFam " + uniqueSeed;
        const lastName = "TestFamily" + uniqueSeed;

        cy.visit(personEditorPath);
        cy.get("#FirstName").type(firstName);
        cy.get("#LastName").type(lastName);
        
        // Select "Create a new family (using last name)" option (-1)
        // Use force:true because TomSelect covers the native select element
        cy.get("#familyId").select("-1", { force: true });
        
        // Select Head of Household role
        cy.get("#FamilyRole").select("1", { force: true });
        
        // Click FAB save button
        cy.get('button[name="PersonSubmit"]').click();

        // Should redirect to PersonView without error
        cy.url().should("contain", personViewPath);
        cy.trackPersonFromUrl(createdPersonIds);
        cy.contains(firstName);
    });

    describe("Cyrillic family naming in a Russian church", () => {
        // SurnameUtils pluralizes only when sLanguage is ru_RU (#15055), so
        // this case sets the church language first and restores the captured
        // value afterwards, whatever the test outcome.
        let savedLanguage;

        before(() => {
            cy.getSystemConfig("sLanguage").then((value) => {
                savedLanguage = value;
            });
            cy.setSystemConfig("sLanguage", "ru_RU");
        });

        after(() => {
            cy.restoreSystemConfig("sLanguage", savedLanguage);
        });

        it("Add Person with Create New Family option names a Cyrillic family in the plural", () => {
            const firstName = "Алексей";

            cy.visit(personEditorPath);
            cy.get("#FirstName").type(firstName);
            cy.get("#LastName").type("Иванов");

            // Select "Create a new family (using last name)" option (-1)
            cy.get("#familyId").select("-1", { force: true });
            cy.get("#FamilyRole").select("1", { force: true });

            cy.get('button[name="PersonSubmit"]').click();

            cy.url().should("contain", personViewPath);
            cy.contains(firstName);
            cy.trackPersonFromUrl(createdPersonIds).then((personId) => {
                cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).then(({ body }) => {
                    const familyId = Number(body.FamId);
                    expect(familyId, "family created from the surname").to.be.greaterThan(0);
                    cy.makePrivateAdminAPICall("GET", `/api/family/${familyId}`, null, 200)
                        .its("body.Name")
                        .should("eq", "Ивановы");
                });
            });
        });
    });
});
