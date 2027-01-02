/// <reference types="cypress" />

import { createHousehold, HEAD, SPOUSE, setDirectoryChoice } from "../../../../support/directory-listing";
import { createPersonInEditor, savePersonEditor } from "../../../../support/person-editor";
import {
    cleanupMergeFixture,
    readMergeReferences,
    readImportantDateActors,
    recordPaddleNumber,
    recordVolunteerRole,
    setImportantDateActors,
} from "../../../../support/person-merge-fixtures";

const LAST_NAME = "Mergeapi";

const previewMerge = (winnerId, duplicateId) =>
    cy.makePrivateAdminAPICall("GET", `/admin/api/person-merge/preview?winner=${winnerId}&duplicate=${duplicateId}`, null, 200).its("body");

const readPerson = (id) => cy.makePrivateAdminAPICall("GET", `/api/person/${id}`, null, 200).its("body");

const createPaymentForFamily = (familyId, groupKeys) =>
    cy.makePrivateAdminAPICall("GET", "/api/fiscalyear", null, 200)
        .then((fiscalYear) => cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment",
            iMethod: "CASH",
            Date: new Date().toISOString().slice(0, 10),
            FamilyID: String(familyId),
            FYID: fiscalYear.body.fyId,
            FundSplit: JSON.stringify([{ FundID: "1", Amount: 40, NonDeductible: 0, Comment: "person merge test" }]),
        }, 200))
        .then((response) => groupKeys.push(response.body.payment.GroupKey));

