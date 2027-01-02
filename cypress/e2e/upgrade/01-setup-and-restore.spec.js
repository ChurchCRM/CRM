/// <reference types="cypress" />

import { photoFiles, writeLegacyPhoto } from "../../support/photo-guid-migration";
import { storedGuid } from "../../support/photo-guid-fixtures";

/**
 * Upgrade Restore Test — historical snapshots → current
 *
 * Installs a fresh ChurchCRM via the setup wizard, then restores a
 * historical database backup and verifies the auto-upgrade completes
 * successfully.
 *
 * Environment variables:
 *   CYPRESS_UPGRADE_SQL_FILE              — path to the SQL file to restore (relative to project root)
 *   CYPRESS_UPGRADE_ADMIN_USER            — admin username in the restored database (default: Admin)
 *   CYPRESS_UPGRADE_ADMIN_PASS            — admin password in the restored database (default: changeme)
 *   CYPRESS_UPGRADE_FORCE_PASSWORD_CHANGE — set to "true" when the restored source forces a
 *                                           mandatory password change after the first post-migration login
 *   CYPRESS_UPGRADE_EXPECT_DB_WARNING     — set to "true" when the job's database is in the
 *                                           warning tier (MySQL 8.0–8.3, MariaDB 10.6–10.10):
 *                                           the setup completion screen must show the database
 *                                           security-risk warning. Otherwise it must stay hidden.
 *   CYPRESS_UPGRADE_EXPECT_DB_BLOCK       — set to "true" when the job's database is below the
 *                                           minimum (MySQL older than 8.0, MariaDB older than 10.6):
 *                                           install stops with a message that names the detected
 *                                           version and the minimum, and no schema change runs.
 *
 * Password hash formats supported after migration:
 *   - bcrypt ($2y$)   — current format (all new hashes)
 *   - SHA-256 salted  — ChurchCRM legacy (migrated on login, no forced change)
 *   - MD5             — ChurchInfo legacy (migrated on login, forces a password change)
 */

const firstUpgradeVersions = { '2.10.4': '3.0.0', '5.17.0': '6.0.0' };
const legacyMigrationData = 'cypress/fixtures/upgrade/fragments/legacy-migration-data.sql';

