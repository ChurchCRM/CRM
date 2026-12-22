import { visitPeopleImport } from "../../support/people-import";

describe(
    "CSVImport family grouping",
    {
        retries: { runMode: 0, openMode: 0 },
    },
    () => {
        // Same PHP-session hazard as admin.csvimport.spec.js: bypass cy.session()
        // with a direct form login.
        beforeEach(() => {
            cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
        });

        // Each test imports the fixture under its own last name: a second import
        // of the same names and emails stops for duplicate review.
        const LAST_NAMES = ["GroupTestShared", "GroupTestSeparate", "GroupTestSingle", "GroupTestTemplate"];

        after(() => {
            const personIds = [];
            LAST_NAMES.forEach((lastName) => {
                cy.makePrivateAdminAPICall("GET", `/api/persons/search/${lastName}`, null, 200).then(
                    (resp) => {
                        (resp.body || []).forEach((hit) => {
                            if (hit.objid) personIds.push(hit.objid);
                        });
                    },
                );
            });
            cy.then(() => {
                const familyIds = [];
                personIds.forEach((personId) => {
                    cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, [200, 404]).then(
                        (resp) => {
                            if (resp.body?.FamId) familyIds.push(resp.body.FamId);
                        },
                    );
                });
                cy.then(() => {
                    [...new Set(familyIds)].forEach((familyId) => {
                        cy.makePrivateAdminAPICall("DELETE", `/api/family/${familyId}`, null, [
                            200, 404,
                        ]);
                    });
                    personIds.forEach((personId) => {
                        cy.makePrivateAdminAPICall("DELETE", `/api/person/${personId}`, null, [
                            200, 404,
                        ]);
                    });
                });
            });
        });

        function importCsv(csv) {
            visitPeopleImport();
            cy.get("#csvFile").selectFile({
                contents: Cypress.Buffer.from(csv),
                fileName: "family_grouping_import.csv",
                mimeType: "text/csv",
            }, { force: true });
            cy.get("#csv-import-form").submit();
            cy.get("#mapping-card").should("be.visible");
            cy.get("#execute-import").click();
            cy.get("#summary-card").should("be.visible");
            cy.get("#summary-imported").should("not.have.text", "0");
        }

        function importFixture(lastName) {
            cy.fixture("family_grouping_import.csv", "utf8").then((csv) => {
                importCsv(csv.replaceAll(",GroupTest,", `,${lastName},`));
            });
        }

        function expectFamilyOfOne(person, lastName) {
            expect(person.FamId, "family id").to.be.greaterThan(0);
            cy.makePrivateAdminAPICall("GET", `/api/family/${person.FamId}`, null, 200).its("body.Name").should("eq", lastName);
            cy.makePrivateAdminAPICall("GET", `/api/persons/search/${lastName}`, null, 200).then(({ body }) => {
                (body || []).forEach(({ objid }) => {
                    if (Number(objid) === Number(person.Id)) return;
                    cy.makePrivateAdminAPICall("GET", `/api/person/${objid}`, null, 200).its("body.FamId").should("not.eq", person.FamId);
                });
            });
        }

        function personByName(first, lastName) {
            return cy
                .request("GET", `/api/search/${lastName}`)
                .then((response) => {
                    const personsGroup = response.body.find((g) =>
                        g.text.startsWith("Persons"),
                    );
                    const hit = personsGroup.children.find((child) =>
                        child.text.startsWith(`${first} `),
                    );
                    const personId = hit.uri.match(/\/people\/view\/(\d+)/)[1];
                    return cy
                        .makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200)
                        .then((resp) => resp.body);
                });
        }

        it("groups rows that share a FamilyID into one family, from the rows' name and address", () => {
            const lastName = LAST_NAMES[0];
            importFixture(lastName);
            personByName("Alice", lastName).then((alice) => {
                personByName("Bob", lastName).then((bob) => {
                    // Shared FamilyID 9001 → one family.
                    expect(alice.FamId).to.eq(bob.FamId);
                    cy.makePrivateAdminAPICall(
                        "GET",
                        `/api/family/${alice.FamId}`,
                        null,
                        200,
                    ).then((resp) => {
                        // The family's name and address come from its rows.
                        expect(resp.body.Name).to.contain(lastName);
                        expect(resp.body.Address1).to.eq("12 Group St");
                    });
                });
            });
        });

        it("keeps different FamilyIDs in separate families", () => {
            const lastName = LAST_NAMES[1];
            importFixture(lastName);
            personByName("Alice", lastName).then((alice) => {
                personByName("Carol", lastName).then((carol) => {
                    // FamilyID 9001 vs 9002 → two families.
                    expect(alice.FamId).to.not.eq(carol.FamId);
                });
            });
        });

        it("gives a row with no FamilyID its own family", () => {
            const lastName = LAST_NAMES[2];
            importFixture(lastName);
            personByName("Eve", lastName).then((eve) => {
                personByName("Alice", lastName).then((alice) => {
                    expect(eve.FamId).to.not.eq(alice.FamId);
                    expectFamilyOfOne(eve, lastName);
                });
            });
        });

        it("gives the template's example row with no FamilyID a family of its own", () => {
            const lastName = LAST_NAMES[3];
            importCsv(
                "FamilyID,FirstName,LastName,FamilyRole,Email,BirthDate\n" +
                    `,Alice,${lastName},,alice.template@example.com,1990-02-02\n`,
            );
            personByName("Alice", lastName).then((alice) => expectFamilyOfOne(alice, lastName));
        });
    },
);
