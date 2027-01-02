/// <reference types="cypress" />

import { createHousehold, HEAD, setDirectoryChoice } from "../../../../support/directory-listing";
import { saveFamilyEditor } from "../../../../support/family-editor";
import { endPortalGrant } from "../../../../support/member-sign-in-fixtures";
import { createPersonInEditor } from "../../../../support/person-editor";
import { buildBlankPng } from "../../../../support/synthetic-png";

const LAST_NAME = "Famergeapi";
// Seed property 2 is the family property "Single Parent".
const FAMILY_PROPERTY_ID = 2;

const previewMerge = (winnerId, duplicateId) =>
    cy.makePrivateAdminAPICall("GET", `/admin/api/family-merge/preview?winner=${winnerId}&duplicate=${duplicateId}`, null, 200).its("body");

const readPerson = (id) => cy.makePrivateAdminAPICall("GET", `/api/person/${id}`, null, 200).its("body");
const readFamily = (id) => cy.makePrivateAdminAPICall("GET", `/api/family/${id}`, null, 200).its("body");

const createPaymentForFamily = (familyId, groupKeys) =>
    cy.makePrivateAdminAPICall("GET", "/api/fiscalyear", null, 200)
        .then((fiscalYear) => cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment",
            iMethod: "CASH",
            Date: new Date().toISOString().slice(0, 10),
            FamilyID: String(familyId),
            FYID: fiscalYear.body.fyId,
            FundSplit: JSON.stringify([{ FundID: "1", Amount: 25, NonDeductible: 0, Comment: "family merge test" }]),
        }, 200))
        .then((response) => groupKeys.push(response.body.payment.GroupKey));

