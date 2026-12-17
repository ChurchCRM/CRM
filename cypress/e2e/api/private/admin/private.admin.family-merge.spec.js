/// <reference types="cypress" />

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
        cy.setupAdminSession();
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

describe("API — Family merge carries related-family links onto the kept family", () => {
    const suffix = `${Date.now()}`.slice(-6);
    const families = {};

    const relationships = (familyId) =>
        cy.makePrivateAdminAPICall("GET", `/api/family/${familyId}/relationships`, null, 200).its("body.relationships");

    const link = (familyId, relatedFamilyId, type) =>
        cy.makePrivateAdminAPICall("POST", `/api/family/${familyId}/relationships`, { relatedFamilyId, type }, 201);

    const household = (firstName) =>
        createPersonInEditor({ FirstName: firstName, LastName: `${LAST_NAME}rel`, Gender: 1, Classification: 1, Family: -1, FamilyRole: 1 })
            .then((personId) => readPerson(personId))
            .then((person) => Number(person.FamId));

    before(() => {
        // The middle household is created between the two families, so one carried link is stored the other way around.
        household(`Kept${suffix}`)
            .then((id) => {
                families.winner = id;
                return household(`Mid${suffix}`);
            })
            .then((id) => {
                families.thirdMid = id;
                return household(`Dup${suffix}`);
            })
            .then((id) => {
                families.duplicate = id;
                return household(`High${suffix}`);
            })
            .then((id) => {
                families.thirdHigh = id;
                return household(`Shared${suffix}`);
            })
            .then((id) => {
                families.thirdShared = id;
            });

        cy.then(() => {
            expect(families.winner, "family ids follow creation order").to.be.below(families.thirdMid);
            expect(families.thirdMid).to.be.below(families.duplicate);
            expect(families.duplicate).to.be.below(families.thirdHigh);

            link(families.duplicate, families.thirdMid, "child");
            link(families.duplicate, families.thirdHigh, "parent");
            link(families.winner, families.thirdShared, "sibling");
            link(families.duplicate, families.thirdShared, "extended");
            link(families.winner, families.duplicate, "previous_household");
        });
    });

    after(() => {
        cy.then(() => cy.cleanupFamilies([families.winner, families.duplicate, families.thirdMid, families.thirdHigh, families.thirdShared].filter(Boolean)));
    });

    it("moves links to other households, keeps the kept family's existing link, and drops the link between the two families", () => {
        const prior = {};
        relationships(families.thirdMid).then((rows) => {
            prior.mid = rows[0].id;
        });
        relationships(families.thirdHigh).then((rows) => {
            prior.high = rows[0].id;
        });
        relationships(families.thirdShared).then((rows) => {
            prior.kept = rows.find((row) => row.familyId === families.winner).id;
            prior.dropped = rows.find((row) => row.familyId === families.duplicate).id;
        });

        previewMerge(families.winner, families.duplicate).then((plan) => {
            const listed = Object.fromEntries(plan.moves.map((kind) => [kind.label, kind.count]));
            expect(listed["Related Families"], "only links the kept family does not already have").to.equal(2);
            return cy.makePrivateAdminAPICall("POST", "/admin/api/family-merge", {
                winnerId: families.winner,
                duplicateId: families.duplicate,
                planHash: plan.planHash,
            }, 200);
        });

        cy.makePrivateAdminAPICall("GET", `/api/family/${families.duplicate}`, null, 404);

        relationships(families.winner).then((rows) => {
            expect(rows.map((row) => row.familyId).sort()).to.deep.equal([families.thirdMid, families.thirdHigh, families.thirdShared].sort());
            const typeByFamily = Object.fromEntries(rows.map((row) => [row.familyId, row.type]));
            expect(typeByFamily[families.thirdMid], "type survives the stored-id swap").to.equal("child");
            expect(typeByFamily[families.thirdHigh]).to.equal("parent");
            expect(typeByFamily[families.thirdShared], "the kept family's link wins").to.equal("sibling");
            expect(rows.some((row) => row.familyId === families.winner || row.familyId === families.duplicate)).to.equal(false);
        });

        relationships(families.thirdMid).then((rows) => {
            expect(rows).to.have.length(1);
            expect(rows[0].id, "a carried link is a new row").to.not.equal(prior.mid);
            expect(rows[0]).to.include({ familyId: families.winner, type: "parent" });
            return cy.makePrivateAdminAPICall("DELETE", `/api/family/${families.thirdMid}/relationships/${prior.mid}`, null, 404);
        });
        relationships(families.thirdMid).should("have.length", 1);
        relationships(families.thirdHigh).then((rows) => {
            expect(rows).to.have.length(1);
            expect(rows[0].id).to.not.equal(prior.high);
            expect(rows[0]).to.include({ familyId: families.winner, type: "child" });
            return cy.makePrivateAdminAPICall("DELETE", `/api/family/${families.thirdHigh}/relationships/${prior.high}`, null, 404);
        });
        relationships(families.thirdHigh).should("have.length", 1);
        relationships(families.thirdShared).then((rows) => {
            expect(rows).to.have.length(1);
            expect(rows[0].id, "the kept family's link keeps its id").to.equal(prior.kept);
            expect(rows[0]).to.include({ familyId: families.winner, type: "sibling" });
            return cy.makePrivateAdminAPICall("DELETE", `/api/family/${families.thirdShared}/relationships/${prior.dropped}`, null, 404);
        });
        relationships(families.thirdShared).should("have.length", 1);

        cy.makePrivateAdminAPICall("GET", `/api/timeline/family/${families.winner}`, null, 200).then(({ body }) => {
            const publicNote = Object.values(body.timeline).find((item) => item.type === "merge" && !item.isPrivate);
            expect(publicNote.text).to.contain("Related Families: 2");
        });
    });
});
