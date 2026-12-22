/// <reference types="cypress" />

/**
 * A database upgraded to 7.9.0 or 7.9.1 has no family_relationship_famrel: the 7.9.0
 * script that creates it was registered after that release shipped. The 7.9.2 upgrade
 * block (src/mysql/upgrade/7.9.2-family-relationships.sql, task db:upgradeBlock)
 * creates the table there, and running it on a database that has the table
 * keeps the table and its links.
 */
const BLOCK = { script: "7.9.2-family-relationships.sql", block: "family relationships table" };
const PARENT = 13;
const CHILD = 14;

const db = (sql, params = []) =>
    cy.dbQuery(sql, params).then((result) => {
        expect(result.error, sql).to.be.null;
        return result.rows;
    });

const tableCount = () =>
    db("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_relationship_famrel'").its("0.n");

const runBlock = () => cy.task("db:upgradeBlock", BLOCK).its("error").should("be.null");

const relationships = (familyId) => cy.makePrivateAdminAPICall("GET", `/api/family/${familyId}/relationships`, null, 200).its("body.relationships");

describe("The 7.9.2 upgrade creates the family relationships table on 7.9.0 and 7.9.1 databases", () => {
    const link = () =>
        cy.makePrivateAdminAPICall("POST", `/api/family/${CHILD}/relationships`, { relatedFamilyId: PARENT, type: "parent" }, 201).its("body.id");

    // Found by family pair, so a link left by a stopped run is removed too.
    const unlinkPair = () => {
        tableCount().then((n) => {
            if (Number(n) === 1) {
                relationships(CHILD).then((rows) => {
                    rows.filter((row) => row.familyId === PARENT).forEach((row) => cy.makePrivateAdminAPICall("DELETE", `/api/family/${PARENT}/relationships/${row.id}`, null, [204, 404]));
                });
            }
        });
    };

    // A run stopped between the drop and the re-create leaves the stack without the table.
    before(() => {
        runBlock();
        unlinkPair();
    });

    afterEach(unlinkPair);

    after(() => {
        tableCount().then((n) => {
            if (Number(n) === 0) {
                runBlock();
            }
        });
    });

    it("creates the table on a database that lacks it, and related families then link", () => {
        db("SELECT COUNT(*) AS n FROM family_relationship_famrel").its("0.n").should("eq", 0);
        db("DROP TABLE family_relationship_famrel");
        tableCount().should("eq", 0);

        runBlock();

        tableCount().should("eq", 1);
        link().then((id) => {
            relationships(CHILD).should("have.length", 1).its("0").should("include", { id, familyId: PARENT, type: "parent" });
        });
    });

    it("keeps the table and its links when the block runs again", () => {
        link().then((id) => {
            runBlock();

            tableCount().should("eq", 1);
            relationships(PARENT).should("have.length", 1).its("0").should("include", { id, familyId: CHILD, type: "child" });
        });
    });
});
