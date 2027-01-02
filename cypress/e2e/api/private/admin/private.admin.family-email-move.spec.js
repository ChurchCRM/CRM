/// <reference types="cypress" />

import { pdfText } from "../../../../support/pdf-text";

/**
 * Member sign-in row 11: the 7.8.3 upgrade moves each family email to a person
 * (design §10.1). The application no longer writes a family email, so the
 * fixtures are written in SQL; the test then runs the shipped block of
 * src/mysql/upgrade/7.8.3-member-sign-in.sql (task db:upgradeBlock) and reads the result
 * back through the API wherever there is one.
 */
const MOVE = { script: "7.8.3-member-sign-in.sql", block: "member sign-in row 11, family email moves to people" };
const tag = `fem${Date.now()}`;
const addr = (name) => `${name}.${tag}@example.com`;

const familyIds = [];
const fam = {};
const per = {};

const insertId = ({ rows, error }) => {
    expect(error).to.be.null;
    return rows.insertId;
};

const addFamily = (key, email) =>
    cy
        .dbQuery("INSERT INTO family_fam (fam_Name, fam_Email, fam_DateEntered, fam_EnteredBy) VALUES (?, ?, NOW(), 1)", [
            `${key} ${tag}`,
            email,
        ])
        .then(insertId)
        .then((id) => {
            fam[key] = id;
            familyIds.push(id);
        });

const addPerson = (key, familyKey, role, email, { year = null, deceased = null, inactive = null } = {}) =>
    cy
        .then(() =>
            cy.dbQuery(
                "INSERT INTO person_per (per_FirstName, per_LastName, per_fam_ID, per_fmr_ID, per_Email, per_BirthYear, " +
                    "per_DateDeceased, per_DateDeactivated, per_DateEntered, per_EnteredBy) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), 1)",
                [key, tag, fam[familyKey], role, email, year, deceased, inactive],
            ),
        )
        .then(insertId)
        .then((id) => {
            per[key] = id;
        });

// The 7.8.3 and 7.9.0 blocks store a missing note owner as 0, as installs did before
// the note keys existed. New installs carry the keys from Install.sql, and legacy
// upgrades no longer add them (the 7.9.1 note script was retired by the foreign-key
// rollback), so this spec restores the keys itself after running an older block.
const restoreNoteKeys = () => {
    cy.dbQuery("UPDATE note_nte SET nte_per_ID = NULL WHERE nte_per_ID = 0").its("error").should("be.null");
    cy.dbQuery("UPDATE note_nte SET nte_fam_ID = NULL WHERE nte_fam_ID = 0").its("error").should("be.null");
    // Idempotent: a key that is already back is left alone, so a second call
    // does not fail on the duplicate constraint name.
    cy.dbQuery(
        "SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'note_nte'",
    ).then((result) => {
        const present = result.rows.map((row) => row.CONSTRAINT_NAME);
        const adds = [];
        if (!present.includes("fk_nte_person")) {
            adds.push("ADD CONSTRAINT fk_nte_person FOREIGN KEY (nte_per_ID) REFERENCES person_per (per_ID) ON DELETE RESTRICT");
        }
        if (!present.includes("fk_nte_family")) {
            adds.push("ADD CONSTRAINT fk_nte_family FOREIGN KEY (nte_fam_ID) REFERENCES family_fam (fam_ID) ON DELETE RESTRICT");
        }
        if (adds.length) {
            cy.dbQuery(`ALTER TABLE note_nte ${adds.join(", ")}`).its("error").should("be.null");
        }
    });
};
const beforeNoteKeys = (run) => {
    cy.dbQuery("ALTER TABLE note_nte DROP FOREIGN KEY fk_nte_person, DROP FOREIGN KEY fk_nte_family").its("error").should("be.null");
    run();
    restoreNoteKeys();
};
const move = () => cy.task("db:upgradeBlock", MOVE).its("error").should("be.null");
const runMove = () => beforeNoteKeys(move);

const DROP = {
    script: "7.9.0-drop-fam-email.sql",
    block: "drop fam_Email after moving a family email written since 7.8.3",
};