describe("API — Merge a duplicate family into the family that is kept", () => {
    const suffix = `${Date.now()}`.slice(-6);
    const envelopes = { winner: 7000 + Number(suffix.slice(-3)), duplicate: 8000 + Number(suffix.slice(-3)) };
    const people = {};
    const families = {};
    const groupKeys = [];

    before(() => {
        // Kept family: Pat (head) and Sam (child).
        createPersonInEditor({ FirstName: `Pat${suffix}`, LastName: LAST_NAME, Gender: 1, Classification: 1, Family: -1, FamilyRole: 1 })
            .then((id) => {
                people.pat = id;
                return readPerson(id);
            })
            .then((pat) => {
                families.winner = Number(pat.FamId);
                return createPersonInEditor({ FirstName: `Sam${suffix}`, LastName: LAST_NAME, Gender: 2, Classification: 1, Family: families.winner, FamilyRole: 3 });
            })
            .then((id) => {
                people.samKept = id;
                // Duplicate family: Alex (head) and a second record of Sam.
                return createPersonInEditor({ FirstName: `Alex${suffix}`, LastName: LAST_NAME, Gender: 1, Classification: 1, Family: -1, FamilyRole: 1 });
            })
            .then((id) => {
                people.alex = id;
                return readPerson(id);
            })
            .then((alex) => {
                families.duplicate = Number(alex.FamId);
                return createPersonInEditor({ FirstName: `Sam${suffix}`, LastName: LAST_NAME, Gender: 2, Classification: 1, Family: families.duplicate, FamilyRole: 3 });
            })
            .then((id) => {
                people.samDuplicate = id;
            });

        cy.then(() => saveFamilyEditor(families.winner, { Envelope: envelopes.winner, c5: `Kept audit ${suffix}` }));
        cy.then(() => saveFamilyEditor(families.duplicate, {
            Envelope: envelopes.duplicate,
            c5: `Duplicate audit ${suffix}`,
            c8: "2004",
            SendNewsLetter: "1",
            ExternalID: `EXT${suffix}`,
        }));
        cy.then(() => {
            cy.makePrivateAdminAPICall("POST", `/api/family/${families.winner}/note`, { text: `kept family note ${suffix}` }, 201);
            cy.makePrivateAdminAPICall("POST", `/api/family/${families.duplicate}/note`, { text: `duplicate family note ${suffix}` }, 201);
            cy.makePrivateAdminAPICall("POST", `/api/people/properties/family/${families.duplicate}/${FAMILY_PROPERTY_ID}`, {}, 200);
            createPaymentForFamily(families.duplicate, groupKeys);
            cy.wrap(buildBlankPng(16, 16)).then((imgBase64) => {
                cy.makePrivateAdminAPICall("POST", `/api/family/${families.winner}/photo`, { imgBase64 }, 200);
            });
            cy.wrap(buildBlankPng(32, 48)).then((imgBase64) => {
                cy.makePrivateAdminAPICall("POST", `/api/family/${families.duplicate}/photo`, { imgBase64 }, 200);
            });
            // A child does not already hold Change family details from the adult rule.
            cy.makePrivateAdminAPICall("POST", `/admin/api/person/${people.samDuplicate}/sign-in/grants`, {
                capability: "portal.family.edit",
                scopeId: families.duplicate,
                endsOn: "2099-01-01",
                reason: `family merge ${suffix}`,
            }, 201);
        });
    });

    const readFamilyPhoto = (familyId) =>
        cy.readEnv("admin.api.key").then((key) =>
            cy.request({ url: `/api/family/${familyId}/photo`, headers: { "x-api-key": key }, encoding: "binary" }).its("body"),
        );

    after(() => {
        groupKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404]));
        cy.then(() => cy.cleanupFamilies([families.winner, families.duplicate].filter(Boolean)));
    });

    it("refuses people who are not administrators and changes nothing", () => {
        cy.makePrivateNoPermAPICall("GET", `/admin/api/family-merge/preview?winner=${families.winner}&duplicate=${families.duplicate}`, null, 403);
        cy.makePrivateNoPermAPICall("POST", "/admin/api/family-merge", { winnerId: families.winner, duplicateId: families.duplicate, planHash: "unseen" }, 403);
        readFamily(families.duplicate).its("Envelope").then((envelope) => expect(Number(envelope)).to.equal(envelopes.duplicate));
        readPerson(people.alex).its("FamId").then((famId) => expect(Number(famId)).to.equal(families.duplicate));
    });

    it("refuses a merge confirmed against a plan that no longer matches the families", () => {
        cy.makePrivateAdminAPICall("POST", "/admin/api/family-merge", { winnerId: families.winner, duplicateId: families.duplicate, planHash: "0".repeat(64) }, 409)
            .its("body.message")
            .should("contain", "Review the merge again");
        readFamily(families.duplicate).its("Envelope").then((envelope) => expect(Number(envelope)).to.equal(envelopes.duplicate));
        readPerson(people.alex).its("FamId").then((famId) => expect(Number(famId)).to.equal(families.duplicate));
    });

    it("lists the values that differ, the members who move, the same people in both families and what moves", () => {
        previewMerge(families.winner, families.duplicate).then((plan) => {
            expect(plan.blockers).to.deep.equal([]);

            const envelope = plan.conflicts.find((row) => row.key === "family:Envelope");
            expect(envelope.winner).to.equal(String(envelopes.winner));
            expect(envelope.duplicate).to.equal(String(envelopes.duplicate));
            const audit = plan.conflicts.find((row) => row.key === "custom:c5");
            expect(audit.winner).to.equal(`Kept audit ${suffix}`);
            expect(audit.duplicate).to.equal(`Duplicate audit ${suffix}`);
            expect(plan.fills).to.deep.include({ label: "Family Since Year", value: "2004" });
            expect(plan.fills).to.deep.include({ label: "External Family ID", value: `EXT${suffix}` });

            const newsletter = plan.conflicts.find((row) => row.key === "family:SendNewsletter");
            expect(newsletter.winner, "a recorded No stays a choice").to.equal("No");
            expect(newsletter.duplicate).to.equal("Yes");
            expect(plan.conflicts.some((row) => row.key === "family:Photo"), "both photos are a choice").to.equal(true);
            const grant = plan.conflicts.find((row) => row.key.startsWith("portal:"));
            expect(grant.winner).to.equal("Stops working");
            expect(grant.duplicate).to.equal("Change family details");
            expect(plan.warnings.join(" ")).to.contain("portal permission");

            expect(plan.members.map((member) => member.id).sort()).to.deep.equal([people.alex, people.samDuplicate].sort());
            expect(plan.samePeople.map((pair) => [pair.winner.id, pair.duplicate.id]), "Sam is in both families").to.deep.equal([[people.samKept, people.samDuplicate]]);
            expect(plan.warnings.join(" ")).to.contain("never merges them");

            const listed = Object.fromEntries(plan.moves.map((kind) => [kind.label, kind.count]));
            expect(listed.Members).to.equal(2);
            expect(listed["Pledges and payments"]).to.equal(1);
            expect(listed.Properties).to.equal(1);
            expect(listed.Notes).to.be.at.least(1);
        });
    });

    it("moves the members and history into the kept family, takes the picked values, removes the duplicate family and records the merge", () => {
        // The kept family already has a photo stored under its GUID; the picked photo replaces it.
        readFamilyPhoto(families.duplicate).as("duplicatePhoto");

        // Sam once held the same permission on the kept family; it has ended.
        cy.makePrivateAdminAPICall("POST", `/admin/api/person/${people.samDuplicate}/sign-in/grants`, {
            capability: "portal.family.edit",
            scopeId: families.winner,
            endsOn: "2099-01-01",
            reason: `family merge ended ${suffix}`,
        }, 201).then(({ body }) => endPortalGrant(body.grantId));

        previewMerge(families.winner, families.duplicate).then((plan) => {
            const grant = plan.conflicts.find((row) => row.key.startsWith("portal:"));
            return cy.makePrivateAdminAPICall("POST", "/admin/api/family-merge", {
                winnerId: families.winner,
                duplicateId: families.duplicate,
                picks: { "family:Envelope": "duplicate", "custom:c5": "winner", "family:Photo": "duplicate", [grant.key]: "duplicate" },
                planHash: plan.planHash,
            }, 200);
        }).then(({ body }) => {
            expect(body.url).to.match(new RegExp(`/people/family/${families.winner}$`));
            const moved = Object.fromEntries(body.moved.map((kind) => [kind.label, kind.count]));
            expect(moved.Members).to.equal(2);
            expect(moved["Pledges and payments"]).to.equal(1);
        });

        cy.makePrivateAdminAPICall("GET", `/api/family/${families.duplicate}`, null, 404);

        // Per-field pick: the duplicate's envelope number.
        readFamily(families.winner).then((family) => {
            expect(Number(family.Envelope), "picked envelope").to.equal(envelopes.duplicate);
            expect(family.SendNewsletter, "newsletter No was kept").to.equal("FALSE");
            expect(family.ExternalId).to.equal(`EXT${suffix}`);
        });

        // Every person of both families has one membership, in the kept family. Both
        // records of Sam remain: a family merge never merges people.
        [people.pat, people.samKept, people.alex, people.samDuplicate].forEach((id) => {
            readPerson(id).its("FamId").then((famId) => expect(Number(famId), `family of person ${id}`).to.equal(families.winner));
        });

        cy.makePrivateAdminAPICall("GET", `/api/payments/family/${families.winner}/list?fyid=0`, null, 200)
            .its("body.data")
            .should("have.length", 1);

        cy.makePrivateAdminAPICall("GET", `/api/family/${families.winner}/notes`, null, 200)
            .its("body.notes")
            .then((notes) => {
                const texts = notes.map((note) => note.text);
                expect(texts).to.include(`kept family note ${suffix}`);
                expect(texts).to.include(`duplicate family note ${suffix}`);
            });

        cy.makePrivateAdminAPICall("GET", `/api/people/properties/family/${families.winner}`, null, 200)
            .its("body")
            .then((properties) => expect(properties.map((property) => Number(property.id))).to.include(FAMILY_PROPERTY_ID));

        // Custom fields: the kept value of the picked field stays, the empty one fills.
        cy.setupAdminApiSession();
        cy.request(`/people/family/${families.winner}`).its("body").then((html) => {
            const custom = Cypress.$(new DOMParser().parseFromString(html, "text/html")).find("#family-custom-fields").text();
            expect(custom).to.contain(`Kept audit ${suffix}`);
            expect(custom).not.to.contain(`Duplicate audit ${suffix}`);
            expect(custom).to.contain("2004");
        });

        cy.makePrivateAdminAPICall("GET", `/api/timeline/family/${families.winner}`, null, 200).then(({ body }) => {
            const merges = Object.values(body.timeline).filter((item) => item.type === "merge");
            const publicNote = merges.find((item) => !item.isPrivate);
            const detail = merges.find((item) => item.isPrivate);
            expect(publicNote.text).to.contain("merged the duplicate family");
            expect(publicNote.text).to.contain(`#${families.duplicate}`);
            expect(publicNote.text).to.contain(`Alex${suffix}`);
            expect(publicNote.text).to.not.contain("Pledges and payments");
            expect(detail.text).to.contain("Pledges and payments: 1");
            expect(detail.text).to.contain("Envelope");
            expect(detail.text).to.contain("External Family ID");
        });

        // Non-admin, non-author users and non-owner administrators see only the
        // public merge event and never the restricted merge detail (#13010).
        const assertPrivateMergeHidden = (body, viewerLabel) => {
            const merges = Object.values(body.timeline).filter((item) => item.type === "merge");
            expect(merges, `${viewerLabel} sees only the public merge event`).to.have.length(1);
            expect(merges[0].isPrivate, `${viewerLabel} merge event is public`).to.not.equal(true);
            expect(merges[0].text).to.contain("merged the duplicate family");
            expect(merges[0].text).to.not.contain("Pledges and payments");
            expect(merges[0].text).to.not.contain("External Family ID");
        };
        cy.makePrivateUserAPICall("GET", `/api/timeline/family/${families.winner}`, null, 200)
            .then(({ body }) => assertPrivateMergeHidden(body, "Notes user"));
        cy.makePrivateEditRecordsAPICall("GET", `/api/timeline/family/${families.winner}`, null, 200)
            .then(({ body }) => assertPrivateMergeHidden(body, "EditRecords non-Notes user"));
        cy.personaAPICall("core-administrator", "GET", `/api/timeline/family/${families.winner}`, null, 200)
            .then(({ body }) => assertPrivateMergeHidden(body, "non-owner administrator"));

        cy.get("@duplicatePhoto").then((duplicatePhoto) => readFamilyPhoto(families.winner).should("eq", duplicatePhoto));

        cy.makePrivateAdminAPICall("POST", `/admin/api/person/${people.samDuplicate}/sign-in/grants`, {
            capability: "portal.family.edit",
            scopeId: families.winner,
            endsOn: "2099-01-01",
            reason: `family merge again ${suffix}`,
        }, 409).its("body.message").should("contain", "already has this permission");
    });
});

