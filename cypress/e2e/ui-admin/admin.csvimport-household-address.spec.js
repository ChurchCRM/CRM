/// <reference types="cypress" />

// #13421: a member's own address and home phone override the family's, so an import
// keeps a copy on the member only when the row differs from the household.
describe("CSV import puts a shared household address on the family only", () => {
    const lastName = `HouseholdAddr${Date.now()}`;

    const uploadCsv = (fileName, csv) => {
        cy.visit("/admin/import/people");
        // A submit before the page binds its handler posts the form natively.
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });
        cy.get("#csvFile").selectFile({ contents: Cypress.Buffer.from(csv), fileName, mimeType: "text/csv" }, { force: true });
        cy.get("#csv-import-form").submit();
        cy.get("#mapping-card").should("be.visible");
    };

    const peopleByFirstName = () =>
        cy.request(`/api/persons/search/${lastName}`).then(({ body }) => {
            const people = {};
            body.forEach(({ objid }) => {
                cy.request(`/api/person/${objid}`).then(({ body: person }) => {
                    people[person.FirstName] = person;
                });
            });
            return cy.wrap(people);
        });

    beforeEach(() => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
    });

    after(() => {
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${lastName}`, null, 200).then(({ body }) => {
            const familyIds = new Set();
            body.forEach(({ objid }) => {
                cy.makePrivateAdminAPICall("GET", `/api/person/${objid}`, null, 200).then(({ body: person }) => {
                    familyIds.add(person.FamId);
                });
            });
            cy.then(() => cy.cleanupFamilies([...familyIds]));
        });
    });

    const rows = [
        "FamilyID,FirstName,LastName,Address1,City,State,Zip,HomePhone",
        `1,Pat,${lastName},12 Oak St,Springfield,IL,62701,555-0100`,
        `1,Sam,${lastName},12 Oak St,Springfield,IL,62701,555-0100`,
        `1,Kim,${lastName},,,,,`,
        `1,Lee,${lastName},9 Dorm Rd,Champaign,IL,61820,555-0199`,
    ].join("\n");

    it("leaves members who share the household's address and phone without their own copy", () => {
        uploadCsv("household-address.csv", rows);
        cy.get("#execute-import").click();
        cy.get("#summary-imported").should("have.text", "4");
        cy.get("#summary-families").should("have.text", "1");

        peopleByFirstName().then((people) => {
            cy.request(`/api/family/${people.Pat.FamId}`).its("body").then((family) => {
                expect(family.Address1).to.eq("12 Oak St");
                expect(family.HomePhone).to.eq("555-0100");
            });
            ["Pat", "Sam", "Kim"].forEach((name) => {
                expect(people[name].FamId, name).to.eq(people.Pat.FamId);
                expect(people[name].Address1 || "", `${name}'s own address`).to.eq("");
                expect(people[name].City || "", `${name}'s own city`).to.eq("");
                expect(people[name].HomePhone || "", `${name}'s own home phone`).to.eq("");
            });
            expect(people.Lee.Address1).to.eq("9 Dorm Rd");
            expect(people.Lee.City).to.eq("Champaign");
            expect(people.Lee.HomePhone).to.eq("555-0199");
        });
    });

    it("still flags those members as likely duplicates when the same file is imported again", () => {
        cy.intercept("POST", "**/admin/api/import/csv/preview-groups").as("preview");
        uploadCsv("household-address.csv", rows);
        cy.get("#execute-import").click();
        // Pat and Sam match on the family's phone, Lee on their own. Kim's row has no phone.
        cy.wait("@preview").its("response.body.duplicates").should("have.length", 3);
    });
});