describe("API — Merge a duplicate person into the record that is kept", () => {
    const suffix = `${Date.now()}`.slice(-6);
    const ids = {};
    const families = [];
    const groupKeys = [];
    const noteIds = [];
    const dateTypeIds = [];
    let groupId;

    before(() => {
        createPersonInEditor({
            FirstName: `Jordan${suffix}`, LastName: LAST_NAME, Gender: 1, Classification: 1, Family: -1, FamilyRole: 1,
            Email: `jordan.keep${suffix}@example.test`, CellPhone: "(555) 010-1111",
        }).then((winnerId) => {
            ids.winner = winnerId;
            return readPerson(winnerId);
        }).then((winner) => {
            families.push(Number(winner.FamId));
            return createPersonInEditor({
                FirstName: `Jordan${suffix}`, LastName: LAST_NAME, Gender: 1, Classification: 1, Family: Number(winner.FamId), FamilyRole: 1,
                Email: `jordan.dup${suffix}@example.test`, WorkPhone: "(555) 010-2222",
            });
        }).then((duplicateId) => {
            ids.duplicate = duplicateId;
            return createPaymentForFamily(families[0], groupKeys);
        });

        cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName: `Merge choir ${suffix}` }, 200).then(({ body }) => {
            groupId = body.Id;
            cy.makePrivateAdminAPICall("POST", `/api/groups/${groupId}/roles`, { roleName: "Leader" }, 200);
            cy.makePrivateAdminAPICall("POST", `/api/groups/${groupId}/addperson/${ids.winner}`, { RoleID: 1 }, 200);
            cy.makePrivateAdminAPICall("POST", `/api/groups/${groupId}/addperson/${ids.duplicate}`, { RoleID: 2 }, 200);
        });

        cy.then(() => {
            ["winner", "duplicate"].forEach((who) => {
                cy.makePrivateAdminAPICall("POST", `/api/person/${ids[who]}/note`, { text: `${who} note ${suffix}` }, 201);
                cy.makePrivateAdminAPICall("POST", "/api/events/1/checkin", { personId: ids[who] }, 200);
                recordVolunteerRole(ids[who]);
                recordPaddleNumber(ids[who]);
            });
            cy.makePrivateAdminAPICall("POST", "/api/events/2/checkin", { personId: ids.duplicate }, 200);
        });

        createPersonInEditor({ FirstName: `Solo${suffix}`, LastName: LAST_NAME, Gender: 2, Classification: 1, Family: -1, FamilyRole: 1 })
            .then((soloId) => {
                ids.solo = soloId;
                return readPerson(soloId);
            })
            .then((solo) => {
                families.push(Number(solo.FamId));
                return createPaymentForFamily(Number(solo.FamId), groupKeys);
            })
            .then(() => {
                cy.makePrivateAdminAPICall("POST", `/api/person/${ids.duplicate}/register`, { typeId: 1, date: "2015-03-01", officiantId: ids.winner }, 201);
                cy.makePrivateAdminAPICall("POST", `/api/person/${ids.solo}/register`, { typeId: 4, date: "2016-07-09", partnerId: ids.duplicate }, 201);
            });
    });

    after(() => {
        [ids.winner, ids.solo].filter(Boolean).forEach((personId) =>
            cy.makePrivateAdminAPICall("GET", `/api/person/${personId}/register`, null, 200).then(({ body }) =>
                body.entries.forEach((entry) => cy.makePrivateAdminAPICall("DELETE", `/api/person/${personId}/register/${entry.id}`, null, [200, 404])),
            ),
        );
        cy.then(() => cy.cleanupNotes(noteIds));
        groupKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404]));
        cy.then(() => cleanupMergeFixture(Object.values(ids)));
        cy.then(() => groupId && cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, [200, 404]));
        cy.then(() => cy.cleanupFamilies(families));
        cy.then(() => {
            for (const typeId of dateTypeIds) {
                cy.makePrivateAdminAPICall("DELETE", `/admin/api/important-date-types/${typeId}`, null, [200, 404]);
            }
        });
    });

    it("refuses people who are not administrators and changes nothing", () => {
        cy.makePrivateNoPermAPICall("POST", "/admin/api/person-merge", { winnerId: ids.winner, duplicateId: ids.duplicate }, 403);
        readPerson(ids.duplicate).its("Email").should("equal", `jordan.dup${suffix}@example.test`);
    });

    it("stops an administrator who cannot read private notes from merging their author into another login", () => {
        const preview = "/admin/api/person-merge/preview?winner=96&duplicate=3";
        const blocker = "The duplicate wrote private notes";
        cy.makePrivateUserAPICall("POST", "/api/person/2/note", { text: "<p>Private</p>", private: true }, 201).then(({ body }) => {
            noteIds.push(body.note.id);
            cy.personaAPICall("core-administrator", "GET", preview, null, 200).its("body.blockers").then((blockers) => {
                expect(blockers.join()).to.include(blocker);
            });
            cy.makePrivateAdminAPICall("GET", preview, null, 200).its("body.blockers").then((blockers) => {
                expect(blockers.join()).to.not.include(blocker);
            });
        });
    });

    it("refuses to strand a family's giving on a family with no members", () => {
        cy.makePrivateAdminAPICall("POST", "/admin/api/person-merge", { winnerId: ids.winner, duplicateId: ids.solo, planHash: "unseen" }, 409)
            .its("body.message")
            .should("contain", "Merge the two families first");
        readPerson(ids.solo).its("FirstName").should("equal", `Solo${suffix}`);
    });

    it("refuses a merge confirmed against a plan that no longer matches the records", () => {
        cy.makePrivateAdminAPICall("POST", "/admin/api/person-merge", { winnerId: ids.winner, duplicateId: ids.duplicate, planHash: "0".repeat(64) }, 409)
            .its("body.message")
            .should("contain", "Review the merge again");
        readPerson(ids.duplicate).its("Email").should("equal", `jordan.dup${suffix}@example.test`);
    });

    it("moves everything to the kept person, takes the picked values, removes the duplicate and records the merge", () => {
        const date = { month: 4, day: 13, note: "Recorded by the duplicate" };
        let personDate;
        let familyDate;
        const recordDate = (path, appliesTo, allowMultiple = false) => {
            const name = `Merge audit ${appliesTo} ${suffix}`;
            return cy.makePrivateAdminAPICall("POST", "/admin/api/important-date-types", { name, appliesTo, allowMultiple }, 201)
                .then(({ body }) => {
                    const typeId = body.types.find((type) => type.name === name).id;
                    dateTypeIds.push(typeId);
                    return cy.makePrivateAdminAPICall("POST", path, { ...date, typeId }, 201)
                        .then(({ body: result }) => result.dates.find((item) => item.typeId === typeId));
                });
        };
        const familyDates = `/api/family/${families[0]}/important-dates`;
        const winnerDates = `/api/person/${ids.winner}/important-dates`;
        recordDate(`/api/person/${ids.duplicate}/important-dates`, "person", true).then((recorded) => {
            personDate = recorded;
            return cy.makePrivateAdminAPICall("POST", winnerDates, { typeId: recorded.typeId, month: 5, day: 22 }, 201);
        });
        recordDate(familyDates, "family").then((recorded) => { familyDate = recorded; });
        cy.then(() => setImportantDateActors(personDate.id, familyDate.id, ids.duplicate));
        previewMerge(ids.winner, ids.duplicate).then((plan) => {
            expect(plan.blockers).to.deep.equal([]);
            const conflict = plan.conflicts.find((row) => row.key === "person:Email");
            expect(conflict.winner).to.equal(`jordan.keep${suffix}@example.test`);
            expect(conflict.duplicate).to.equal(`jordan.dup${suffix}@example.test`);
            expect(plan.conflicts.map((row) => row.key)).to.include(`group:${groupId}`);
            expect(plan.fills.map((row) => row.label)).to.include("Work Phone");
            const listed = Object.fromEntries(plan.moves.map((kind) => [kind.label, kind.count]));
            expect(listed["Attendance and check-ins"]).to.equal(2);
            expect(listed["Volunteer assignments"]).to.equal(1);
            expect(listed["Church register entries"]).to.equal(2);

            return cy.makePrivateAdminAPICall("POST", "/admin/api/person-merge", {
                winnerId: ids.winner,
                duplicateId: ids.duplicate,
                picks: { "person:Email": "duplicate", [`group:${groupId}`]: "duplicate" },
                planHash: plan.planHash,
            }, 200);
        }).then(({ body }) => {
            expect(body.url).to.match(new RegExp(`/people/view/${ids.winner}$`));
            const moved = Object.fromEntries(body.moved.map((kind) => [kind.label, kind.count]));
            expect(moved["Attendance and check-ins"]).to.equal(2);
            expect(moved["Group Memberships"]).to.equal(1);
            expect(moved["Volunteer assignments"]).to.equal(1);
            expect(moved.Notes).to.be.at.least(1);
        });

        cy.makePrivateAdminAPICall("GET", `/api/person/${ids.duplicate}`, null, 404);

        readPerson(ids.winner).then((winner) => {
            expect(winner.Email, "picked from the duplicate").to.equal(`jordan.dup${suffix}@example.test`);
            expect(winner.WorkPhone, "filled from the duplicate").to.contain("2222");
            expect(winner.CellPhone, "kept").to.contain("1111");
            expect(Number(winner.FamId)).to.equal(families[0]);
        });

        cy.makePrivateAdminAPICall("GET", `/api/person/${ids.winner}/notes`, null, 200)
            .its("body.notes")
            .then((notes) => {
                const texts = notes.map((note) => note.text);
                expect(texts).to.include(`winner note ${suffix}`);
                expect(texts).to.include(`duplicate note ${suffix}`);
            });

        cy.makePrivateAdminAPICall("GET", `/api/attendance/person/${ids.winner}`, null, 200)
            .its("body.records")
            .should("have.length", 2);

        cy.makePrivateAdminAPICall("GET", `/api/groups/${groupId}/events`, null, 200).its("body").then((members) => {
            expect(members.map((member) => Number(member.PersonId))).to.deep.equal([ids.winner]);
            expect(Number(members[0].RoleId), "picked role").to.equal(2);
        });

        cy.makePrivateAdminAPICall("GET", `/api/person/${ids.winner}/register`, null, 200).its("body.entries").then((entries) => {
            expect(entries.find((entry) => entry.typeId === 1)).to.include({ personId: ids.winner, officiantId: ids.winner });
            expect(entries.find((entry) => entry.typeId === 4)).to.include({ personId: ids.solo, partnerId: ids.winner, asPartner: true });
        });

        cy.then(() => {
            readImportantDateActors(personDate.id, familyDate.id)
                .should("deep.equal", [[ids.winner, ids.winner], [ids.winner, ids.winner]]);
            const otherPerson = `/api/person/${ids.solo}/important-dates/${personDate.id}`;
            cy.makePrivateAdminAPICall("PUT", otherPerson, { month: 1, day: 1 }, 404);
            cy.makePrivateAdminAPICall("DELETE", otherPerson, null, 404);
            cy.makePrivateAdminAPICall("GET", winnerDates).then(({ body }) => {
                const recorded = body.dates.filter((item) => item.typeId === personDate.typeId);
                expect(recorded).to.have.length(2);
                expect(recorded.find((item) => item.id === personDate.id)).to.include(date);
            });
            cy.makePrivateAdminAPICall("PATCH", `/admin/api/important-date-types/${personDate.typeId}`, { allowMultiple: false }, 409);
        });
        readMergeReferences(ids.winner).should("deep.equal", { assignments: 1, qualifications: 1, paddles: 2 });
        readMergeReferences(ids.duplicate).should("deep.equal", { assignments: 0, qualifications: 0, paddles: 0 });

        cy.makePrivateAdminAPICall("GET", `/api/payments/family/${families[0]}/list?fyid=0`, null, 200)
            .its("body.data")
            .should("have.length", 1);

        cy.makePrivateAdminAPICall("GET", `/api/timeline/person/${ids.winner}`, null, 200).then(({ body }) => {
            const merges = Object.values(body.timeline).filter((item) => item.type === "merge");
            expect(merges).to.have.length(1);
            expect(merges[0].text).to.contain(`Jordan${suffix}`);
            expect(merges[0].text).to.contain(`#${ids.duplicate}`);
            expect(merges[0].text).to.contain("Attendance and check-ins: 2");
            const edits = Object.values(body.timeline)
                .filter((item) => item.type === "edit")
                .map((item) => item.text);
            expect(edits).to.include(
                `Email changed by an administrator from jordan.keep${suffix}@example.test to jordan.dup${suffix}@example.test`,
            );
        });
    });
});

