/// <reference types="cypress" />

import {
    backupAndRestoreFull,
    expectMovedToGuidNames,
    IMAGES_ROOT,
    lastMigrationSummary,
    photoFiles,
    writeLegacyPhoto,
} from "../../support/photo-guid-migration";

/**
 * Photo GUID migration on restore (#12156)
 *
 * Runs after 03 restored the demo church. Seeds photos under their legacy {id}.ext names, as
 * a backup made before the migration holds them, then restores a full backup of that state.
 * The restore moves recoverable photos to GUID names and preserves orphaned and conflicting files.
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
    const orphans = ["Person/2147483647.JPG", "Family/2147483647.PnG"];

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
            writeLegacyPhoto("Person", jpegPerson, "JPG");
            writeLegacyPhoto("Family", migratedFamily, "PnG");
            writeLegacyPhoto("Person", 2147483647, "JPG");
            writeLegacyPhoto("Family", 2147483647, "PnG");

            // Half-migrated: the photo already has its GUID name, and an interrupted run
            // left the legacy copy behind.
            writeLegacyPhoto("Person", halfMigratedPerson, "png");
            cy.request(`/api/person/${halfMigratedPerson}/photo`).its("status").should("eq", 200);
            writeLegacyPhoto("Person", halfMigratedPerson, "PNG");

            seeded = [`Person/${migratedPerson}.png`, `Person/${jpegPerson}.JPG`, `Family/${migratedFamily}.PnG`];
        });
    });

    it("shows the legacy-named photos before the migration", () => {
        loginAsAdmin();
        // The avatar check reports a photo without renaming it.
        [migratedPerson, halfMigratedPerson].forEach((id) =>
            cy.request(`/api/person/${id}/avatar`).its("body.hasPhoto").should("eq", true),
        );
        photoFiles().then((files) => {
            beforeFiles = files;
            seeded.forEach((file) => expect(files, file).to.have.property(file));
            orphans.forEach((file) => expect(files).to.have.property(file));
            expect(files).to.have.property(`Person/${halfMigratedPerson}.PNG`);
        });
    });

    it("migrates mixed-case photo extensions and reports orphans during restore", () => {
        loginAsAdmin();
        backupAndRestoreFull();

        photoFiles().then((after) => {
            expectMovedToGuidNames(beforeFiles, after, seeded, orphans);
            expect(after, "the stale legacy copy is gone").to.not.have.property(`Person/${halfMigratedPerson}.PNG`);
            // Photos that already had GUID names are untouched.
            Object.keys(beforeFiles)
                .filter((file) => !seeded.includes(file) && file !== `Person/${halfMigratedPerson}.PNG`)
                .forEach((file) => expect(after[file], file).to.equal(beforeFiles[file]));
            expect(Object.keys(after)).to.have.length(Object.keys(beforeFiles).length - 1);
            afterFirstRestore = after;
        });

        lastMigrationSummary().then((summary) => {
            expect(summary.migrated).to.equal(seeded.length);
            expect(summary.failed).to.equal(0);
            expect(summary.alreadyMigrated).to.be.at.least(1);
            expect(summary.orphaned).to.equal(orphans.length);
        });
        cy.exec('grep -h "Photo GUID migration found a legacy photo with no matching record" src/logs/*-app.log').then(({ stdout }) => {
            orphans.forEach((file) => expect(stdout).to.include(`"file":"Images/${file}"`));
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
            expect(summary.orphaned).to.equal(orphans.length);
        });
    });

    it("preserves a legacy photo when its GUID destination contains different bytes", () => {
        loginAsAdmin();
        const conflict = `Person/${jpegPerson}.JpG`;
        cy.exec(`cp src/admin/demo/images/people/adult-female-2.jpg ${IMAGES_ROOT}/${conflict}`);
        photoFiles().then((files) => {
            const beforeConflictRestore = { ...afterFirstRestore, [conflict]: files[conflict] };
            expect(files).to.deep.equal(beforeConflictRestore);
            backupAndRestoreFull();
            photoFiles().then((after) => expect(after).to.deep.equal(beforeConflictRestore));
        });
        lastMigrationSummary().then((summary) => {
            expect(summary.failed).to.equal(1);
            expect(summary.migrated).to.equal(0);
        });
    });

    after(() => {
        cy.exec(`rm -f ${[...orphans, `Person/${jpegPerson}.JpG`].map((file) => `${IMAGES_ROOT}/${file}`).join(" ")}`);
    });
});
