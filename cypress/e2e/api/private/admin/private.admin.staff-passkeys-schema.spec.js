/// <reference types="cypress" />

/**
 * user_passkey_upk is the staff passkey store. It is keyed to the login and
 * removed with it, and it is not the Member Portal table.
 */

const db = (sql, params = []) =>
    cy.dbQuery(sql, params).then((result) => {
        expect(result.error, sql).to.be.null;
        return result.rows;
    });

const COLUMNS = [
    "upk_ID",
    "upk_usr_ID",
    "upk_CredentialId",
    "upk_CredentialHash",
    "upk_PublicKey",
    "upk_SignCount",
    "upk_UserHandle",
    "upk_Transports",
    "upk_Label",
    "upk_CreatedAt",
    "upk_LastUsedAt",
];

describe("Staff passkey table", () => {
    after(() => {
        db("DELETE FROM user_passkey_upk WHERE upk_Label = 'schema-spec'");
    });

    it("has its own columns, a unique credential hash, and deletes with the login", () => {
        db(
            `SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_passkey_upk' ORDER BY ORDINAL_POSITION`,
        ).then((rows) => {
            expect(rows.map((row) => row.name)).to.deep.equal(COLUMNS);
        });

        db(
            `SELECT rc.REFERENCED_TABLE_NAME AS parent, rc.DELETE_RULE AS rule
               FROM information_schema.REFERENTIAL_CONSTRAINTS rc
              WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND rc.CONSTRAINT_NAME = 'fk_upk_user'`,
        ).then((rows) => {
            expect(rows).to.have.length(1);
            expect(rows[0].parent).to.eq("user_usr");
            expect(rows[0].rule).to.eq("CASCADE");
        });

        const hash = "a".repeat(64);
        db(
            `INSERT INTO user_passkey_upk
                (upk_usr_ID, upk_CredentialId, upk_CredentialHash, upk_PublicKey, upk_Label, upk_CreatedAt)
             VALUES (1, 'schema', ?, 'key', 'schema-spec', NOW())`,
            [hash],
        ).then((first) => {
            cy.dbQuery(
                `INSERT INTO user_passkey_upk
                    (upk_usr_ID, upk_CredentialId, upk_CredentialHash, upk_PublicKey, upk_Label, upk_CreatedAt)
                 VALUES (1, 'schema-2', ?, 'key', 'schema-spec', NOW())`,
                [hash],
            ).then((second) => {
                expect(second.error.code).to.eq("ER_DUP_ENTRY");
            });
            db("DELETE FROM user_passkey_upk WHERE upk_ID = ?", [first.insertId]);
        });
    });
});
