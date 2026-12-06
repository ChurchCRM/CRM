/// <reference types="cypress" />

import { clearRecordGuid, recordGuid, storedGuid } from "../../support/photo-guid-fixtures";
import { backupAndRestoreFull, IMAGES_ROOT, photoFiles, writeLegacyPhoto } from "../../support/photo-guid-migration";

/**
 * Photo GUID lazy heal after restore
 *
 * Runs after 03 restored the demo church. Seeds photos under their legacy {id}.ext names
 * on records whose GUIDs are cleared: the state a church upgrading to 7.9.0 is in, since
 * the upgrade backfills no GUIDs and renames no photos.
 *
 * A restore by itself renames nothing and creates no GUIDs. Each photo heals the first
 * time something shows or changes it, exactly that one record; an untouched photo keeps
 * serving from its legacy name. Disk checks run before any page or photo request that
 * could itself be the first touch.
 */
describe("03b - Photo GUID lazy heal after restore", () => {
    const adminCredentials = { username: "admin", password: "changeme" };

    const loginAsAdmin = () => {
        cy.clearCookies();
        cy.visit("/login");
        cy.get("input[name=User]").type(adminCredentials.username);
        cy.get("input[name=Password]").type(adminCredentials.password + "{enter}");
        cy.expectStaffSignedIn({ timeout: 15000 });
    };

    const guidSnapshot = () =>
        storedGuid("Person", personA).then((a) =>
            storedGuid("Person", personB).then((b) => storedGuid("Family", family).then((f) => ({ personA: a, personB: b, family: f }))),
        );

    let personA;
    let personB;
    let family;
    let seeded;
    let beforeFiles;
    const orphans = ["Person/2147483647.JPG", "Family/2147483647.PnG"];

    before(() => {
        loginAsAdmin();
        cy.request("/api/persons/latest").its("body.people").then((people) => {
            expect(people).to.have.length.at.least(3);
            // Not person 1: the signed-in admin's avatar loads on every page and heals the photo.
            [personA, personB] = people.map(({ PersonId }) => Number(PersonId)).filter((id) => id !== 1);
        });
        cy.request("/api/families/latest").its("body.families").then((families) => {
            family = Number(families[0].FamilyId);
        });
        cy.then(() => {
            // Start each record with no photo under either name.
            [personA, personB].forEach((id) => cy.request("DELETE", `/api/person/${id}/photo`));
            cy.request("DELETE", `/api/family/${family}/photo`);

            writeLegacyPhoto("Person", personA, "png");
            writeLegacyPhoto("Person", personB, "JPG");
            writeLegacyPhoto("Family", family, "PnG");
            writeLegacyPhoto("Person", 2147483647, "JPG");
            writeLegacyPhoto("Family", 2147483647, "PnG");

            // Stage the post-upgrade state: a legacy-named photo and no GUID to name it by.
            clearRecordGuid("Person", personA);
            clearRecordGuid("Person", personB);
            clearRecordGuid("Family", family);

            seeded = [`Person/${personA}.png`, `Person/${personB}.JPG`, `Family/${family}.PnG`];
            return photoFiles().then((files) => {
                beforeFiles = files;
            });
        });
    });

    it("stages legacy-named photos on records with no GUID", () => {
        seeded.forEach((file) => expect(beforeFiles, file).to.have.property(file));
        orphans.forEach((file) => expect(beforeFiles, file).to.have.property(file));
        guidSnapshot().then((guids) => expect(guids).to.deep.equal({ personA: null, personB: null, family: null }));
    });

    it("renames nothing and creates no GUIDs when a backup is restored", () => {
        loginAsAdmin();
        // Snapshot after sign-in: the restore window is what is measured, so any heal a
        // page render already caused is part of the "before", not of the restore.
        photoFiles().then((files) => {
            const beforeRestore = files;
            guidSnapshot().then((guidsBefore) => {
                backupAndRestoreFull();
                photoFiles().then((after) => expect(after).to.deep.equal(beforeRestore));
                guidSnapshot().then((guidsAfter) => expect(guidsAfter).to.deep.equal(guidsBefore));
            });
        });
    });

    it("heals exactly one record on its first touch and leaves the others legacy", () => {
        loginAsAdmin();
        guidSnapshot().then((guids) => {
            const target = [
                { type: "Person", id: personA, guid: guids.personA, legacy: `Person/${personA}.png` },
                { type: "Person", id: personB, guid: guids.personB, legacy: `Person/${personB}.JPG` },
                { type: "Family", id: family, guid: guids.family, legacy: `Family/${family}.PnG` },
            ].find((candidate) => candidate.guid === null);
            expect(target, "at least one seeded record is still unhealed").to.not.equal(undefined);
            const bystanders = seeded.filter((file) => file !== target.legacy);

            if (target.type === "Person") {
                cy.request(`/api/person/${target.id}/avatar`).its("body.hasPhoto").should("eq", true);
            } else {
                cy.visit(`/people/family/${target.id}`);
                cy.get("#view-larger-image-btn").should("exist");
            }

            recordGuid(target.type, target.id).then((guid) => {
                photoFiles().then((files) => {
                    expect(files, target.legacy).to.not.have.property(target.legacy);
                    const healed = Object.keys(files).filter((file) => file.startsWith(`${target.type}/${guid}.`));
                    expect(healed, `${target.type} ${target.id} photo under its GUID name`).to.have.length(1);
                    expect(files[healed[0]]).to.equal(beforeFiles[target.legacy]);
                    // The bystanders were not touched: same files, same bytes.
                    bystanders.forEach((file) => expect(files[file], file).to.equal(beforeFiles[file]));
                    orphans.forEach((file) => expect(files, file).to.have.property(file));
                });
            });
            guidSnapshot().then((after) => {
                const key = target.type === "Family" ? "family" : target.id === personA ? "personA" : "personB";
                expect(after[key], "the touched record's GUID").to.be.a("string");
            });
        });
    });

    it("keeps serving an untouched photo at its legacy URL, still unhealed", () => {
        guidSnapshot().then((guids) => {
            const untouched = [
                { type: "Person", id: personB, guid: guids.personB, legacy: `Person/${personB}.JPG` },
                { type: "Family", id: family, guid: guids.family, legacy: `Family/${family}.PnG` },
                { type: "Person", id: personA, guid: guids.personA, legacy: `Person/${personA}.png` },
            ].find((candidate) => candidate.guid === null);
            expect(untouched, "at least one seeded record is still unhealed").to.not.equal(undefined);

            // The web server serves the file under its legacy name without any PHP
            // running, so this read cannot be the touch that heals it.
            cy.request({ url: `/Images/${untouched.legacy}`, failOnStatusCode: false }).its("status").should("eq", 200);
            storedGuid(untouched.type, untouched.id).should("eq", null);
            photoFiles().then((files) => expect(files, untouched.legacy).to.have.property(untouched.legacy));
        });
    });

    it("still renames nothing on a second restore, healed or not", () => {
        loginAsAdmin();
        photoFiles().then((files) => {
            const beforeRestore = files;
            guidSnapshot().then((guidsBefore) => {
                backupAndRestoreFull();
                photoFiles().then((after) => expect(after).to.deep.equal(beforeRestore));
                guidSnapshot().then((guidsAfter) => expect(guidsAfter).to.deep.equal(guidsBefore));
            });
        });
    });

    after(() => {
        cy.exec(`rm -f ${orphans.map((file) => `${IMAGES_ROOT}/${file}`).join(" ")}`);
    });
});
