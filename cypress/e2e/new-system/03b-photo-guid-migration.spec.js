/// <reference types="cypress" />

import {
    backupAndRestoreFull,
    expectMovedToGuidNames,
    lastMigrationSummary,
    photoFiles,
    writeLegacyPhoto,
} from "../../support/photo-guid-migration";

/**
 * Photo GUID migration on restore (#12156)
 *
 * Runs after 03 restored the demo church. Seeds photos under their legacy {id}.ext names, as
 * a backup made before the migration holds them, then restores a full backup of that state.
 * The restore renames every legacy photo to its record's {guid}.ext (copy, verify, delete),
 * and restoring again changes nothing.
 *
 * Disk checks come before any page or photo request, because opening a photo also renames it
 * (#10195); only the restore can have moved the files at that point.
 */
describe("03b - Photo GUID file names after restore", () => {
    const adminCredentials = { username: "admin", password: "changeme" };

    const loginAsAdmin = () => {
        cy.clearCookies();
        cy.visit("/login");
        cy.get("input[name=User]").type(adminCredentials.username);
        cy.get("input[name=Password]").type(adminCredentials.password + "{enter}");
        cy.expectStaffSignedIn({ timeout: 15000 });
    };

    let migratedPerson;
    let jpegPerson;
    let halfMigratedPerson;
    let migratedFamily;
    let seeded;
    let beforeFiles;
    let afterFirstRestore;

    before(() => {
        loginAsAdmin();
        cy.request("/api/persons/latest").its("body.people").then((people) => {
            expect(people).to.have.length.at.least(3);
            // Not person 1: the signed-in admin's avatar loads on every page and renames the photo.
            [migratedPerson, jpegPerson, halfMigratedPerson] = people.map(({ PersonId }) => Number(PersonId)).filter((id) => id !== 1);
        });
        cy.request("/api/families/latest").its("body.families").then((families) => {
            migratedFamily = Number(families[0].FamilyId);
        });
        cy.then(() => {
            // Start each record with no photo under either name.
            [migratedPerson, jpegPerson, halfMigratedPerson].forEach((id) => cy.request("DELETE", `/api/person/${id}/photo`));
            cy.request("DELETE", `/api/family/${migratedFamily}/photo`);

            writeLegacyPhoto("Person", migratedPerson, "png");
            writeLegacyPhoto("Person", jpegPerson, "jpg");
            writeLegacyPhoto("Family", migratedFamily, "png");

            // Half-migrated: the photo already has its GUID name, and an interrupted run
            // left the legacy copy behind.
            writeLegacyPhoto("Person", halfMigratedPerson, "png");
            cy.request(`/api/person/${halfMigratedPerson}/photo`).its("status").should("eq", 200);
            writeLegacyPhoto("Person", halfMigratedPerson, "png");

            seeded = [`Person/${migratedPerson}.png`, `Person/${jpegPerson}.jpg`, `Family/${migratedFamily}.png`];
        });
    });

    it("shows the legacy-named photos before the migration", () => {
        loginAsAdmin();
        // The avatar check reports a photo without renaming it.
        [migratedPerson, jpegPerson, halfMigratedPerson].forEach((id) =>
            cy.request(`/api/person/${id}/avatar`).its("body.hasPhoto").should("eq", true),
        );
        photoFiles().then((files) => {
            beforeFiles = files;
            seeded.forEach((file) => expect(files, file).to.have.property(file));
            expect(files).to.have.property(`Person/${halfMigratedPerson}.png`);
        });
    });

    it("renames every legacy photo to its GUID name when a backup made before the migration is restored", () => {
        loginAsAdmin();
        backupAndRestoreFull();

        photoFiles().then((after) => {
            expectMovedToGuidNames(beforeFiles, after, seeded);
            expect(after, "the stale legacy copy is gone").to.not.have.property(`Person/${halfMigratedPerson}.png`);
            // Photos that already had GUID names are untouched.
            Object.keys(beforeFiles)
                .filter((file) => !seeded.includes(file) && file !== `Person/${halfMigratedPerson}.png`)
                .forEach((file) => expect(after[file], file).to.equal(beforeFiles[file]));
            expect(Object.keys(after)).to.have.length(Object.keys(beforeFiles).length - 1);
            afterFirstRestore = after;
        });

        lastMigrationSummary().then((summary) => {
            expect(summary.migrated).to.equal(seeded.length);
            expect(summary.failed).to.equal(0);
            expect(summary.alreadyMigrated).to.be.at.least(1);
        });
    });

    it("still shows every photo on its person and family page", () => {
        loginAsAdmin();
        [migratedPerson, jpegPerson, halfMigratedPerson].forEach((id) => {
            cy.request(`/api/person/${id}/photo`).its("headers.content-type").should("match", /^image\//);
            cy.visit(`/people/view/${id}`);
            cy.get("#view-larger-image-btn").should("exist");
        });
        cy.request(`/api/family/${migratedFamily}/photo`).its("headers.content-type").should("match", /^image\//);
        cy.visit(`/people/family/${migratedFamily}`);
        cy.get("#view-larger-image-btn").should("exist");
    });

    it("no longer serves a photo at its old record-number URL", () => {
        seeded.forEach((file) => {
            cy.request({ url: `/Images/${file}`, failOnStatusCode: false }).its("status").should("not.eq", 200);
        });
    });

    it("changes nothing when the migration runs again", () => {
        loginAsAdmin();
        backupAndRestoreFull();
        photoFiles().then((files) => expect(files).to.deep.equal(afterFirstRestore));
        lastMigrationSummary().then((summary) => {
            expect(summary.migrated).to.equal(0);
            expect(summary.failed).to.equal(0);
            expect(summary.alreadyMigrated).to.be.at.least(seeded.length + 1);
        });
    });
});