describe('Upgrade via Restore', () => {
    let dbConfig = {
        host: 'database-new-system',
        port: '3306',
        name: 'churchcrm',
        user: 'churchcrm',
        password: 'changeme'
    };

    // The wizard's Owner signs in with their email address.
    const ownerEmail = 'owner@testchurch.org';

    let upgradeSqlFile;
    let snapshotVersion;
    const usesLegacyMigrationData = () => snapshotVersion === '2.10.4';
    let upgradeAdminUser = 'Admin';
    let upgradeAdminPass = 'changeme';

    // Password the Owner chooses in the setup wizard.
    // Configured in upgrade.config.ts so it can be overridden without editing this file.
    let newAdminPassword = 'AdminP@ss1234!';

    // Whether the restored source forces a password change on the first post-migration
    // login (true for ChurchInfo 1.x MD5 accounts). Absent/false for ChurchCRM,
    // which migrates SHA-256 → bcrypt silently without requiring a change.
    let forcesPasswordChange = false;

    // Whether this job's database is in the warning tier, so the setup
    // completion screen must show the database security-risk warning (#12746).
    let expectDbWarning = false;

    // Whether this job's database is below the minimum, so install must stop
    // before Config.php or any schema change (#12917).
    let expectDbBlock = false;

    // Password configured for the post-forced-change login (ChurchInfo 1.x / MD5 path only).
    let postUpgradePassword = 'PostMigrateP@ss9012!';

    // Effective password for all Step 3 verification logins: the forced-change value when
    // the source requires it, otherwise the original restored password (silent migration).
    let verifyPassword = upgradeAdminPass;

    // Person 1 exists in every upgrade snapshot.
    let photosBeforeUpgrade;
    const legacyPhotos = () => [
        ['Person', 1, 'PnG'],
        ...(upgradeSqlFile && upgradeSqlFile.includes('churchcrm-6.0.0') ? [['Family', 1, 'JPG']] : []),
    ];

    before(() => {
        cy.rememberTestEnv([
            'db.host',
            'db.port',
            'db.name',
            'db.user',
            'db.password',
            'UPGRADE_SQL_FILE',
            'UPGRADE_ADMIN_USER',
            'UPGRADE_ADMIN_PASS',
            'admin.new.password',
            'UPGRADE_FORCE_PASSWORD_CHANGE',
            'UPGRADE_EXPECT_DB_WARNING',
            'UPGRADE_EXPECT_DB_BLOCK',
            'admin.post.upgrade.password',
        ]).then(() => {
            dbConfig = {
                host: Cypress.testEnv('db.host') || 'database-new-system',
                port: Cypress.testEnv('db.port') || '3306',
                name: Cypress.testEnv('db.name') || 'churchcrm',
                user: Cypress.testEnv('db.user') || 'churchcrm',
                password: Cypress.testEnv('db.password') || 'changeme'
            };
            upgradeSqlFile = Cypress.testEnv('UPGRADE_SQL_FILE');
            snapshotVersion = upgradeSqlFile?.match(/churchcrm-([\d.]+)\.sql$/)?.[1];
            upgradeAdminUser = Cypress.testEnv('UPGRADE_ADMIN_USER') || 'Admin';
            upgradeAdminPass = Cypress.testEnv('UPGRADE_ADMIN_PASS') || 'changeme';
            newAdminPassword = Cypress.testEnv('admin.new.password') || 'AdminP@ss1234!';
            forcesPasswordChange = String(Cypress.testEnv('UPGRADE_FORCE_PASSWORD_CHANGE')).toLowerCase() === 'true';
            expectDbWarning = String(Cypress.testEnv('UPGRADE_EXPECT_DB_WARNING')).toLowerCase() === 'true';
            expectDbBlock = String(Cypress.testEnv('UPGRADE_EXPECT_DB_BLOCK')).toLowerCase() === 'true';
            postUpgradePassword = Cypress.testEnv('admin.post.upgrade.password') || 'PostMigrateP@ss9012!';
            verifyPassword = forcesPasswordChange ? postUpgradePassword : upgradeAdminPass;
        });
    });

    const fillOwnerFields = () => {
        cy.get('#OWNER_FIRST_NAME').clear().type('Church');
        cy.get('#OWNER_LAST_NAME').clear().type('Admin');
        cy.get('#OWNER_EMAIL').clear().type(ownerEmail);
        cy.get('#OWNER_PASSWORD').clear().type(newAdminPassword, { log: false });
        cy.get('#OWNER_PASSWORD_CONFIRM').clear().type(newAdminPassword, { log: false });
    };

    describe('Database below the minimum', () => {
        before(function () {
            if (!expectDbBlock) {
                this.skip();
            }
        });

        it('stops the install before any schema change', () => {
            cy.intercept('POST', /\/setup\/?$/).as('setupPost');
            cy.visit('/setup/', { headers: { 'Accept-Language': 'en-US,en;q=0.9' } });
            cy.get('#LOCALE').should('have.value', 'en_US');
            cy.get('#status-banner', { timeout: 30000 }).should('not.have.class', 'status-checking');
            cy.get('#DB_SERVER_NAME').clear().type(dbConfig.host);
            cy.get('#DB_SERVER_PORT').clear().type(dbConfig.port);
            cy.get('#DB_NAME').clear().type(dbConfig.name);
            cy.get('#DB_USER').clear().type(dbConfig.user);
            cy.get('#DB_PASSWORD').clear().type(dbConfig.password);

            fillOwnerFields();

            cy.get('#submit-setup').click();
            cy.wait('@setupPost').its('response.body').should((body) => {
                expect(body.correct).to.eq(false);
                expect(body.reason).to.eq('database_below_minimum');
                expect(body.message).to.include('Your database is older than ChurchCRM can install or upgrade. Move it to MySQL 8.0 or newer, or MariaDB 10.6 or newer, first.');
                expect(body.message).to.include('MySQL 8.0');
                expect(body.message).to.include('MariaDB 10.6');
                expect(body.message).to.include('unchanged');
                expect(body.message).to.include('Ask your host for MySQL 8.4+ or MariaDB 10.11+');
            });

            cy.get('#db-connection-result').should('be.visible').and('contain.text', 'unchanged');
            cy.get('#db-connection-help a').should('be.visible').and('have.attr', 'href').and('include', 'database-setup-troubleshooting');
            cy.get('#setupModal').should('not.be.visible');
            cy.get('#setup-success').should('not.be.visible');
            cy.get('#php-extensions').should('contain.text', 'MySQL 8.0').and('contain.text', 'MariaDB 10.6');

            cy.visit('/setup/');
            cy.contains('h1', 'Install ChurchCRM').should('be.visible');
            cy.request({ url: '/', followRedirect: false }).then((response) => {
                expect(response.status).to.be.oneOf([301, 302]);
                expect(response.headers.location).to.match(/\/setup\/?$/);
            });
        });
    });

    describe('Step 1: Fresh Install via Setup Wizard', () => {
        before(function () {
            if (expectDbBlock) {
                this.skip();
            }
        });

        it('installs with the default US English locale', () => {
            cy.intercept('POST', /\/setup\/?$/).as('setupPost');
            cy.visit('/setup/', { headers: { 'Accept-Language': 'en-US,en;q=0.9' } });
            cy.get('#LOCALE').should('have.value', 'en_US');

            cy.get('#status-banner', { timeout: 30000 }).should('not.have.class', 'status-checking');
            cy.get('#DB_SERVER_NAME').clear().type(dbConfig.host);
            cy.get('#DB_SERVER_PORT').clear().type(dbConfig.port);
            cy.get('#DB_NAME').clear().type(dbConfig.name);
            cy.get('#DB_USER').clear().type(dbConfig.user);
            cy.get('#DB_PASSWORD').clear().type(dbConfig.password);

            fillOwnerFields();

            cy.get('#submit-setup').click();
            cy.wait('@setupPost').its('response.body.correct').should('eq', true);

            cy.get('#setupModal', { timeout: 60000 }).should('be.visible');
            cy.get('#setup-success', { timeout: 120000 }).should('be.visible');
            cy.contains('#setup-success h3', 'Settings saved').should('be.visible');
            cy.get('#continue-to-login').should('contain.text', 'Finish setup');

            // Database tier assertion (#12746): a below-floor database must surface the
            // security-risk warning on the completion screen; a supported one must not.
            if (expectDbWarning) {
                cy.get('#db-version-warning', { timeout: 30000 }).should('be.visible');
                cy.get('#db-version-message').should('contain.text', 'security risk');
            } else {
                cy.get('#db-version-warning').should('not.be.visible');
            }

            // Continue to login
            cy.get('#setup-footer', { timeout: 10000 }).should('be.visible');
            cy.get('#continue-to-login').should('be.visible').click();
            cy.location('pathname', { timeout: 10000 }).should('match', /\/session\/begin$/);
            cy.get('input[name=User]', { timeout: 10000 }).should('be.visible');
            cy.get('.login-form-title h1').should('contain.text', 'Sign in');
        });

        describe('Unfinished database setup', () => {
            let version;

            const restoreVersion = () => {
                if (version) {
                    cy.dbQuery('UPDATE version_ver SET ver_version = ? WHERE ver_ID = ?', [version.ver_version, version.ver_ID])
                        .then(({ error }) => {
                            expect(error).to.be.null;
                            version = null;
                        });
                }
            };

            afterEach(restoreVersion);

            it('refreshes the sign-in page until the installation has a version', () => {
                cy.dbQuery('SELECT ver_ID, ver_version FROM version_ver ORDER BY ver_ID DESC LIMIT 1').then(({ rows, error }) => {
                    expect(error).to.be.null;
                    version = rows[0];
                    cy.dbQuery("UPDATE version_ver SET ver_version = '' WHERE ver_ID = ?", [version.ver_ID])
                        .its('error').should('be.null');
                });

                cy.visit('/session/begin', { failOnStatusCode: false });
                cy.contains('h1', 'Installation in progress').should('be.visible');
                cy.get('#getting-ready').should('contain.text', 'This page will continue on its own.');
                cy.get('#refresh-page').should('have.class', 'btn-primary').click();
                cy.get('meta[http-equiv="refresh"]').should('have.attr', 'content', '5');
                cy.get('#getting-ready').should('not.contain.text', 'Still waiting?');

                // Move the start of the wait back instead of waiting a real minute.
                cy.getCookie('churchcrm_install_wait').then((cookie) => {
                    cy.setCookie(cookie.name, String(Number(cookie.value) - 61), { path: cookie.path });
                });
                cy.reload();
                cy.get('#getting-ready')
                    .should('contain.text', 'Still waiting?')
                    .and('contain.text', 'database permissions');
                cy.get('meta[http-equiv="refresh"]').should('have.attr', 'content', '5');
                cy.then(restoreVersion);
                cy.get('input[name=User]', { timeout: 15000 }).should('be.visible');
            });
        });

        it('signs in as the Owner from the wizard', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerEmail);
            cy.get('input[name=Password]').type(newAdminPassword + '{enter}', { log: false });

            cy.location('pathname', { timeout: 15000 }).should('match', /\/admin\/setup$/);
            cy.request('/admin/api/system/config/sSetupLocale').its('body.value').should('eq', 'en_US');
        });

        it('should fill church info to complete first-run setup', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerEmail);
            cy.get('input[name=Password]').type(newAdminPassword + '{enter}');
            cy.location('pathname', { timeout: 15000 }).should('match', /\/admin\/setup$/);
            cy.get('#startChurchSetup').click();

            cy.get('#sChurchCountry', { timeout: 10000 }).siblings('.ts-wrapper').should('exist');
            cy.get('#sChurchName').clear().type('Upgrade Test Church');
            cy.get('#sChurchPhone').clear().type('(555) 000-0000');
            cy.get('#sChurchEmail').clear().type('test@upgrade.org');
            cy.get('#sChurchAddress').clear().type('1 Test Street');
            cy.get('#sChurchCity').clear().type('Springfield');
            cy.get('#sChurchState', { timeout: 10000 }).siblings('.ts-wrapper').should('exist');
            cy.tomSelectByValue('#sChurchState', 'IL');
            cy.get('#sChurchZip').clear().type('62701');

            // Wait for the form submit button to be interactive before submitting
            cy.get('#church-info-form button[type=submit], #church-info-form input[type=submit]').should('not.be.disabled');
            cy.get('#church-info-form').submit();
            // Save geocodes before the redirect. CI often gets no hit, which
            // still saves the church and shows the manual-coordinates warning.
            cy.contains(
                /Church information saved successfully|could not be auto-located/,
                { timeout: 45000 },
            ).should('be.visible');
        });

        it('should verify fresh install is working', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerEmail);
            cy.get('input[name=Password]').type(newAdminPassword + '{enter}');
            cy.expectStaffSignedIn({ timeout: 15000 });
            cy.get('.page, .page-wrapper, .navbar').should('exist');
        });
    });

    describe('Step 2: Restore Old Database', () => {
        before(function () {
            if (expectDbBlock) {
                this.skip();
            }
        });

        it('should have a SQL file configured for restore', () => {
            expect(upgradeSqlFile, 'CYPRESS_UPGRADE_SQL_FILE must be set').to.be.a('string').and.not.be.empty;
            cy.log('Will restore: ' + upgradeSqlFile);
        });

        it('should navigate to restore page', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerEmail);
            cy.get('input[name=Password]').type(newAdminPassword + '{enter}');
            cy.expectStaffSignedIn({ timeout: 15000 });

            cy.visit('/admin/system/restore');
            cy.contains('Restore Database').should('be.visible');
        });

        it('should restore the old SQL file and auto-upgrade', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerEmail);
            cy.get('input[name=Password]').type(newAdminPassword + '{enter}');
            cy.expectStaffSignedIn({ timeout: 15000 });

            cy.visit('/admin/system/restore');

            // Photos stored under legacy {id}.ext names, as installs before #10195 kept them.
            // The SQL restore leaves Images alone, and the upgrade renames nothing either:
            // a photo moves to its record's GUID name only when it is first shown or changed.
            legacyPhotos().forEach(([type, id, extension]) => writeLegacyPhoto(type, id, extension));
            photoFiles().then((files) => {
                photosBeforeUpgrade = files;
            });

            cy.then(() => {
                if (!usesLegacyMigrationData()) {
                    return upgradeSqlFile;
                }
                return cy.readFile(upgradeSqlFile, null).then((snapshot) =>
                    cy.readFile(legacyMigrationData, null).then((migrationData) => {
                        const footer = snapshot.lastIndexOf('\n-- Dump completed');
                        expect(footer, 'mysqldump footer').to.be.greaterThan(0);
                        return {
                            contents: Cypress.Buffer.concat([snapshot.subarray(0, footer), migrationData, snapshot.subarray(footer)]),
                            fileName: 'churchcrm-2.10.4.sql',
                        };
                    }),
                );
            }).then((file) => {
                cy.get('#restoreFile').selectFile(file, { force: true });
            });
            cy.get('#fileInfo').should('be.visible');

            // Click restore
            cy.get('#submitRestore').click();

            // Wait for restore to process (includes auto-upgrade of all migrations)
            cy.get('#statusRunning', { timeout: 10000 }).should('be.visible');

            // Success modal — may take a while for ChurchInfo (30+ migrations)
            cy.get('#restoreSuccessModal', { timeout: 180000 }).should('be.visible');

            // Wait for page to redirect to login after restore completes.
            // Restore ends the session and lands on the sign-in chooser at
            // /session/ (#11844): a restored database that offers more than
            // one door (the ChurchCRM 6.0.0 database has member sign-in on)
            // stays on the chooser, while a single-door install (ChurchInfo
            // 1.3.1) redirects straight through to staff sign-in.
            cy.location('pathname', { timeout: 30000 }).should('match', /\/session(\/begin)?\/?$/);
            cy.get('body').then(($body) => {
                if ($body.find('#sessionDoorStaff').length > 0) {
                    cy.get('#sessionDoorStaff').click();
                    cy.location('pathname', { timeout: 30000 }).should('match', /\/session\/begin$/);
                }
            });
            cy.get('input[name=User]', { timeout: 30000 }).should('be.visible');
        });

        it('records the migration chain through the current release in version_ver', () => {
            cy.readFile('package.json').its('version').then((currentVersion) => {
                cy.dbQuery('SELECT ver_version FROM version_ver ORDER BY ver_ID').then(({ rows, error }) => {
                    expect(error, error?.message).to.equal(null);
                    const versions = rows.map((row) => row.ver_version);
                    expect(versions.at(-1), 'latest database version').to.equal(currentVersion);

                    const firstUpgradeVersion = firstUpgradeVersions[snapshotVersion];
                    if (firstUpgradeVersion) {
                        const start = versions.indexOf(snapshotVersion);
                        expect(start, 'snapshot version in migration history').to.be.at.least(0);
                        expect(versions[start + 1], 'first migration from the snapshot').to.equal(firstUpgradeVersion);
                    }
                });
            });
        });
    });

    // Step 2.5 only runs for sources that force a password change after migration
    // (ChurchInfo 1.x / MD5). For ChurchCRM 6.x (SHA-256 silent migration) it is skipped.
    // The flag is assigned in before(), so the suite must skip at runtime.
    // Checked right after the upgrade, before any signed-in page loads a photo (showing a
    // photo is what heals it), so only the upgrade itself could have moved these files.
    describe('Step 2.1: Photo file names after the upgrade (lazy heal)', () => {
        before(function () {
            if (expectDbBlock) {
                this.skip();
            }
        });

        it('renames nothing: legacy photos keep their names and records keep empty GUIDs', () => {
            legacyPhotos().forEach(([type, id, extension]) => {
                const file = `${type}/${id}.${extension}`;
                photoFiles().then((files) => {
                    expect(files, file).to.have.property(file);
                    expect(files[file], file).to.equal(photosBeforeUpgrade[file]);
                });
                // The 7.9.0 upgrade added the GUID columns but backfilled none of them.
                storedGuid(type, id).should('eq', null);
            });
        });

        it('keeps the legacy file blocked from direct access (photos serve only through the API)', () => {
            legacyPhotos().forEach(([type, id, extension]) => {
                // Images/{Person,Family}/.htaccess denies direct requests (GHSA-r286-h493-ppwj).
                cy.request({ url: `/Images/${type}/${id}.${extension}`, failOnStatusCode: false }).its('status').should('not.eq', 200);
            });
        });
    });

    describe('Step 2.5: Complete Forced Password Change (MD5 Migration)', () => {
        before(function () {
            if (expectDbBlock || !forcesPasswordChange) {
                this.skip();
            }
        });

        // The restored legacy account authenticates via the MD5 fallback in
        // User::isPasswordValid(), which forces a password change on that first
        // login (the weak, potentially-compromised MD5 plaintext must not remain
        // in use just because the stored hash got upgraded to bcrypt). This is the
        // one and only login that uses the original restored credentials — every
        // later login in this spec uses postUpgradePassword.
        it('should force a password change after the MD5-migrated login', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(upgradeAdminUser);
            cy.get('input[name=Password]').type(upgradeAdminPass + '{enter}');
            cy.url({ timeout: 30000 }).should('include', '/account/password');

            cy.get('#OldPassword').type(upgradeAdminPass);
            cy.get('#NewPassword1').type(postUpgradePassword);
            cy.get('#NewPassword2').type(postUpgradePassword);
            cy.get('button[type=submit]').click();

            cy.url({ timeout: 15000 }).should('not.include', '/account/password');
        });
    });

    describe('Step 3: Verify Upgraded System', () => {
        before(function () {
            if (expectDbBlock) {
                this.skip();
            }
        });

        // Establish (and cache) a login session with the upgraded admin credentials.
        // Uses the post-forced-change password for MD5-migration sources, or the original
        // restored password for sources with silent migration (e.g. ChurchCRM 6.0.0).
        // cy.setupLoginSession() validates the session cookie so stale caches are detected.
        beforeEach(() => {
            cy.setupLoginSession('upgraded-admin', upgradeAdminUser, verifyPassword);
        });

        it('should show the login page after upgrade', () => {
            cy.clearCookies();
            cy.clearLocalStorage();
            cy.visit('/login');
            cy.get('input[name=User]', { timeout: 15000 }).should('be.visible');
            cy.get('input[name=Password]').should('be.visible');
        });

        it('should login with the upgraded admin credentials', () => {
            cy.clearCookies();
            cy.clearLocalStorage();
            cy.visit('/login');
            cy.get('input[name=User]').type(upgradeAdminUser);
            cy.get('input[name=Password]').type(verifyPassword + '{enter}');
            // After a successful upgrade, admin credentials must work (post-change for MD5,
            // original restored password for SHA-256 silent migration).
            cy.expectStaffSignedIn({ timeout: 30000 });
        });

        it('should report the installed version to a signed-in admin', () => {
            // The admin debug page prints the installed version; signed-out visitors never see it.
            cy.request({ url: '/admin/system/debug' }).then((response) => {
                expect(response.status).to.equal(200);
                expect(response.body).to.match(/<td>\d+\.\d+\.\d+/);
            });
        });

        it('should serve the API after upgrade', () => {
            // A 200 JSON response from the API confirms the app is upgraded and serving.
            cy.request({
                method: 'GET',
                url: '/api/persons/latest',
                timeout: 30000,
            }).then((response) => {
                expect(response.status).to.equal(200);
                expect(response.body).to.be.an('object');
            });
        });

        it('should access the admin dashboard', () => {
            cy.visit('/admin/');
            cy.contains('Admin Dashboard', { timeout: 15000 }).should('be.visible');
        });

        // churchinfo-1.3.1.sql has one login. churchcrm-2.10.4.sql has four, and the upgrade turns the
        // three self-service ones into members, so both end with the administrator alone.
        it('makes the only login the Owner and moves the church to roles only', function () {
            if (snapshotVersion && snapshotVersion !== '2.10.4') {
                this.skip();
            }
            cy.request('/admin/api/system/config/sAuthorizationMode').its('body.value').should('eq', 'roles-only');
            cy.visit('/admin/system/access');
            cy.get('[data-cy="legacy-card"]').should('contain', 'Only roles grant access.');
            cy.get('[data-cy="move-to-roles"]').should('not.exist');
            cy.get('[data-cy="owner-card"]').should('contain', 'Change the Owner');
        });

        it('should have a working people API', () => {
            cy.request({
                method: 'GET',
                url: '/api/persons/latest',
                timeout: 30000
            }).then((response) => {
                expect(response.status).to.equal(200);
                expect(response.body).to.have.property('people');
                cy.log(`Found ${response.body.people.length} people after upgrade`);
            });
        });

        it('repairs ChurchInfo zero dates and opens the People pages', function () {
            if (!upgradeSqlFile.includes('churchinfo-1.3.1')) {
                this.skip();
            }

            cy.request('/api/events/1').its('body').should('include', {
                Title: 'Legacy service with zero dates',
                Start: null,
                End: null,
            });
            cy.request('/api/events/2').its('body.Title').should('eq', 'Legacy service with valid dates');

            cy.visit('/event/dashboard?year=2007');
            cy.get('#undated-events a[href$="/event/view/1"]').should('contain.text', 'Legacy service with zero dates');
            cy.get('#undated-events .event-action-menu-placeholder[data-event-id="1"]').should('exist');
            cy.get('#year option').should('have.length.greaterThan', 0).each(($option) => {
                expect($option.val()).to.not.equal('');
            });

            cy.visit('/people/dashboard');
            cy.title().should('include', 'Welcome to');
            cy.visit('/people/list');
            cy.get('#members').should('be.visible');
            cy.visit('/people/map');
            cy.title().should('include', 'Congregation Map');
        });

        it('should have a working families API', () => {
            cy.request({
                method: 'GET',
                url: '/api/families/latest',
                timeout: 30000
            }).then((response) => {
                expect(response.status).to.equal(200);
                expect(response.body).to.have.property('families');
                cy.log(`Found ${response.body.families.length} families after upgrade`);
            });
        });

        it('preserves the snapshot person, family, and church settings', function () {
            if (!firstUpgradeVersions[snapshotVersion]) {
                this.skip();
            }

            cy.request('/api/person/2').its('body').should('include', {
                FirstName: 'Mathew',
                LastName: 'Campbell',
                FamId: 1,
            });
            cy.request('/api/family/1').its('body').should('include', {
                Name: 'Campbell',
                Address1: '3259 Daisy Dr',
            });
            cy.request('/admin/api/system/config/sChurchName').its('body.value').should('eq', 'Main St. Cathedral');
            cy.request('/admin/api/system/config/sDefaultCity').its('body.value').should('eq', 'Kansas City');
        });

        it('should give a payment that shared a pledge GroupKey its own key (#10725)', function () {
            if (!usesLegacyMigrationData() && snapshotVersion !== '6.0.0') {
                this.skip();
            }
            const pledgeKey = 'cash|0|9|1|2019-09-19';
            cy.request(`/api/payments/pledges/${encodeURIComponent(pledgeKey)}`).then(({ body }) => {
                expect(body.pledgeOrPayment).to.equal('Pledge');
                expect(body.funds.map((fund) => fund.id)).to.deep.equal([20, 21]);
            });
            cy.request(`/api/payments/pledges/${encodeURIComponent(`${pledgeKey}|35`)}`).then(({ body }) => {
                expect(body.pledgeOrPayment).to.equal('Payment');
                expect(body.depositId).to.equal(5);
                expect(body.total).to.be.closeTo(25, 0.01);
                expect(body.funds.map((fund) => fund.id)).to.deep.equal([35]);
            });
        });

        it('should turn the Volunteer Opportunities into positions and qualifications (#10606)', function () {
            if (!usesLegacyMigrationData() && snapshotVersion !== '6.0.0') {
                this.skip();
            }
            cy.request('/api/ministries/ministries').then(({ body }) => {
                const ministry = body.ministries.find((row) => row.name === 'Volunteer Opportunities');
                expect(ministry, 'the ministry the opportunities became').to.exist;
                cy.request(`/api/ministries/ministries/${ministry.id}/positions`).then(({ body: { positions } }) => {
                    const byName = Object.fromEntries(positions.map((position) => [position.name, position]));
                    expect(Object.keys(byName)).to.have.members(['Greeter', 'Nursery', 'Opportunity #3']);
                    expect(byName.Greeter).to.include({ description: 'Welcome people at the door', active: true, selfAssignable: false });
                    expect(byName.Nursery.active).to.equal(false);
                    cy.request(`/api/ministries/positions/${byName.Greeter.id}/qualifications`)
                        .its('body.qualifications')
                        .then((rows) => expect(rows.map((row) => Number(row.personId)).sort()).to.deep.equal([2, 6]));
                    cy.request(`/api/ministries/positions/${byName.Nursery.id}/qualifications`)
                        .its('body.qualifications')
                        .then((rows) => expect(rows.map((row) => Number(row.personId))).to.deep.equal([7]));
                });
            });
        });

        it('converts custom group properties to utf8mb4 and preserves the value', function () {
            if (!usesLegacyMigrationData()) {
                this.skip();
            }
            cy.dbQuery(`
                SELECT c1 AS location, COLLATION(c1) AS columnCollation, TABLE_COLLATION AS tableCollation
                FROM groupprop_9
                JOIN information_schema.TABLES
                  ON TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'groupprop_9'
                WHERE per_ID = 2
            `).then(({ rows, error }) => {
                expect(error).to.be.null;
                expect(rows).to.deep.equal([{
                    location: 'Café',
                    columnCollation: 'utf8mb4_unicode_ci',
                    tableCollation: 'utf8mb4_unicode_ci',
                }]);
            });
        });

        it('should still show the photos, each healing on its first view (lazy heal)', () => {
            legacyPhotos().forEach(([type, id, extension]) => {
                const api = type === 'Person' ? 'person' : 'family';
                const legacyFile = `${type}/${id}.${extension}`;
                cy.request(`/api/${api}/${id}/photo`).its('headers.content-type').should('match', /^image\//);
                cy.visit(type === 'Person' ? `/people/view/${id}` : `/people/family/${id}`);
                cy.get('#view-larger-image-btn').should('exist');
                // Being shown was the record's first touch: it has a GUID now, and the
                // photo was copied to the GUID name, and the legacy file stays untouched.
                storedGuid(type, id).then((guid) => {
                    expect(guid, `${type} ${id} GUID after its first view`).to.be.a('string');
                    photoFiles().then((files) => {
                        expect(files[legacyFile], legacyFile).to.equal(photosBeforeUpgrade[legacyFile]);
                        const healed = Object.keys(files).filter((file) => file.startsWith(`${type}/${guid}.`));
                        expect(healed, `${type} ${id} photo under its GUID name`).to.have.length(1);
                        expect(files[healed[0]]).to.equal(photosBeforeUpgrade[legacyFile]);
                    });
                });
            });
        });

        it('should leave no Volunteer Opportunities page or rollout setting (#10606)', () => {
            cy.request({ url: '/VolunteerOpportunityEditor.php', failOnStatusCode: false }).its('status').should('equal', 404);
            cy.request({ url: '/admin/api/system/config/sVolunteerVersion', failOnStatusCode: false }).its('status').should('equal', 404);
        });
    });
});
