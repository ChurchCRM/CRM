/// <reference types="cypress" />

import { createHousehold, HEAD, SPOUSE, setDirectoryChoice } from "../../../../support/directory-listing";
import { createPersonInEditor } from "../../../../support/person-editor";
import {
    cleanupMergeFixture,
    readMergeReferences,
    recordPaddleNumber,
    recordVolunteerRole,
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
            });
    });

    after(() => {
        groupKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404]));
        cy.then(() => cleanupMergeFixture(Object.values(ids)));
        cy.then(() => groupId && cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, [200, 404]));
        cy.then(() => cy.cleanupFamilies(families));
    });

    it("refuses people who are not administrators and changes nothing", () => {
        cy.makePrivateNoPermAPICall("POST", "/admin/api/person-merge", { winnerId: ids.winner, duplicateId: ids.duplicate }, 403);
        readPerson(ids.duplicate).its("Email").should("equal", `jordan.dup${suffix}@example.test`);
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