describe("API — Family merge keeps an External Family ID of 0", () => {
    const suffix = `${Date.now()}`.slice(-6);
    const families = {};

    before(() => {
        createPersonInEditor({ FirstName: `Kept${suffix}`, LastName: `${LAST_NAME}zero`, Gender: 1, Classification: 1, Family: -1, FamilyRole: 1 })
            .then((id) => readPerson(id))
            .then((person) => {
                families.winner = Number(person.FamId);
                return createPersonInEditor({ FirstName: `Dup${suffix}`, LastName: `${LAST_NAME}zero`, Gender: 1, Classification: 1, Family: -1, FamilyRole: 1 });
            })
            .then((id) => readPerson(id))
            .then((person) => {
                families.duplicate = Number(person.FamId);
            });
        cy.then(() => saveFamilyEditor(families.duplicate, { ExternalID: "0" }));
    });

    after(() => {
        cy.then(() => cy.cleanupFamilies([families.winner, families.duplicate].filter(Boolean)));
    });

    it("offers the duplicate's 0 and keeps it after the merge", () => {
        readFamily(families.duplicate).its("ExternalId").should("equal", "0");
        previewMerge(families.winner, families.duplicate)
            .then((plan) => {
                expect(plan.fills).to.deep.include({ label: "External Family ID", value: "0" });
                return cy.makePrivateAdminAPICall("POST", "/admin/api/family-merge", {
                    winnerId: families.winner,
                    duplicateId: families.duplicate,
                    planHash: plan.planHash,
                }, 200);
            });
        readFamily(families.winner).its("ExternalId").should("equal", "0");
    });
});

