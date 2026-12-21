/// <reference types="cypress" />

/**
 * A database already on 7.9.0 has no family_relationship_famrel: the 7.9.0 script
 * that creates it was registered after that release shipped. The 7.9.1 upgrade
 * block (src/mysql/upgrade/7.9.1-family-relationships.sql, task db:upgradeBlock)
 * creates the table there, and running it on a database that has the table
 * keeps the table and its links.
 */
const BLOCK = { script: "7.9.1-family-relationships.sql", block: "family relationships table" };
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

const link = () => cy.makePrivateAdminAPICall("POST", `/api/family/${CHILD}/relationships`, { relatedFamilyId: PARENT, type: "parent" }, 201).its("body.id");

const unlink = (id) => cy.makePrivateAdminAPICall("DELETE", `/api/family/${PARENT}/relationships/${id}`, null, 204);

describe("The 7.9.1 upgrade creates the family relationships table on 7.9.0 databases", () => {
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
            relationships(CHILD).should("have.length", 1).its("0").should("include", { familyId: PARENT, type: "parent" });
            unlink(id);
        });
    });

    it("keeps the table and its links when the block runs again", () => {
        link().then((id) => {
            runBlock();

            tableCount().should("eq", 1);
            relationships(PARENT).should("have.length", 1).its("0").should("include", { id, familyId: CHILD, type: "child" });
            unlink(id);
        });
    });
});