const familyEmailColumn = () =>
    cy
        .dbQuery(
            "SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_fam' AND COLUMN_NAME = 'fam_Email'",
        )
        .its("rows.0.n");

// The test database is a new install, which has no fam_Email. The 7.8.3 block still names the column.
const ensureFamilyEmailColumn = () =>
    familyEmailColumn().then((n) => {
        if (Number(n) === 0) {
            return cy.dbQuery("ALTER TABLE family_fam ADD COLUMN fam_Email varchar(100) DEFAULT NULL AFTER fam_HomePhone");
        }
    });

// Ids are read when the command runs, so a family added earlier in the same test is found.
const moveOf = (familyKey) =>
    cy
        .then(() =>
            cy.dbQuery(
                "SELECT fem_Email AS email, fem_Outcome AS outcome, fem_Reason AS reason, fem_per_ID AS personId, " +
                    "fem_NeedsConfirm AS needsConfirm FROM family_email_move_fem WHERE fem_fam_ID = ? ORDER BY fem_ID",
                [fam[familyKey]],
            ),
        )
        .its("rows");

const emailOf = (personKey) => cy.makePrivateAdminAPICall("GET", `/api/person/${per[personKey]}`).its("body.Email");

const movedNotes = (familyKey) =>
    cy
        .then(() => cy.makePrivateAdminAPICall("GET", `/api/timeline/family/${fam[familyKey]}`))
        .then((resp) => resp.body.timeline.filter((item) => item.type === "family-email"));

const expectNote = (familyKey, text) => {
    movedNotes(familyKey).then((notes) => {
        expect(notes).to.have.length(1);
        expect(notes[0].text).to.eq(text);
        expect(notes[0].header).to.include("System Upgrade");
    });
};