describe("API: Family merge keeps a family detail hidden from the directories when either family hid it", () => {
    const suffix = Cypress._.random(1e5, 1e6);
    const KEPT = `Keptdir${suffix}`;
    const DUPLICATE = `Dupdir${suffix}`;
    const families = {};
    const ids = {};
    // POST with nothing to change answers with the person's current directory choice.
    const familyChoice = (personId) => cy.makePrivateAdminAPICall("POST", `/api/person/${personId}/directory`, {}, 200).its("body.directory.show");

    before(() => {
        createHousehold({ name: `${LAST_NAME}dir`, address1: "5 Kept Lane", city: "Springfield" }, [{ firstName: KEPT, lastName: `${LAST_NAME}dir`, roleId: HEAD }]).then(
            (household) => {
                families.winner = household.familyId;
                Object.assign(ids, household.ids);
            },
        );
        createHousehold({ name: `${LAST_NAME}dir`, homePhone: "(555) 010-7700" }, [{ firstName: DUPLICATE, lastName: `${LAST_NAME}dir`, roleId: HEAD }]).then(
            (household) => {
                families.duplicate = household.familyId;
                Object.assign(ids, household.ids);
            },
        );
        // The kept family hides its address, the duplicate its home phone.
        cy.then(() => setDirectoryChoice(ids[KEPT], { show: { familyAddress: false } }));
        cy.then(() => setDirectoryChoice(ids[DUPLICATE], { show: { familyHomePhone: false } }));
    });

    after(() => {
        cy.then(() => cy.cleanupFamilies([families.winner, families.duplicate].filter(Boolean)));
    });

    it("hides the surviving family's address and home phone after the merge", () => {
        familyChoice(ids[KEPT]).should("deep.include", { familyAddress: false, familyHomePhone: true });
        previewMerge(families.winner, families.duplicate).then((plan) =>
            cy.makePrivateAdminAPICall("POST", "/admin/api/family-merge", { winnerId: families.winner, duplicateId: families.duplicate, planHash: plan.planHash }, 200),
        );
        readFamily(families.winner).its("HomePhone").should("eq", "(555) 010-7700");
        familyChoice(ids[KEPT]).should("deep.include", { familyAddress: false, familyHomePhone: false });
    });
});

