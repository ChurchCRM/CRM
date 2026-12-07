/**
 * Helpers for the photo GUID migration specs (#12156). The new-system and upgrade stacks mount
 * src/ as the web root, so the runner sees the server's photo folders under src/Images.
 */
export const IMAGES_ROOT = "src/Images";
export const LEGACY_NAME = /^(Person|Family)\/\d+\.(png|jpe?g|gif|webp)$/i;
export const GUID_NAME = /^(Person|Family)\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.(png|jpe?g|gif|webp)$/i;

const PNG_BASE64 = "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==";
const DEMO_JPG = "src/admin/demo/images/people/adult-female-1.jpg";

/** Every Person and Family photo file on disk, as { "Person/12.png": sha256 }. */
export const photoFiles = () =>
    cy
        .exec(
            `cd ${IMAGES_ROOT} && find Person Family -maxdepth 1 -type f \\( -iname '*.png' -o -iname '*.jpg' -o -iname '*.jpeg' -o -iname '*.gif' -o -iname '*.webp' \\) -exec sha256sum {} +`,
        )
        .then(({ stdout }) =>
            Object.fromEntries(
                stdout
                    .split("\n")
                    .filter(Boolean)
                    .map((line) => {
                        const [hash, file] = line.trim().split(/\s+/);
                        return [file, hash];
                    }),
            ),
        );

/** Write a photo under its legacy {id}.ext name, the way installs before #10195 stored it. */
export const writeLegacyPhoto = (type, id, extension = "png") => {
    const target = `${IMAGES_ROOT}/${type}/${id}.${extension}`;
    if (extension.toLowerCase() === "png") {
        return cy.writeFile(target, Cypress.Buffer.from(PNG_BASE64, "base64"), null);
    }
    return cy.exec(`cp ${DEMO_JPG} ${target}`);
};

/** The latest "Photo GUID migration summary" counts from the app log. */
export const lastMigrationSummary = () =>
    cy.exec(`grep -h "Photo GUID migration summary" src/logs/*-app.log | tail -n 1`, { failOnNonZeroExit: false }).then(({ stdout }) => {
        const match = stdout.match(/Photo GUID migration summary (\{[^}]*\})/);
        expect(match, "a photo GUID migration summary in the app log").to.not.equal(null);
        return JSON.parse(match[1]);
    });

/**
 * Make a full backup (database and Images), download it, and restore it through the restore
 * page. Expects a signed-in admin; ends signed out on the sign-in page.
 */
export const backupAndRestoreFull = () => {
    // A full backup (database + Images archive) can take well over two minutes on a loaded
    // CI runner: run 47705008953 logged both full backups completing server-side in ~126s,
    // just past a 120s request timeout, which failed the spec and cascaded into its later tests.
    cy.request({ method: "POST", url: "/admin/api/database/backup", body: { BackupType: 3 }, timeout: 300000 }).then((response) => {
        const backupName = response.body.BackupDownloadFileName.replace(/^.*[\\/]/, "");
        const restoreFile = `${Cypress.config("downloadsFolder")}/${backupName}`;
        cy.sessionCsrfToken()
            .then((csrfToken) =>
                cy.request({
                    method: "POST",
                    url: `/admin/api/database/download/${backupName}`,
                    form: true,
                    body: { csrf_token: csrfToken },
                    encoding: "binary",
                    timeout: 60000,
                }),
            )
            .then((download) => cy.writeFile(restoreFile, download.body, "binary"));
        cy.visit("/admin/system/restore");
        cy.get("#restoreFile").selectFile(restoreFile, { force: true });
        cy.get("#fileInfo").should("be.visible");
        cy.get("#submitRestore").click();
        cy.get("#restoreSuccessModal", { timeout: 180000 }).should("be.visible");
        cy.location("pathname", { timeout: 30000 }).should("match", /\/session(\/begin)?\/?$/);
    });
};

/** For each seeded legacy file, the GUID-named file in the same folder with the same bytes. */
export const expectMovedToGuidNames = (before, after, seeded, retained = []) => {
    expect(Object.keys(after).filter((file) => LEGACY_NAME.test(file))).to.have.members(retained);
    retained.forEach((file) => expect(after[file], file).to.equal(before[file]));
    seeded.forEach((legacyFile) => {
        const folder = legacyFile.split("/")[0];
        const moved = Object.keys(after).filter(
            (file) =>
                file.startsWith(`${folder}/`) &&
                GUID_NAME.test(file) &&
                file.endsWith(legacyFile.slice(legacyFile.lastIndexOf(".")).toLowerCase()) &&
                after[file] === before[legacyFile] &&
                !(file in before),
        );
        expect(moved, `${legacyFile} now stored under a GUID name`).to.have.length(1);
    });
};