describe("7.8.3 upgrade: family email moves to people", () => {
    before(() => {
        ensureFamilyEmailColumn().then(() => {
            addFamily("Head", addr("head"));
            addPerson("headOlder", "Head", 1, null, { year: 1950 });
            addPerson("headYounger", "Head", 1, "", { year: 1980 });
            addPerson("headSpouse", "Head", 2, null, { year: 1940 });

            addFamily("Spouse", addr("spouse"));
            addPerson("spouseHead", "Spouse", 1, addr("spouse-head"), { year: 1960 });
            addPerson("spouseSpouse", "Spouse", 2, null, { year: 1962 });

            addFamily("Both", addr("both"));
            addPerson("bothHead", "Both", 1, addr("both-head"));
            addPerson("bothSpouse", "Both", 2, addr("both-spouse"));

            addFamily("NoAdult", addr("noadult"));
            addPerson("noAdultDeceasedHead", "NoAdult", 1, null, { deceased: "2020-01-01" });
            addPerson("noAdultChild", "NoAdult", 3, null, { year: 2012 });

            addFamily("Held", `  ${addr("held").toUpperCase()} `);
            addPerson("heldHead", "Held", 1, null);
            addPerson("heldChild", "Held", 3, addr("held"));

            addFamily("Elsewhere", addr("elsewhere"));
            addPerson("elsewhereHead", "Elsewhere", 1, null);
            addFamily("Holder", null);
            addPerson("holder", "Holder", 1, addr("elsewhere"));

            addFamily("InactiveHead", addr("inactive"));
            addPerson("inactiveHead", "InactiveHead", 1, null, { year: 1940, inactive: "2024-01-01" });
            addPerson("inactiveSpouse", "InactiveHead", 2, null, { year: 1945 });

            addFamily("Solo", addr("solo"));
            addPerson("solo", "Solo", 1, null);
            addPerson("soloDeceasedChild", "Solo", 3, null, { deceased: "2021-01-01" });

            addFamily("SharedFirst", addr("shared"));
            addPerson("sharedFirstHead", "SharedFirst", 1, null);
            addFamily("SharedSecond", addr("shared").toUpperCase());
            addPerson("sharedSecondHead", "SharedSecond", 1, null);

            runMove();
        });
    });

    after(() => {
        restoreNoteKeys();
        cy.dbQuery(`DELETE FROM family_email_move_fem WHERE fem_fam_ID IN (${familyIds.map(Number).join(",")})`);
        cy.cleanupFamilies(familyIds);
        familyEmailColumn().then((n) => {
            if (Number(n) > 0) {
                return cy.dbQuery("ALTER TABLE family_fam DROP COLUMN fam_Email");
            }
        });
    });

    it("copies the address to the head of household, the oldest first", () => {
        emailOf("headOlder").should("eq", addr("head"));
        emailOf("headYounger").should("eq", "");
        emailOf("headSpouse").should("eq", null);
        moveOf("Head").then(([move]) => {
            expect(move).to.include({ outcome: "head", personId: per.headOlder, needsConfirm: 1 });
        });
        movedNotes("Head").should("have.length", 0);
    });

    it("copies the address to the spouse when the head has their own email", () => {
        emailOf("spouseSpouse").should("eq", addr("spouse"));
        emailOf("spouseHead").should("eq", addr("spouse-head"));
        moveOf("Spouse").its("0").should("include", { outcome: "spouse", personId: per.spouseSpouse });
    });

    it("skips a head who is not active", () => {
        emailOf("inactiveHead").should("eq", null);
        emailOf("inactiveSpouse").should("eq", addr("inactive"));
        moveOf("InactiveHead").its("0").should("include", { outcome: "spouse", personId: per.inactiveSpouse });
    });

    it("writes a timeline note when the head and spouse both have an email", () => {
        emailOf("bothHead").should("eq", addr("both-head"));
        emailOf("bothSpouse").should("eq", addr("both-spouse"));
        moveOf("Both").its("0").should("include", { outcome: "noted", reason: "both_have_email", personId: null });
        expectNote(
            "Both",
            `The family email ${addr("both")} was not moved to a person: the head of household and spouse both have their own email.`,
        );
    });

    it("writes a timeline note when the family has no living, active adult", () => {
        emailOf("noAdultDeceasedHead").should("eq", null);
        emailOf("noAdultChild").should("eq", null);
        moveOf("NoAdult").its("0").should("include", { outcome: "noted", reason: "no_adult" });
        expectNote(
            "NoAdult",
            `The family email ${addr("noadult")} was not moved to a person: the family has no living, active head of household or spouse.`,
        );
    });

    it("writes a timeline note when a person in another family has the address", () => {
        emailOf("elsewhereHead").should("eq", null);
        moveOf("Elsewhere").its("0").should("include", { outcome: "noted", reason: "other_person", personId: per.holder });
        expectNote(
            "Elsewhere",
            `The family email ${addr("elsewhere")} was not moved to a person: another person (holder ${tag}) already uses this address.`,
        );
    });

    it("does nothing at all when a family member already has the address, whatever its case and spaces", () => {
        emailOf("heldHead").should("eq", null);
        emailOf("heldChild").should("eq", addr("held"));
        moveOf("Held").its("0").should("include", { outcome: "held", personId: per.heldChild, needsConfirm: 0 });
        movedNotes("Held").should("have.length", 0);
    });

    it("gives an address two families share to the first family only", () => {
        emailOf("sharedFirstHead").should("eq", addr("shared"));
        emailOf("sharedSecondHead").should("eq", null);
        moveOf("SharedSecond").its("0").should("include", { outcome: "noted", reason: "other_person", personId: per.sharedFirstHead });
        expectNote(
            "SharedSecond",
            `The family email ${addr("shared").toUpperCase()} was not moved to a person: another person (sharedFirstHead ${tag}) already uses this address.`,
        );
    });

    it("leaves an address moved into a family of two or more unconfirmed, and one moved to the only living member confirmed", () => {
        moveOf("Head").its("0.needsConfirm").should("eq", 1);
        moveOf("Spouse").its("0.needsConfirm").should("eq", 1);
        moveOf("Solo").its("0").should("include", { outcome: "head", personId: per.solo, needsConfirm: 0 });
        moveOf("SharedFirst").its("0.needsConfirm").should("eq", 0);
        cy.dbQuery(
            "SELECT psi_per_ID AS personId, psi_UnconfirmedEmail AS email, psi_UnconfirmedSource AS source " +
                "FROM person_signin_psi WHERE psi_per_ID IN (?) ORDER BY psi_per_ID",
            [[per.headOlder, per.spouseSpouse, per.inactiveSpouse, per.solo, per.sharedFirstHead, per.heldChild]],
        )
            .its("rows")
            .should("deep.equal", [
                { personId: per.headOlder, email: addr("head"), source: "family_email" },
                { personId: per.spouseSpouse, email: addr("spouse"), source: "family_email" },
            ]);
        moveOf("InactiveHead").its("0.needsConfirm").should("eq", 0);
    });

    it("clears every family email, and the family API has no Email field", () => {
        cy.dbQuery(`SELECT COUNT(*) AS n FROM family_fam WHERE fam_Email IS NOT NULL`).its("rows.0.n").should("eq", 0);
        cy.makePrivateAdminAPICall("GET", `/api/family/${fam.Head}`).then((resp) => {
            expect(resp.body).to.not.have.property("Email");
            expect(resp.headers).to.not.have.property("deprecation");
            expect(resp.body.Name).to.eq(`Head ${tag}`);
        });
    });

    it("moves nothing more when it runs again", () => {
        runMove();
        cy.dbQuery(`SELECT COUNT(*) AS n FROM family_email_move_fem WHERE fem_fam_ID IN (${familyIds.map(Number).join(",")})`)
            .its("rows.0.n")
            .should("eq", 10);
        movedNotes("Both").should("have.length", 1);
    });

    describe("a family added after the upgrade ran", () => {
        before(() => {
            addFamily("Twice", addr("twice"));
            addPerson("twiceHead", "Twice", 1, addr("twice-head"));
            addPerson("twiceSpouse", "Twice", 2, addr("twice-spouse"));
        });

        it("handles each family once when it runs twice in the same second", () => {
            const fixtureMoves = () =>
                cy
                    .then(() =>
                        cy.dbQuery(`SELECT COUNT(*) AS n FROM family_email_move_fem WHERE fem_fam_ID IN (${familyIds.map(Number).join(",")})`),
                    )
                    .its("rows.0.n");

            fixtureMoves().then((before) => {
                beforeNoteKeys(() => {
                    move();
                    move();
                });
                fixtureMoves().should("eq", before + 1);
            });
            moveOf("Twice").should("have.length", 1).its("0").should("include", { outcome: "noted", reason: "both_have_email" });
            movedNotes("Twice").should("have.length", 1);
            movedNotes("Both").should("have.length", 1);
        });
    });

    describe("a family email written later by an older client", () => {
        const stray = addr("stray");

        before(() => {
            cy.dbQuery("UPDATE family_fam SET fam_Email = ? WHERE fam_ID = ?", [stray, fam.NoAdult]);
        });

        it("is never used as a member's email", () => {
            cy.makePrivateAdminAPICall("GET", `/api/person/${per.noAdultChild}`).its("body.Email").should("eq", null);
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/email/preview",
                { personIds: [per.noAdultChild], subject: "s", body: "b" },
                400,
            );
        });

        it("is never the family's mail address", () => {
            cy.makePrivateAdminAPICall("POST", "/api/email/send", { familyIds: [fam.NoAdult], subject: `s ${tag}`, body: "b" }).then(
                (resp) => {
                    expect(resp.body.counts).to.deep.equal({ queued: 0, sent: 0, skipped: 1, failed: 0 });
                    expect(resp.body.skipped[0]).to.include({ familyId: fam.NoAdult, reason: "no-adult-email" });
                },
            );
        });

        describe("on a family whose head and spouse have their own email", () => {
            const strayBoth = addr("stray-both");

            before(() => {
                cy.dbQuery("UPDATE family_fam SET fam_Email = ? WHERE fam_ID = ?", [strayBoth, fam.Both]);
            });

            after(() => {
                cy.dbQuery("UPDATE family_fam SET fam_Email = NULL WHERE fam_ID = ?", [fam.Both]);
            });

            it("is neither shown on the family page nor printed in the directory", () => {
                const cart = (method, body) =>
                    cy.request({ method, url: "/api/cart/", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });

                cy.setupAdminApiSession();
                cy.request(`/people/family/${fam.Both}`).its("body").should("include", addr("both-head")).and("not.include", strayBoth);

                cart("DELETE", {});
                cart("POST", { Family: fam.Both });
                cy.downloadExport({
                    method: "POST",
                    url: "people/reports/directory",
                    form: true,
                    encoding: "binary",
                    body: {
                        cartdir: "M",
                        "sDirRoleHead[]": "1",
                        "sDirRoleSpouse[]": "2",
                        "sDirRoleChild[]": "3",
                        bDirAddress: "1",
                        bDirFamilyEmail: "1",
                        bDirPersonalEmail: "1",
                        sDirLayout: "pages",
                        NumCols: "1",
                        PageSize: "letter",
                        FSize: "10",
                        Submit: "Create Directory",
                    },
                })
                    .then((response) => pdfText(response.body))
                    .then((lines) => {
                        const text = lines.join("\n");
                        expect(text).to.include(addr("both-head"));
                        expect(text).to.include(addr("both-spouse"));
                        expect(text).to.not.include(strayBoth);
                    });
                cart("DELETE", {});
            });
        });

        it("is moved by the same rule when the upgrade block runs again", () => {
            runMove();
            moveOf("NoAdult").then((moves) => {
                expect(moves).to.have.length(2);
                expect(moves[1]).to.include({ email: stray, outcome: "noted", reason: "no_adult" });
            });
            cy.dbQuery("SELECT fam_Email AS email FROM family_fam WHERE fam_ID = ?", [fam.NoAdult]).its("rows.0.email").should("eq", null);
        });
    });

    describe("a family email written after 7.8.3", () => {
        const later = addr("later");

        before(() => {
            addFamily("Late", addr("late"));
            addPerson("lateHead", "Late", 1, null, { year: 1970 });
            addPerson("lateSpouse", "Late", 2, null, { year: 1972 });
        });

        it("is moved by the same rule, then fam_Email is dropped, and the script runs again", () => {
            cy.dbQuery("UPDATE family_fam SET fam_Email = ? WHERE fam_ID = ?", [later, fam.NoAdult]);
            // A 7.8.3 run stopped after the copy left the head's address with no unconfirmed row.
            cy.then(() => cy.dbQuery("DELETE FROM person_signin_psi WHERE psi_per_ID = ?", [per.headOlder]));
            beforeNoteKeys(() => cy.task("db:upgradeBlock", DROP).its("error").should("be.null"));
            cy.then(() =>
                cy.dbQuery("SELECT psi_UnconfirmedEmail AS email, psi_UnconfirmedSource AS source FROM person_signin_psi WHERE psi_per_ID = ?", [
                    per.headOlder,
                ]),
            )
                .its("rows.0")
                .should("deep.equal", { email: addr("head"), source: "family_email" });
            cy.then(() => cy.dbQuery("SELECT COUNT(*) AS n FROM person_signin_psi WHERE psi_per_ID = ? AND psi_UnconfirmedEmail IS NOT NULL", [per.solo]))
                .its("rows.0.n")
                .should("eq", 0);
            emailOf("lateHead").should("eq", addr("late"));
            moveOf("Late").its("0").should("include", { outcome: "head", personId: per.lateHead, needsConfirm: 1 });
            cy.then(() => cy.dbQuery("SELECT psi_UnconfirmedEmail AS email FROM person_signin_psi WHERE psi_per_ID = ?", [per.lateHead]))
                .its("rows.0.email")
                .should("eq", addr("late"));
            moveOf("NoAdult").then((moves) => {
                expect(moves.at(-1)).to.include({ email: later, outcome: "noted", reason: "no_adult" });
            });
            movedNotes("NoAdult").then((notes) => {
                expect(notes.map((note) => note.text)).to.include(
                    `The family email ${later} was not moved to a person: the family has no living, active head of household or spouse.`,
                );
            });
            familyEmailColumn().should((n) => expect(Number(n)).to.eq(0));
            cy.makePrivateAdminAPICall("GET", `/api/family/${fam.Head}`).its("body").should("not.have.property", "Email");
            beforeNoteKeys(() => cy.task("db:upgradeBlock", DROP).its("error").should("be.null"));
            familyEmailColumn().should((n) => expect(Number(n)).to.eq(0));
        });
    });
});
