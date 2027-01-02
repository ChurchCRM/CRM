import { clearRecordGuid, recordGuid, storedGuid } from '../../support/photo-guid-fixtures';

const sqlBackup = (backupType = 2) =>
    cy.request({ method: 'POST', url: '/admin/api/database/backup', body: { BackupType: backupType }, timeout: 60000 }).then((response) => {
        const backupName = response.body.BackupDownloadFileName.replace(/^.*[\\/]/, '');
        return cy.sessionCsrfToken().then((csrfToken) =>
            cy
                .request({
                    method: 'POST',
                    url: `/admin/api/database/download/${backupName}`,
                    form: true,
                    body: { csrf_token: csrfToken },
                    encoding: 'binary',
                    timeout: 60000,
                })
                .then((download) => Cypress.Buffer.from(download.body, 'binary')),
        );
    });

const submitRestore = (contents, fileName) => {
    cy.visit('/admin/system/restore');
    cy.get('#restoreFile').should(($input) => {
        const win = $input[0].ownerDocument.defaultView;
        expect(win.jQuery._data($input[0], 'events')).to.have.property('change');
    });
    cy.get('#restoreFile').selectFile({ contents, fileName }, { force: true });
    cy.get('#submitRestore').click();
};

const keepsLiveDataAfter = (fromBackup, ...messages) => {
    cy.request('/api/deposits?fyid=0').its('body.Deposits').should('be.an', 'array').and('not.be.empty').as('depositsBefore', { type: 'static' });
    sqlBackup().then((backup) => {
        cy.adminRequestLogin();
        submitRestore(fromBackup(backup), 'Church Backup.sql');
    });
    messages.reduce((error, message) => error.and('contain', message), cy.get('#errorMessage', { timeout: 60000 }).should('be.visible'));
    cy.get('@depositsBefore').then((depositsBefore) => {
        cy.request('/api/deposits?fyid=0').its('body.Deposits').should('deep.equal', depositsBefore);
    });
    cy.adminRequestLogin();
    cy.visit('/dashboard');
    cy.expectStaffSignedIn();
};

