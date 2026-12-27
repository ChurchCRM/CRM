/**
 * Helpers for the photo GUID lazy-heal specs. The new-system and upgrade stacks mount
 * src/ as the web root, so the runner sees the server's photo folders under src/Images.
 *
 * There is no bulk migration to assert against: a legacy-named photo is copied to its
 * record's GUID name only when something first shows or changes that photo (the legacy
 * file stays), and a backup restore moves nothing at all.
 */
export const IMAGES_ROOT = "src/Images";
export const LEGACY_NAME = /^(Person|Family)\/\d+\.(png|jpe?g|gif|webp)$/i;
export const GUID_NAME = /^(Person|Family)\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.(png|jpe?g|gif|webp)$/i;

const PNG_BASE64 = "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==";
const DEMO_JPG = "src/admin/demo/images/people/adult-female-1.jpg";

/** Every Person and Family photo file on disk, as { "Person/12.png": sha256 }. */
export const photoFiles = () =>
    cy
        .shell(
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
    return cy.shell(`cp ${DEMO_JPG} ${target}`);
};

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
