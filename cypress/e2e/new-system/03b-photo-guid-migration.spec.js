/// <reference types="cypress" />

import { clearRecordGuid, recordGuid, storedGuid } from "../../support/photo-guid-fixtures";
import { backupAndRestoreFull, IMAGES_ROOT, photoFiles, writeLegacyPhoto } from "../../support/photo-guid-migration";

/**
 * Photo GUID lazy heal after restore
 *
 * Runs after 03 restored the demo church. Seeds photos under their legacy {id}.ext names
 * on records whose GUIDs are cleared, the hardest case for the heal: it has to create the
 * GUID as well as copy the file (the 7.9.0 upgrade gives no record a GUID and moves no
 * photo; a raw SQL insert leaves a record with no GUID).
 *
 * A restore by itself moves nothing and creates no GUIDs. Each photo heals the first
 * time something shows or changes it, exactly that one record, by copying it to its GUID
 * name and leaving the legacy file in place; an untouched photo keeps
 * serving from its legacy name. Disk checks run before any page or photo request that
 * could itself be the first touch.
 */
describe("03b - Photo GUID lazy heal after restore", () => {
    const ownerCredentials = { username: "owner@testchurch.org", password: "OwnerP@ss1234!" };

    const loginAsAdmin = () => {
        cy.clearCookies();
        cy.visit("/login");
        cy.get("input[name=User]").type(ownerCredentials.username);
        cy.get("input[name=Password]").type(ownerCredentials.password + "{enter}");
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

    it("changes no photo file and creates no GUIDs when a backup is restored", () => {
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
        // Snapshot after sign-in: the sign-in render can itself heal a staged record, so the
        // bystanders are compared against the disk as it is right before the chosen touch.
        photoFiles().then((filesBeforeTouch) => guidSnapshot().then((guids) => {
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
                    // The heal copies: the legacy file stays, byte for byte, so a database or
                    // backup from before the heal still finds the photo.
                    expect(files[target.legacy], target.legacy).to.equal(filesBeforeTouch[target.legacy]);
                    const healed = Object.keys(files).filter((file) => file.startsWith(`${target.type}/${guid}.`));
                    expect(healed, `${target.type} ${target.id} photo under its GUID name`).to.have.length(1);
                    expect(files[healed[0]]).to.equal(filesBeforeTouch[target.legacy]);
                    // The bystanders were not touched: same files, same bytes.
                    bystanders
                        .filter((file) => file in filesBeforeTouch)
                        .forEach((file) => expect(files[file], file).to.equal(filesBeforeTouch[file]));
                    orphans.forEach((file) => expect(files, file).to.have.property(file));
                });
            });
            guidSnapshot().then((after) => {
                const key = target.type === "Family" ? "family" : target.id === personA ? "personA" : "personB";
                expect(after[key], "the touched record's GUID").to.be.a("string");
            });
        }));
    });

    it("leaves an untouched photo on its legacy name, unhealed and blocked from direct access", () => {
        guidSnapshot().then((guids) => {
            const untouched = [
                { type: "Person", id: personB, guid: guids.personB, legacy: `Person/${personB}.JPG` },
                { type: "Family", id: family, guid: guids.family, legacy: `Family/${family}.PnG` },
                { type: "Person", id: personA, guid: guids.personA, legacy: `Person/${personA}.png` },
            ].find((candidate) => candidate.guid === null);
            expect(untouched, "at least one seeded record is still unhealed").to.not.equal(undefined);

            // Images/{Person,Family}/.htaccess denies direct requests (GHSA-r286-h493-ppwj);
            // the web server answers without any PHP running, so this cannot heal it either.
            cy.request({ url: `/Images/${untouched.legacy}`, failOnStatusCode: false }).its("status").should("not.eq", 200);
            storedGuid(untouched.type, untouched.id).should("eq", null);
            photoFiles().then((files) => expect(files, untouched.legacy).to.have.property(untouched.legacy));
        });
    });

    it("still changes no photo file on a second restore, healed or not", () => {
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
        cy.shell(`rm -f ${orphans.map((file) => `${IMAGES_ROOT}/${file}`).join(" ")}`);
    });
});
