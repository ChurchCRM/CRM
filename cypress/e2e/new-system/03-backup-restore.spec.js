/// <reference types="cypress" />

/**
 * Backup and Restore Tests (Steps 6-9)
 * 
 * Tests run after demo data has been imported:
 * 6. Create a backup of the system (current demo state)
 * 7. Restore a backup the app made, via the restore page
 * 8. Verify data from that restore is valid
 * 9. Restore the demo backup to ensure restore works
 * 
 * Prerequisites: Demo data must have been imported (02-demo-import.spec.js)
 */

describe('03 - Backup and Restore', () => {
    // The restore page's file input is hidden (d-none); its drop zone opens it.
    const chooseRestoreFile = (file) => cy.get('#restoreFile').selectFile(file, { force: true });

    // Default admin credentials
    const adminCredentials = {
        username: 'admin',
        password: 'changeme'
    };

    // Helper function to login, handling forced password-change redirect on first login
    const loginAsAdmin = () => {
        // Test 02 resets password back to 'changeme' after testing forced change
        const password = adminCredentials.password;
        cy.visit('/login');
        cy.get('input[name=User]').type(adminCredentials.username);
        cy.get('input[name=Password]').type(password + '{enter}');
        cy.expectStaffSignedIn({ timeout: 15000 });
    };

    describe('Step 6: Create Backup', () => {
        beforeEach(() => {
            loginAsAdmin();
        });

        it('should navigate to backup page', () => {
            cy.visit('/admin/system/backup');
            
            // Should see backup page
            cy.contains('Create Backup').should('be.visible');
            cy.contains('Backup Best Practices').should('be.visible');
        });

        it('should create a database backup', () => {
            cy.visit('/admin/system/backup');
            
            // Database Only is compressed by default
            cy.get('#archiveType0').should('be.checked');
            
            // Click backup button
            cy.get('#doBackup').click();
            
            // Wait for backup to complete (status shows success)
            // Note: statusRunning may flash so fast we can't see it, so just wait for complete
            cy.get('#statusComplete', { timeout: 60000 }).should('be.visible');
            
            // Download button should appear
            cy.get('#downloadbutton', { timeout: 10000 }).should('be.visible').and('contain', '.sql.gz');
        });

        it('should verify backup file can be downloaded via API', () => {
            // Create backup via API
            cy.request({
                method: 'POST',
                url: '/admin/api/database/backup',
                body: { BackupType: 2 }, // 2 = SQL only
                timeout: 60000
            }).then((response) => {
                expect(response.status).to.equal(200);
                expect(response.body).to.have.property('BackupDownloadFileName');
                
                // Store backup filename for later restore
                const backupFile = response.body.BackupDownloadFileName.replace(/^.*[\\\/]/, ''); // Get filename
                cy.log('Backup created: ' + backupFile);
                
                // Verify download endpoint works
                cy.sessionCsrfToken().then((csrfToken) => cy.request({
                    method: 'POST',
                    url: '/admin/api/database/download/' + backupFile,
                    form: true,
                    body: { csrf_token: csrfToken },
                    encoding: 'binary',
                    timeout: 30000
                }).then((downloadResponse) => {
                    expect(downloadResponse.status).to.equal(200);
                    // SQL file should start with comment or SQL commands
                    expect(downloadResponse.body.length).to.be.greaterThan(1000);
                }));
            });
        });
    });

    describe('Step 7: Restore a backup', () => {
        let restoreFile;

        before(() => {
            loginAsAdmin();
            cy.request({
                method: 'POST',
                url: '/admin/api/database/backup',
                body: { BackupType: 0 },
                timeout: 60000
            }).then((response) => {
                const backupName = response.body.BackupDownloadFileName.replace(/^.*[\\\/]/, '');
                restoreFile = `${Cypress.config('downloadsFolder')}/${backupName}`;
                cy.sessionCsrfToken().then((csrfToken) => cy.request({
                    method: 'POST',
                    url: '/admin/api/database/download/' + backupName,
                    form: true,
                    body: { csrf_token: csrfToken },
                    encoding: 'binary',
                    timeout: 30000
                }).then((download) => cy.writeFile(restoreFile, download.body, 'binary')));
            });
            // /login answers 404 for a signed-in session; beforeEach logs in from a clean one
            cy.clearCookies();
        });

        beforeEach(() => {
            loginAsAdmin();
        });

        it('should navigate to restore page', () => {
            cy.visit('/admin/system/restore');
            
            // Should see restore page with warning
            cy.contains('Important Warning').should('be.visible');
            cy.contains('CAUTION').should('be.visible');
            cy.contains('Restore Database').should('be.visible');
        });

        it('should restore the backup file', () => {
            cy.visit('/admin/system/restore');

            chooseRestoreFile(restoreFile);

            // File info should show
            cy.get('#fileInfo').should('be.visible');
            cy.get('#fileName').should('contain', restoreFile.replace(/^.*\//, ''));
            
            // Click restore button
            cy.get('#submitRestore').click();
            
            // Should show progress
            cy.get('#statusRunning', { timeout: 10000 }).should('be.visible');
            
            // Wait for restore to complete - this redirects to login after success.
            // The success modal appears briefly then the page redirects via a
            // countdown. cy.url().should() with timeout auto-retries, so no
            // numeric wait is needed to cover the countdown.
            cy.get('#restoreSuccessModal', { timeout: 120000 }).should('be.visible');

            // Should eventually redirect to login page
            cy.location('pathname', { timeout: 30000 }).should('match', /\/session\/begin$/);
            cy.get('input[name=User]', { timeout: 30000 }).should('be.visible');
        });

        it('restores photos only when their extension is allowed', () => {
            cy.visit('/admin/system/restore');
            cy.task('backup:withPhotoFixtures', restoreFile).then((archivePath) => {
                chooseRestoreFile(archivePath);
            });
            cy.get('#submitRestore').click();
            cy.get('#restoreSuccessModal', { timeout: 120000 }).should('be.visible');

            cy.readFile('cypress/data/images/people/2.png', 'base64').then((photo) => {
                cy.readFile('src/Images/Person/cypress-restore-photo.PNG', 'base64').should('equal', photo);
            });
            cy.readFile('src/Images/Person/cypress-restore-photo.bin', null, { timeout: 1000 }).should('not.exist');
        });

        it('restores a MariaDB 11 dump, whose version comments leave empty statements', () => {
            const mariaDbDump = `${Cypress.config('downloadsFolder')}/mariadb-11-backup.sql`;
            cy.request({ method: 'POST', url: '/admin/api/database/backup', body: { BackupType: 2 }, timeout: 60000 }).then((response) => {
                const backupName = response.body.BackupDownloadFileName.replace(/^.*[\\/]/, '');
                cy.sessionCsrfToken().then((csrfToken) => cy.request({
                    method: 'POST',
                    url: `/admin/api/database/download/${backupName}`,
                    form: true,
                    body: { csrf_token: csrfToken },
                    encoding: 'binary',
                    timeout: 30000
                })).then((download) => {
                    const lines = download.body.split('\n');
                    lines.splice(lines.findLastIndex((line) => line.startsWith('-- Dump completed')), 0, '/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;');
                    lines.splice(lines.findIndex((line) => /^(DROP|CREATE) TABLE/.test(line)), 0, '/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;');
                    cy.writeFile(mariaDbDump, ['/*M!999999\\- enable the sandbox mode */ ', ...lines].join('\n'), 'binary');
                });
            });
            cy.visit('/admin/system/restore');
            chooseRestoreFile(mariaDbDump);
            cy.get('#submitRestore').click();
            cy.get('#restoreSuccessModal', { timeout: 120000 }).should('be.visible');
        });
    });

    describe('Step 8: Verify Restored Data', () => {
        beforeEach(() => {
            // After restore, we need to login again
            loginAsAdmin();
        });

        it('should have demo families after restore', () => {
            cy.request({
                method: 'GET',
                url: '/api/families/latest',
                timeout: 30000
            }).then((response) => {
                expect(response.status).to.equal(200);
                expect(response.body).to.have.property('families');
                
                // the restored demo data has multiple families
                const families = response.body.families;
                expect(families.length).to.be.greaterThan(5);
                cy.log(`Found ${families.length} families after restore`);
                
                // Check for known demo family names
                const familyNames = families.map(f => f.name || f.Name);
                cy.log('Family names: ' + familyNames.slice(0, 5).join(', '));
            });
        });

        it('should have demo people after restore', () => {
            cy.request({
                method: 'GET',
                url: '/api/persons/latest',
                timeout: 30000
            }).then((response) => {
                expect(response.status).to.equal(200);
                expect(response.body).to.have.property('people');
                
                const people = response.body.people;
                expect(people.length).to.be.at.least(10);
                cy.log(`Found ${people.length} people after restore`);
            });
        });

        it('should have groups after restore', () => {
            cy.request({
                method: 'GET',
                url: '/api/groups/',
                timeout: 30000
            }).then((response) => {
                expect(response.status).to.equal(200);
                
                // Groups API returns array directly
                const groups = response.body;
                expect(groups.length).to.be.greaterThan(0);
                cy.log(`Found ${groups.length} groups after restore`);
            });
        });

        it('should navigate to people page and see data', () => {
            cy.visit('/people/list');
            
            // Should see people listing
            cy.contains('People').should('be.visible');
            
            // Table should have data. DataTables populates via AJAX; the
            // length assertion auto-retries so no numeric wait is needed.
            cy.get('table', { timeout: 10000 }).should('exist');
            cy.get('table tbody tr', { timeout: 10000 }).should('have.length.at.least', 1);
        });
    });

    describe('Step 9: Verify Backup API Functionality', () => {
        beforeEach(() => {
            loginAsAdmin();
        });

        it('should create a backup and download it in the same session', () => {
            // Download is limited to files this session's backup job recorded.
            cy.request({
                method: 'POST',
                url: '/admin/api/database/backup',
                body: { BackupType: 2 },
                timeout: 60000
            }).then((response) => {
                expect(response.status).to.equal(200);
                expect(response.body).to.have.property('BackupDownloadFileName');

                const backupFilename = response.body.BackupDownloadFileName.replace(/^.*[\\\/]/, '');
                cy.sessionCsrfToken().then((csrfToken) => cy.request({
                    method: 'POST',
                    url: '/admin/api/database/download/' + backupFilename,
                    form: true,
                    body: { csrf_token: csrfToken },
                    encoding: 'binary',
                }).then((downloadResponse) => {
                    expect(downloadResponse.status).to.equal(200);
                    expect(downloadResponse.body.length).to.be.greaterThan(1000);
                }));
            });
        });

        it('should verify system still has data after backup operations', () => {
            // Verify we can access the system
            cy.visit('/admin/');
            cy.contains('Admin Dashboard').should('be.visible');
            
            // Verify data still exists
            cy.request({
                method: 'GET',
                url: '/api/persons/latest',
                timeout: 30000
            }).then((response) => {
                expect(response.status).to.equal(200);
                expect(response.body.people.length).to.be.greaterThan(5);
                cy.log('System verified working after backup operations');
            });
        });
    });
});