describe("API: Person merge keeps the more private directory choice of the two records", () => {
    const suffix = Cypress._.random(1e5, 1e6);
    const KEPT = `Keptdir${suffix}`;
    const DUPLICATE = `Dupdir${suffix}`;
    const familyIds = [];
    const ids = {};
    // POST with nothing to change answers with the person's current directory choice.
    const directoryChoice = (personId) => cy.makePrivateAdminAPICall("POST", `/api/person/${personId}/directory`, {}, 200).its("body.directory");

    before(() => {
        createHousehold({ name: `${LAST_NAME}dir${suffix}` }, [
            { firstName: KEPT, lastName: LAST_NAME, roleId: HEAD, email: `kept${suffix}@example.test` },
            { firstName: DUPLICATE, lastName: LAST_NAME, roleId: SPOUSE, email: `dup${suffix}@example.test`, cellPhone: "(555) 010-9901" },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
        });
        // The kept record hides its email; the duplicate left the directory and hid its cell phone.
        cy.then(() => setDirectoryChoice(ids[KEPT], { show: { email: false } }));
        cy.then(() => setDirectoryChoice(ids[DUPLICATE], { listed: false, show: { cellPhone: false } }));
    });

    after(() => {
        cy.cleanupFamilies(familyIds);
    });

    it("leaves the kept person out of the directories, with both records' hidden details hidden", () => {
        directoryChoice(ids[KEPT]).then((directory) => {
            expect(directory.listed).to.eq(true);
            expect(directory.show).to.include({ email: false, cellPhone: true });
        });
        previewMerge(ids[KEPT], ids[DUPLICATE]).then((plan) =>
            cy.makePrivateAdminAPICall("POST", "/admin/api/person-merge", { winnerId: ids[KEPT], duplicateId: ids[DUPLICATE], planHash: plan.planHash }, 200),
        );
        // The duplicate's cell phone fills the kept record, hidden as the duplicate had it.
        readPerson(ids[KEPT]).its("CellPhone").should("eq", "(555) 010-9901");
        directoryChoice(ids[KEPT]).then((directory) => {
            expect(directory.listed).to.eq(false);
            expect(directory.show).to.include({ email: false, cellPhone: false });
            expect(directory.summary).to.eq("Not listed; hides cell phone, email");
        });
    });
});