describe('Admin Restore Database', () => {
    beforeEach(() => {
        cy.setupAdminSession();
    });

    it('should load the restore page', () => {
        cy.visit('/admin/system/restore');
        cy.contains('Restore Database').should('be.visible');
    });

    it('should display restore options and file upload', () => {
        cy.visit('/admin/system/restore');
        
        // Should have file input or restore interface
        cy.get('.card').should('exist');
    });

    for (const [context, path] of [
        ['standard', '/admin/system/restore'],
        ['onboarding', '/admin/system/restore?context=onboarding'],
    ]) {
        it(`warns about restoring member photos before file selection in the ${context} restore flow`, () => {
            cy.visit(path);
            cy.get('#restoreFile').should('have.value', '');
            cy.get('#photoRestoreWarning')
                .should('be.visible')
                .and('contain.text', 'use a full backup (.tar.gz) that includes the database and photo files')
                .and('contain.text', 'Member photos will no longer appear if you restore a SQL-only backup made before ChurchCRM changed how it names photo files.');
        });
    }

    it('should warn how to raise the limit when the selected file is too large', () => {
        cy.visit('/admin/system/restore');
        cy.get('#uploadLimitWarning').should('not.be.visible');
        // jQuery binds the page handlers asynchronously, possibly after the load event
        cy.get("#restoreFile").should(($input) => {
            const win = $input[0].ownerDocument.defaultView;
            expect(win.jQuery._data($input[0], "events")).to.have.property("change");
        });
        cy.window().then((win) => {
            win.CRM.maxUploadSizeBytes = '10';
        });
        cy.get('#restoreFile').selectFile(
            { contents: Cypress.Buffer.from('-- larger than ten bytes'), fileName: 'big.sql' },
            { force: true },
        );
        cy.get('#uploadLimitWarning').should('be.visible').and('contain', 'upload_max_filesize');
        cy.contains('#uploadLimitWarning a', 'How to restore a larger backup')
            .should('be.visible')
            .and('have.attr', 'href')
            .and('include', 'docs.churchcrm.io/administration/backup-restore')
            .and('include', 'backup-too-large');

        cy.get('#restoreFile').selectFile(
            { contents: Cypress.Buffer.from('--'), fileName: 'small.sql' },
            { force: true },
        );
        cy.get('#uploadLimitWarning').should('not.be.visible');
    });

    it('accepts a backup whose file name has spaces, and reports a damaged file as damaged', () => {
        cy.visit('/admin/system/restore');
        cy.get('#restoreFile').should(($input) => {
            const win = $input[0].ownerDocument.defaultView;
            expect(win.jQuery._data($input[0], 'events')).to.have.property('change');
        });
        // A truncated gzip: the name is accepted, then decompressing fails before the database changes.
        cy.fixture('upgrade/damaged.sql.gz', null).as('damaged');
        cy.get('#restoreFile').selectFile({ contents: '@damaged', fileName: 'Church Backup.sql.gz' }, { force: true });
        cy.get('#submitRestore').click();
        // Not intercepted: Cypress rewrites an intercepted multipart body and breaks the gzip bytes.
        cy.get('#errorMessage', { timeout: 30000 }).should('contain', 'damaged or incomplete');
    });

    it('refuses gzip content named .sql before the database changes', () => {
        cy.request('/api/deposits?fyid=0').its('body.Deposits').should('be.an', 'array').and('not.be.empty').as('depositsBefore', { type: 'static' });
        cy.adminRequestLogin();
        cy.visit('/admin/system/restore');
        cy.get('#restoreFile').should(($input) => {
            const win = $input[0].ownerDocument.defaultView;
            expect(win.jQuery._data($input[0], 'events')).to.have.property('change');
        });
        cy.fixture('upgrade/damaged.sql.gz', null).as('gzipBytes');
        cy.get('#restoreFile').selectFile({ contents: '@gzipBytes', fileName: 'renamed.sql' }, { force: true });
        cy.get('#submitRestore').click();
        cy.get('#errorMessage', { timeout: 30000 }).should('contain', 'not a SQL backup').and('contain', 'database was not changed');
        cy.get('@depositsBefore').then((depositsBefore) => {
            cy.request('/api/deposits?fyid=0').its('body.Deposits').should('deep.equal', depositsBefore);
        });
        cy.adminRequestLogin();
        cy.visit('/dashboard');
        cy.expectStaffSignedIn();
    });

    it('puts the previous data back when a file that only looks like SQL fails to load', () => {
        keepsLiveDataAfter(() => Cypress.Buffer.from('CREATE this is not a dump;\n'), 'previous data was put back');
    });

    it('refuses a backup cut off part way through, before the database changes', () => {
        keepsLiveDataAfter((backup) => backup.subarray(0, Math.floor(backup.length * 0.6)), 'backup file is incomplete', 'database was not changed');
    });

    it('refuses a backup cut off between statements, which has lost its last line', () => {
        keepsLiveDataAfter(
            (backup) => backup.subarray(0, backup.lastIndexOf(';\n', Math.floor(backup.length / 2)) + 2),
            'backup file is incomplete',
            'database was not changed',
        );
    });

    it('puts the previous data back when the backup has only some of the tables, and names the missing ones', () => {
        keepsLiveDataAfter(
            (backup) =>
                Cypress.Buffer.from(
                    backup
                        .toString('utf8')
                        .replace(/^(\/\*!\d+ )?(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO|LOCK TABLES|ALTER TABLE) `(family_fam|pledge_plg)`[\s\S]*?;$/gm, ''),
                    'utf8',
                ),
            'does not have these tables: family_fam, pledge_plg',
            'previous data was put back',
        );
    });

    it('puts the previous data back when a complete backup fails on its last statement', () => {
        keepsLiveDataAfter(
            (backup) => {
                const footer = backup.lastIndexOf('-- Dump completed');
                return Cypress.Buffer.concat([backup.subarray(0, footer), Cypress.Buffer.from('DO no_such_function();\n'), backup.subarray(footer)]);
            },
            'previous data was put back',
        );
    });

    it('puts the previous data back when the restored backup cannot be upgraded, and says so', () => {
        cy.request('/api/deposits?fyid=0').its('body.Deposits').should('be.an', 'array').and('not.be.empty').as('depositsBefore', { type: 'static' });
        cy.fixture('restore/version-without-upgrade-path.sql', null).then((withoutUpgradePath) =>
            sqlBackup().then((backup) => {
                const footer = backup.lastIndexOf('-- Dump completed');
                cy.adminRequestLogin();
                submitRestore(Cypress.Buffer.concat([backup.subarray(0, footer), withoutUpgradePath, backup.subarray(footer)]), 'Church Backup.sql');
            }),
        );
        cy.get('#restoreSuccessModal', { timeout: 120000 }).should('be.visible');
        cy.get('#db-restore-undone', { timeout: 60000 }).should('contain', 'upgrading it to this version of ChurchCRM failed').and('contain', 'previous data was put back');
        cy.get('@depositsBefore').then((depositsBefore) => {
            cy.request('/api/deposits?fyid=0').its('body.Deposits').should('deep.equal', depositsBefore);
        });
        cy.adminRequestLogin();
        cy.visit('/dashboard');
        cy.expectStaffSignedIn();
    });

    it('refuses a backup made for another database, in words that say how to export it again', () => {
        cy.fixture('restore/use-another-database.sql', null).then((header) =>
            keepsLiveDataAfter(
                (backup) => Cypress.Buffer.concat([header, backup]),
                'loads into a database named "oldchurch"',
                'leave out --databases',
                'database was not changed',
            ),
        );
    });

    it('refuses a file that is not a backup type, in words that name the allowed types', () => {
        cy.intercept('POST', '**/database/restore*').as('restore');
        cy.visit('/admin/system/restore');
        cy.get('#restoreFile').should(($input) => {
            const win = $input[0].ownerDocument.defaultView;
            expect(win.jQuery._data($input[0], 'events')).to.have.property('change');
        });
        cy.get('#restoreFile').selectFile(
            { contents: Cypress.Buffer.from('-- notes'), fileName: 'Church Backup.txt' },
            { force: true },
        );
        cy.get('#submitRestore').click();
        cy.wait('@restore').its('response.statusCode').should('eq', 400);
        cy.get('#errorMessage').should('contain', 'Only .sql, .sql.gz, .tar.gz files are allowed.');
    });

    it('should show the standard warning card on the normal restore page', () => {
        cy.visit('/admin/system/restore');
        cy.contains('Important Warning').should('be.visible');
        cy.contains('CAUTION').should('be.visible');
    });

    it('should show the onboarding welcome card when context=onboarding', () => {
        cy.visit('/admin/system/restore?context=onboarding');
        cy.contains('Welcome Back!').should('be.visible');
        cy.contains("Let's restore your previous ChurchCRM data.").should('be.visible');
        // Standard warning should NOT appear
        cy.contains('Important Warning').should('not.exist');
    });

    it('should still show the file upload form in onboarding context', () => {
        cy.visit('/admin/system/restore?context=onboarding');
        cy.get('#dropzone').should('be.visible');
        cy.get('#restoreFile').should('exist');
        cy.get('#submitRestore').should('be.visible');
    });

    describe('SQL-only photo reconciliation', () => {
        const records = [
            { type: 'Person', dir: 'cypress/data/images/people', url: '/api/person/31/photo', id: 31 },
            { type: 'Family', dir: 'cypress/data/images/family', url: '/api/family/9/photo', id: 9 },
        ];
        const testFiles = new Set();
        const expectPhoto = (url) => cy.request(url).its('headers.content-type').should('include', 'image/png');

        after(() => {
            for (const path of testFiles) {
                cy.shell(`node -e "require('node:fs').rmSync(process.argv[1], { force: true })" ${path}`);
            }
        });

        it('removes GUID copies made after the backup and still serves the legacy photos', () => {
            const png = Cypress.Buffer.from(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
                'base64',
            );
            for (const { type, dir, id } of records) {
                clearRecordGuid(type, id);
                const legacyFile = `${dir}/${id}.png`;
                testFiles.add(legacyFile);
                cy.writeFile(legacyFile, png, null);
            }
            let referencedPhoto;
            expectPhoto('/api/person/10/photo');
            recordGuid('Person', 10).then((guid) => {
                referencedPhoto = `cypress/data/images/people/${guid}.png`;
                cy.readFile(referencedPhoto, null).should('exist');
            });
            sqlBackup().as('beforeHeal', { type: 'static' });

            const orphanFiles = [];
            for (const { type, dir, url, id } of records) {
                expectPhoto(url);
                recordGuid(type, id).then((guid) => {
                    const copy = `${dir}/${guid}.png`;
                    testFiles.add(copy);
                    orphanFiles.push(copy);
                    cy.readFile(copy, null).should('exist');
                });
            }

            cy.get('@beforeHeal').then((backup) => {
                cy.adminRequestLogin();
                submitRestore(backup, 'Before photo heal.sql');
            });
            cy.get('#restoreSuccessModal', { timeout: 120000 }).should('be.visible');
            cy.location('pathname', { timeout: 30000 }).should('match', /\/session(\/begin)?\/?$/);
            cy.then(() => {
                cy.readFile(referencedPhoto, null).should('exist');
                for (const copy of orphanFiles) {
                    cy.readFile(copy, null).should('not.exist');
                }
            });
            cy.adminRequestLogin();
            for (const { type, dir, url, id } of records) {
                storedGuid(type, id).should('eq', null);
                cy.readFile(`${dir}/${id}.png`, null).should('exist');
                expectPhoto(url);
                recordGuid(type, id).then((guid) => {
                    testFiles.add(`${dir}/${guid}.png`);
                });
            }
        });
    });

    [
        [2, 'Church Backup.sql'],
        [0, 'Church Backup.sql.gz'],
    ].forEach(([backupType, fileName]) =>
        it(`restores a complete ${fileName.replace('Church Backup', '')} backup`, () => {
            cy.request('/api/deposits?fyid=0').its('body.Deposits').should('be.an', 'array').and('not.be.empty').as('depositsBefore', { type: 'static' });
            sqlBackup(backupType).then((backup) => {
                cy.adminRequestLogin();
                submitRestore(backup, fileName);
            });
            cy.get('#restoreSuccessModal', { timeout: 120000 }).should('be.visible');
            cy.location('pathname', { timeout: 30000 }).should('match', /\/session(\/begin)?\/?$/);
            cy.adminRequestLogin();
            cy.get('@depositsBefore').then((depositsBefore) => {
                cy.request('/api/deposits?fyid=0').its('body.Deposits').should('deep.equal', depositsBefore);
            });
            cy.adminRequestLogin();
            cy.visit('/dashboard');
            cy.expectStaffSignedIn();
        }),
    );
});