describe("API: Family merge carries related-family links", () => {
    const families = {};

    before(() => {
        const suffix = Date.now();
        createPersonInEditor({ FirstName: `RelWinner${suffix}`, LastName: `${LAST_NAME}rel`, Gender: 1, Classification: 1, Family: -1, FamilyRole: 1 })
            .then((id) => readPerson(id))
            .then((person) => {
                families.winner = Number(person.FamId);
                return createPersonInEditor({ FirstName: `RelDup${suffix}`, LastName: `${LAST_NAME}rel`, Gender: 1, Classification: 1, Family: -1, FamilyRole: 1 });
            })
            .then((id) => readPerson(id))
            .then((person) => {
                families.duplicate = Number(person.FamId);
                return createPersonInEditor({ FirstName: `RelThird${suffix}`, LastName: `${LAST_NAME}rel`, Gender: 1, Classification: 1, Family: -1, FamilyRole: 1 });
            })
            .then((id) => readPerson(id))
            .then((person) => {
                families.third = Number(person.FamId);
                return createPersonInEditor({ FirstName: `RelShared${suffix}`, LastName: `${LAST_NAME}rel`, Gender: 1, Classification: 1, Family: -1, FamilyRole: 1 });
            })
            .then((id) => readPerson(id))
            .then((person) => {
                families.shared = Number(person.FamId);
            })
            .then(() => cy.makePrivateAdminAPICall("POST", `/api/family/${families.duplicate}/relationships`, { relatedFamilyId: families.third, type: "parent" }, 201))
            .then(() => cy.makePrivateAdminAPICall("POST", `/api/family/${families.winner}/relationships`, { relatedFamilyId: families.duplicate, type: "sibling" }, 201))
            .then(() => cy.makePrivateAdminAPICall("POST", `/api/family/${families.winner}/relationships`, { relatedFamilyId: families.shared, type: "extended" }, 201))
            .then(() => cy.makePrivateAdminAPICall("POST", `/api/family/${families.duplicate}/relationships`, { relatedFamilyId: families.shared, type: "other" }, 201));
    });

    after(() => {
        cy.then(() => cy.cleanupFamilies([families.winner, families.duplicate, families.third, families.shared].filter(Boolean)));
    });

    it("carries non-duplicate links to the winner, drops self-links, and preserves existing winner links", () => {
        previewMerge(families.winner, families.duplicate)
            .then((plan) => cy.makePrivateAdminAPICall("POST", "/admin/api/family-merge", {
                winnerId: families.winner,
                duplicateId: families.duplicate,
                planHash: plan.planHash,
            }, 200));

        cy.makePrivateAdminAPICall("GET", `/api/family/${families.winner}/relationships`, null, 200).then(({ body }) => {
            const rels = body.relationships || [];
            const thirdRel = rels.find((r) => Number(r.familyId) === Number(families.third));
            const sharedRel = rels.find((r) => Number(r.familyId) === Number(families.shared));
            const selfOrDup = rels.find((r) => [Number(families.winner), Number(families.duplicate)].includes(Number(r.familyId)));

            expect(thirdRel, "carried third family link").to.exist;
            expect(thirdRel.type).to.eq("parent");
            expect(sharedRel, "existing winner link preserved").to.exist;
            expect(sharedRel.type).to.eq("extended");
            expect(selfOrDup, "no self or duplicate link").to.be.undefined;
        });
    });
});