describe("API: Person merge keeps a home phone or address hidden that the duplicate's family hid", () => {
    const suffix = Cypress._.random(1e5, 1e6);
    const FAMILY_PHONE = "(555) 010-9911";
    const HEAD_OF_HIDDEN = `Hidhead${suffix}`;
    const FILL_DUPLICATE = `Filldup${suffix}`;
    const PICK_DUPLICATE = `Pickdup${suffix}`;
    const FILL_KEPT = `Fillkept${suffix}`;
    const PICK_KEPT = `Pickkept${suffix}`;
    const FILL_ADDRESS_DUPLICATE = `Filladup${suffix}`;
    const PICK_ADDRESS_DUPLICATE = `Pickadup${suffix}`;
    const OWN_ADDRESS_DUPLICATE = `Ownadup${suffix}`;
    const FILL_ADDRESS_KEPT = `Fillakept${suffix}`;
    const PICK_ADDRESS_KEPT = `Pickakept${suffix}`;
    const OWN_ADDRESS_KEPT = `Ownakept${suffix}`;
    const familyIds = [];
    const ids = {};
    const directoryChoice = (personId) => cy.makePrivateAdminAPICall("POST", `/api/person/${personId}/directory`, {}, 200).its("body.directory");
    const digits = (phone) => String(phone).replace(/\D/g, "");
    const merge = (winnerId, duplicateId, picks = {}) =>
        previewMerge(winnerId, duplicateId).then((plan) =>
            cy.makePrivateAdminAPICall("POST", "/admin/api/person-merge", { winnerId, duplicateId, picks, planHash: plan.planHash }, 200),
        );

    before(() => {
        // The duplicates' family hides its home phone; each duplicate has that number, written differently.
        createHousehold({ name: `${LAST_NAME}hid${suffix}`, homePhone: FAMILY_PHONE, address1: "14 Quiet Row", city: "Springfield" }, [
            { firstName: HEAD_OF_HIDDEN, lastName: LAST_NAME, roleId: HEAD },
            { firstName: FILL_DUPLICATE, lastName: LAST_NAME, roleId: SPOUSE },
            { firstName: PICK_DUPLICATE, lastName: LAST_NAME, roleId: SPOUSE },
            { firstName: FILL_ADDRESS_DUPLICATE, lastName: LAST_NAME, roleId: SPOUSE },
            { firstName: PICK_ADDRESS_DUPLICATE, lastName: LAST_NAME, roleId: SPOUSE },
            { firstName: OWN_ADDRESS_DUPLICATE, lastName: LAST_NAME, roleId: SPOUSE },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
        });
        createHousehold({ name: `${LAST_NAME}kept${suffix}` }, [
            { firstName: FILL_KEPT, lastName: LAST_NAME, roleId: HEAD },
            { firstName: PICK_KEPT, lastName: LAST_NAME, roleId: SPOUSE },
            { firstName: FILL_ADDRESS_KEPT, lastName: LAST_NAME, roleId: SPOUSE },
            { firstName: PICK_ADDRESS_KEPT, lastName: LAST_NAME, roleId: SPOUSE },
            { firstName: OWN_ADDRESS_KEPT, lastName: LAST_NAME, roleId: SPOUSE },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
        });
        cy.then(() => {
            savePersonEditor(ids[FILL_DUPLICATE], { HomePhone: "555.010.9911", NoFormat_HomePhone: true }).its("status").should("eq", 302);
            savePersonEditor(ids[PICK_DUPLICATE], { HomePhone: "555-010-9911", NoFormat_HomePhone: true }).its("status").should("eq", 302);
            savePersonEditor(ids[PICK_KEPT], { HomePhone: "(555) 010-9922" }).its("status").should("eq", 302);
            // Copies of the family's address, written another way, and one address of the duplicate's own.
            savePersonEditor(ids[FILL_ADDRESS_DUPLICATE], { Address1: "14 quiet  row", City: "SPRINGFIELD" }).its("status").should("eq", 302);
            savePersonEditor(ids[PICK_ADDRESS_DUPLICATE], { Address1: "14 Quiet Row", City: "Springfield" }).its("status").should("eq", 302);
            savePersonEditor(ids[OWN_ADDRESS_DUPLICATE], { Address1: "2 Own Court", City: "Springfield" }).its("status").should("eq", 302);
            savePersonEditor(ids[PICK_ADDRESS_KEPT], { Address1: "88 Kept Avenue", City: "Shelbyville" }).its("status").should("eq", 302);
            setDirectoryChoice(ids[HEAD_OF_HIDDEN], { show: { familyHomePhone: false, familyAddress: false } });
        });
    });

    after(() => {
        cy.cleanupFamilies(familyIds);
    });

    it("hides the number on a kept record it fills", () => {
        directoryChoice(ids[FILL_KEPT]).its("show.homePhone").should("eq", true);
        merge(ids[FILL_KEPT], ids[FILL_DUPLICATE]);
        readPerson(ids[FILL_KEPT]).its("HomePhone").then((phone) => expect(digits(phone)).to.eq("5550109911"));
        directoryChoice(ids[FILL_KEPT]).its("show.homePhone").should("eq", false);
    });

    it("hides the number on a kept record when staff pick it over the kept one", () => {
        directoryChoice(ids[PICK_KEPT]).its("show.homePhone").should("eq", true);
        merge(ids[PICK_KEPT], ids[PICK_DUPLICATE], { "person:HomePhone": "duplicate" });
        readPerson(ids[PICK_KEPT]).its("HomePhone").then((phone) => expect(digits(phone)).to.eq("5550109911"));
        directoryChoice(ids[PICK_KEPT]).its("show.homePhone").should("eq", false);
    });

    it("hides the address on a kept record it fills", () => {
        directoryChoice(ids[FILL_ADDRESS_KEPT]).its("show.address").should("eq", true);
        merge(ids[FILL_ADDRESS_KEPT], ids[FILL_ADDRESS_DUPLICATE]);
        readPerson(ids[FILL_ADDRESS_KEPT]).its("Address1").should("eq", "14 quiet  row");
        directoryChoice(ids[FILL_ADDRESS_KEPT]).its("show.address").should("eq", false);
    });

    it("hides the address on a kept record when staff pick it over the kept one", () => {
        merge(ids[PICK_ADDRESS_KEPT], ids[PICK_ADDRESS_DUPLICATE], { "person:Address": "duplicate" });
        readPerson(ids[PICK_ADDRESS_KEPT]).its("Address1").should("eq", "14 Quiet Row");
        directoryChoice(ids[PICK_ADDRESS_KEPT]).its("show.address").should("eq", false);
    });

    it("leaves an address of the duplicate's own showing", () => {
        merge(ids[OWN_ADDRESS_KEPT], ids[OWN_ADDRESS_DUPLICATE]);
        readPerson(ids[OWN_ADDRESS_KEPT]).its("Address1").should("eq", "2 Own Court");
        directoryChoice(ids[OWN_ADDRESS_KEPT]).its("show.address").should("eq", true);
    });
});

describe("API: Person merge previews and carries person-credited giving to the kept person", () => {
    const suffix = Cypress._.random(1e5, 1e6);
    const KEPT = `Keptgive${suffix}`;
    const DUPLICATE = `Dupgive${suffix}`;
    const familyIds = [];
    const groupKeys = [];
    const ids = {};

    before(() => {
        createHousehold({ name: `${LAST_NAME}give${suffix}` }, [
            { firstName: KEPT, lastName: LAST_NAME, roleId: HEAD },
            { firstName: DUPLICATE, lastName: LAST_NAME, roleId: SPOUSE },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
            return cy.makePrivateAdminAPICall("GET", "/api/fiscalyear", null, 200).then((fiscalYear) =>
                cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                    type: "Payment",
                    iMethod: "CASH",
                    Date: new Date().toISOString().slice(0, 10),
                    FamilyID: String(household.familyId),
                    PersonID: household.ids[DUPLICATE],
                    FYID: fiscalYear.body.fyId,
                    FundSplit: JSON.stringify([{ FundID: "1", Amount: 35, NonDeductible: 0, Comment: "person merge credit test" }]),
                }, 200),
            );
        }).then((response) => {
            groupKeys.push(response.body.payment.GroupKey);
        });
    });

    after(() => {
        groupKeys.forEach((groupKey) => {
            cy.makePrivateAdminAPICall("DELETE", `/api/payments/${groupKey}`, null, [200, 404]);
        });
        cy.cleanupFamilies(familyIds);
    });

    it("shows person-credited giving in the preview and moves it to the kept person on confirmation", () => {
        previewMerge(ids[KEPT], ids[DUPLICATE]).then((plan) => {
            expect(plan.blockers).to.deep.eq([]);
            expect(plan.moves).to.deep.include({
                label: "Pledges and payments credited to this person",
                count: 1,
            });
            return cy.makePrivateAdminAPICall("POST", "/admin/api/person-merge", {
                winnerId: ids[KEPT],
                duplicateId: ids[DUPLICATE],
                planHash: plan.planHash,
            }, 200);
        });

        cy.makePrivateAdminAPICall("GET", `/api/payments/person/${ids[KEPT]}/list`, null, 200).then(({ body }) => {
            const keys = (body.data || []).map((row) => row.GroupKey);
            expect(keys).to.include(groupKeys[0]);
        });
    });
});
