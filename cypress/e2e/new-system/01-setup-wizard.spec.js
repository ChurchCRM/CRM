/// <reference types="cypress" />

import { ACCOUNT_VIEWPORTS } from "../../support/account-layout";
import { IMAGES_ROOT, photoFiles, writeLegacyPhoto } from "../../support/photo-guid-migration";

function captureSetupLayout(page, selector) {
    cy.document().then((document) => {
        const root = document.documentElement;
        const originalTheme = root.getAttribute('data-bs-theme');

        for (const theme of ['light', 'dark']) {
            for (const { width, height } of ACCOUNT_VIEWPORTS) {
                cy.viewport(width, height);
                cy.then(() => root.setAttribute('data-bs-theme', theme));
                cy.get(selector).should('be.visible');
                cy.document().should(({ documentElement }) => {
                    expect(documentElement.scrollWidth, 'no horizontal page scroll')
                        .to.be.at.most(documentElement.clientWidth + 1);
                });
                cy.screenshot(`account-layout/${page}-${width}-${theme}`, { capture: 'fullPage', overwrite: true });
            }
        }

        cy.then(() => {
            if (originalTheme === null) {
                root.removeAttribute('data-bs-theme');
            } else {
                root.setAttribute('data-bs-theme', originalTheme);
            }
        });
        cy.viewport(Cypress.config('viewportWidth'), Cypress.config('viewportHeight'));
    });
}

/**
 * Setup Wizard Tests (Step 1-2)
 * 
 * Tests run against a fresh ChurchCRM installation with:
 * - No Config.php file (setup wizard is triggered)
 * - Empty database (no demo data)
 * 
 * Steps covered:
 * 1. System Check - Prerequisites 
 * 2. Configure - Database configuration (with optional advanced URL settings)
 */

describe('01 - Setup Wizard', () => {
    beforeEach(() => {
        // A browser in another language keeps the one chosen in the wizard.
        cy.intercept('POST', '**/session/begin', (request) => {
            request.headers['accept-language'] = 'en-US,en;q=0.9';
        });
    });

    // Database configuration from environment
    let dbConfig = {
        host: 'database-new-system',
        port: '3306',
        name: 'churchcrm',
        user: 'churchcrm',
        password: 'changeme'
    };

    // The Owner the wizard creates on a fresh install. There is no default
    // account any more: this person, with this password, is the only sign-in,
    // and every later spec in this suite signs in as them.
    const ownerCredentials = {
        firstName: 'Test',
        lastName: 'Owner',
        email: 'owner@testchurch.org',
        password: 'OwnerP@ss1234!'
    };

    before(() => {
        cy.rememberTestEnv(['db.host', 'db.port', 'db.name', 'db.user', 'db.password']).then(() => {
            dbConfig = {
                host: Cypress.testEnv('db.host') || 'database-new-system',
                port: Cypress.testEnv('db.port') || '3306',
                name: Cypress.testEnv('db.name') || 'churchcrm',
                user: Cypress.testEnv('db.user') || 'churchcrm',
                password: Cypress.testEnv('db.password') || 'changeme'
            };
        });
    });

    describe('Fresh Installation', () => {
        // Throwaway accounts for the real-server-response cases below: one with rights on
        // every schema (a missing database answers 1049) and a locked one (an error the wizard
        // has no message for). Created before this suite's tests and dropped when it finishes.
        let accounts;

        before(() => {
            cy.task('setupDb:createAccounts').then((created) => {
                accounts = created;
            });
        });

        after(() => {
            cy.task('setupDb:dropAccounts');
        });
        it('should display the setup wizard on first visit', () => {
            cy.visit('/');
            cy.url().should('include', '/setup');

            cy.get('.setup-logo').should('be.visible');
            cy.contains('h1', 'Install ChurchCRM').should('be.visible');
            cy.contains('#step-prerequisites', 'Server').should('be.visible');
            cy.contains('#step-website', 'Web address').should('be.visible');
            cy.contains('#step-database', 'Connect your database').should('be.visible');
        });

        it('shows the server check result on the same page as the database form', () => {
            cy.visit('/setup');
            cy.get('#status-banner', { timeout: 30000 }).should('not.have.class', 'status-checking');
            cy.get('#DB_NAME').should('be.visible');
        });

        it('keeps Install disabled through the last server check, including after editing the form', () => {
            let finishCheck;
            let releaseCheckStarted = false;
            cy.intercept('GET', '**/setup/SystemIntegrityCheck*', (request) => {
                releaseCheckStarted = true;
                return new Cypress.Promise((resolve) => {
                    finishCheck = () => {
                        request.reply({ status: 'success', files: [] });
                        resolve();
                    };
                });
            });
            cy.intercept('POST', /\/setup\/?$/, { valid: true, correct: true }).as('setupPost');

            cy.visit('/setup?locale=en_US');
            cy.get('#status-banner').should('have.class', 'status-checking');
            cy.get('#submit-setup').should('be.disabled');
            cy.get('#DB_NAME').clear().type('churchcrm{enter}');
            cy.get('#submit-setup').should('be.disabled');
            cy.wrap(null).should(() => expect(releaseCheckStarted).to.eq(true));
            cy.get('@setupPost.all').should('have.length', 0);
            cy.then(() => finishCheck());
            cy.get('#submit-setup').should('be.enabled');
        });

        it('shows how to fix missing support for the selected language', () => {
            cy.intercept('GET', '**/setup/SystemLocaleCheck*', {
                systemLocaleDetected: true,
                supportedLocales: [{ locale: 'en_US', systemAvailable: false }, { locale: 'de_DE', systemAvailable: true }],
            });
            cy.intercept('GET', '**/setup/SystemIntegrityCheck*', { status: 'success', files: [] });
            cy.intercept('POST', /\/setup\/?$/, { valid: true, correct: true }).as('setupPost');

            cy.visit('/setup?locale=en_US');
            cy.get('#status-banner').should('have.class', 'status-error');
            cy.get('#locale-checks tr').should('be.visible').and('contain.text', 'English');
            cy.get('#locale-checks .text-danger').should('contain.text', 'Ask your web host to install it, or choose another language.');
            fillSetupForm();
            cy.get('#submit-setup').click();
            cy.get('.setup-check-confirmation').should('be.visible').within(() => {
                cy.contains('li', 'English').should('be.visible');
                cy.contains('button', 'Cancel').click();
            });
            cy.get('.setup-check-confirmation').should('not.exist');
            cy.get('@setupPost.all').should('have.length', 0);
        });

        it('explains when the server language check cannot run', () => {
            cy.intercept('GET', '**/setup/SystemLocaleCheck*', { statusCode: 500 });
            cy.intercept('GET', '**/setup/SystemIntegrityCheck*', { status: 'success', files: [] });

            cy.visit('/setup?locale=en_US');
            cy.get('#status-banner').should('have.class', 'status-error');
            cy.get('#locale-checks .text-danger').should('be.visible').and('contain.text', 'Ask your web host to check the server error log.');
        });

        it('shows a low PHP memory warning and lets the installer continue', () => {
            const memoryCheck = 'PHP memory limit (memory_limit)';
            const warning = /PHP memory_limit is \S+\. Set it to at least 256 MB, or ask your web host to change it\./;
            cy.intercept('GET', '**/setup/SystemPrerequisiteCheck*', (request) => {
                request.continue((response) => {
                    const prerequisite = response.body.find((check) => check.Name === memoryCheck);
                    expect(prerequisite).to.include({ Satisfied: true, Soft: true });
                    expect(prerequisite.WarningMessage).to.match(warning);
                    prerequisite.Satisfied = false;
                    response.send({ body: response.body });
                });
            }).as('serverCheck');
            cy.intercept('GET', '**/setup/SystemIntegrityCheck*', { status: 'success', files: [] });

            cy.visit('/setup');
            cy.wait('@serverCheck');
            cy.get('#status-banner').should('have.class', 'status-warning').and('contain', 'Ready');
            cy.get('[data-bs-target="#server-details"]').click();
            cy.contains('#php-extensions tr', memoryCheck).within(() => {
                cy.contains('Warning').should('be.visible');
                cy.contains(warning).should('be.visible');
            });
            cy.get('#submit-setup').should('be.enabled');
        });

        it('explains missing and changed release files and asks before installing', () => {
            const missing = 'Include/Config.php.example';
            const changed = 'index.php';
            cy.intercept('POST', /\/setup\/?$/, { valid: true, correct: true }).as('setupPost');
            cy.intercept('GET', '**/setup/SystemIntegrityCheck*', {
                status: 'failure',
                files: [missing, changed],
                missingFiles: [missing],
                changedFiles: [changed],
            }).as('releaseCheck');

            cy.visit('/setup');
            cy.wait('@releaseCheck');
            cy.get('#status-banner').should('have.class', 'status-warning');
            cy.get('[data-bs-target="#server-details"]').click();
            cy.get('[data-bs-target="#integrity-collapse"]').click();
            cy.get('#integrity-collapse').within(() => {
                cy.contains('These files were not uploaded').next('ul').should('be.visible').and('have.text', missing);
                cy.contains('These files do not match the release').next('ul').should('be.visible').and('have.text', changed);
            });
            cy.get('@setupPost.all').should('have.length', 0);
            fillSetupForm();
            cy.get('#submit-setup').click();
            cy.get('.setup-check-confirmation').should('be.visible').and('contain.text', 'Release check');
            cy.get('@setupPost.all').should('have.length', 0);
            cy.get('.setup-check-confirmation .bootbox-accept').click();
            cy.wait('@setupPost').its('request.body.FAILED_SYSTEM_CHECKS').should('deep.equal', ['release-check']);
        });

        it('should show advanced settings collapsed by default on configure step', () => {
            cy.visit('/setup');
            cy.get('#advanced-settings-collapse').should('not.have.class', 'show');
            cy.get('[data-bs-target="#advanced-settings-collapse"]').click();
            cy.get('#advanced-settings-collapse').should('have.class', 'show');
            cy.get('#URL').should('be.visible');
            cy.get('#ROOT_PATH').should('be.visible');
        });

        it('pre-fills the site address from the address used to open the wizard', () => {
            cy.visit('/setup');
            cy.location().then((location) => {
                const installPath = new URL(Cypress.config('baseUrl')).pathname.replace(/\/$/, '');
                const expected = `${location.protocol}//${location.host}${installPath}/`;
                cy.get('#setup-url-display').should('have.text', expected);
                cy.get('#URL').should('have.value', expected);
            });
        });

        const fillSetupForm = (overrides = {}) => {
            const values = { ...dbConfig, ...overrides };
            cy.get('#DB_SERVER_NAME').clear().type(values.host);
            cy.get('#DB_SERVER_PORT').clear().type(String(values.port));
            cy.get('#DB_NAME').clear().type(values.name);
            cy.get('#DB_USER').clear().type(values.user);
            cy.get('#DB_PASSWORD').clear().type(values.password);
            cy.get('#OWNER_FIRST_NAME').clear().type(ownerCredentials.firstName);
            cy.get('#OWNER_LAST_NAME').clear().type(ownerCredentials.lastName);
            cy.get('#OWNER_EMAIL').clear().type(ownerCredentials.email);
            cy.get('#OWNER_PASSWORD').clear().type(ownerCredentials.password, { log: false });
            cy.get('#OWNER_PASSWORD_CONFIRM').clear().type(ownerCredentials.password, { log: false });
        };

        const openConfigureStep = () => {
            cy.visit('/setup');
            cy.get('#DB_NAME').should('be.visible');
        };

        const clickInstallExpecting = (reason, fields) => {
            cy.get('#submit-setup').click();
            cy.wait('@setupPost').its('response.body').should((body) => {
                expect(body.correct).to.eq(false);
                expect(body.reason).to.eq(reason);
            });
            cy.get('#db-connection-result').should('be.visible');
            cy.get('#db-connection-help a').should('be.visible').and('have.attr', 'href').and('include', 'database-setup-troubleshooting');
            cy.get('#setup-form .is-invalid')
                .then(($fields) => [...$fields].map((field) => field.id))
                .should('deep.equal', fields);
            cy.get('#setupModal').should('not.be.visible');
        };

        it('explains each database failure on Install without saving anything', () => {
            cy.intercept('POST', /\/setup\/?$/).as('setupPost');
            openConfigureStep();
            cy.get('#db-connection-result').should('not.be.visible');

            fillSetupForm({ host: '127.0.0.1', port: '1' });
            clickInstallExpecting('database_host_unreachable', ['DB_SERVER_NAME', 'DB_SERVER_PORT']);

            fillSetupForm({ password: 'not-the-password' });
            cy.get('#db-connection-result').should('not.be.visible');
            clickInstallExpecting('database_login_rejected', ['DB_USER', 'DB_PASSWORD']);

            fillSetupForm({ name: 'churchcrm_missing_db' });
            clickInstallExpecting('database_access_denied', ['DB_NAME', 'DB_USER']);
            cy.get('#db-connection-result').should('contain.text', 'Check the database name');

            cy.visit('/setup');
            cy.get('.setup-logo').should('be.visible');
        });

        // Real server responses: these cases submit to the real setup route, so they must run
        // while the wizard is still uninstalled. They are direct tests of this suite on purpose:
        // as a nested describe they ran only after every direct test here, including the install
        // further down, and by then /setup redirects to the login page and the form never renders.
        it('explains an unknown database from the server and stays open for retry', () => {
            cy.intercept('POST', /\/setup\/?$/).as('setupPost');
            openConfigureStep();
            fillSetupForm({ ...accounts.anyDatabase, name: 'churchcrm_missing_db' });
            clickInstallExpecting('database_not_found', ['DB_NAME']);
            cy.get('#db-connection-result').should('contain.text', 'no database with that name');

            cy.get('#DB_NAME').clear().type('churchcrm_still_missing');
            cy.get('#submit-setup').should('not.be.disabled');
            clickInstallExpecting('database_not_found', ['DB_NAME']);
        });

        it('gives the general guidance for a server error the wizard has no message for', () => {
            cy.intercept('POST', /\/setup\/?$/).as('setupPost');
            openConfigureStep();
            fillSetupForm(accounts.locked);
            clickInstallExpecting('database_unreachable', ['DB_SERVER_NAME', 'DB_SERVER_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD']);
            cy.get('#db-connection-result').should('contain.text', 'Check every field with your web host');

            cy.get('#submit-setup').should('not.be.disabled');
            fillSetupForm();
            cy.get('#db-connection-result').should('not.be.visible');
            cy.get('#setup-form .is-invalid').should('not.exist');
        });

        [
            ['database_not_found', ['DB_NAME'], 'no database with that name'],
            ['database_unreachable', ['DB_SERVER_NAME', 'DB_SERVER_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'], 'server address and port first'],
        ].forEach(([reason, fields, text]) => {
            it(`outlines the fields to re-check for ${reason}`, () => {
                const messages = {
                    database_not_found: 'The user name and password worked, but there is no database with that name. Check the database name, or create a dedicated empty database.',
                    database_unreachable: 'ChurchCRM could not connect to the database. Check the server address and port first, then the user name and password, then the database name. Your web host can confirm each one.',
                };
                cy.intercept('POST', /\/setup\/?$/, { valid: true, correct: false, reason, message: messages[reason] }).as('setupPost');
                openConfigureStep();
                fillSetupForm();
                clickInstallExpecting(reason, fields);
                cy.get('#db-connection-result').should('contain.text', text);
            });
        });

        it("shows the already-complete message with a sign-in link when a second install is refused", () => {
            cy.intercept("POST", /\/setup\/?$/, {
                statusCode: 403,
                body: { success: false, reason: "setup_already_complete" },
            }).as("setupPost");
            openConfigureStep();
            fillSetupForm();
            cy.get("#submit-setup").click();
            cy.wait("@setupPost").its("response.statusCode").should("eq", 403);
            cy.get("#db-connection-result")
                .should("be.visible")
                .and("contain.text", "Setup is already complete");
            cy.get("#db-connection-result a").should("be.visible").and("have.attr", "href").and("include", "/session/begin");
            cy.get("#submit-setup").should("be.disabled");
            cy.get("#setupModal").should("not.be.visible");

            cy.get("#DB_NAME").type("x");
            cy.get("#db-connection-result").should("be.visible");
            cy.get("#submit-setup").should("be.disabled");
        });

        it('names the field to fix when a value is missing', () => {
            cy.intercept('POST', /\/setup\/?$/).as('setupPost');
            openConfigureStep();
            fillSetupForm();
            cy.get('#DB_NAME').clear();
            cy.get('#submit-setup').click();
            cy.get('#DB_NAME').should('have.class', 'is-invalid');
            cy.contains('.invalid-feedback', 'Enter the database name').should('be.visible');
            cy.get('@setupPost.all').should('have.length', 0);
            cy.get('#DB_NAME').type('x');
            cy.get('#DB_NAME').should('not.have.class', 'is-invalid');
        });

        it('checks each field in the browser with the server’s message before sending anything', () => {
            const urlMessage = 'Enter the web address, starting with http:// or https://. It must end with /.';
            cy.intercept('POST', /\/setup\/?$/).as('setupPost');
            openConfigureStep();
            cy.get('#DB_PASSWORD').should('have.attr', 'required');
            cy.get('[data-bs-target="#advanced-settings-collapse"]').click();
            [
                ['DB_SERVER_NAME', 'db host', 'Enter the database host, like localhost or mysql.example.com.'],
                ['DB_SERVER_PORT', '33o6', 'Enter the database port as a number.'],
                ['DB_NAME', 'church crm', 'Enter the database name.'],
                ['DB_USER', 'church crm', 'Enter the database user.'],
                ['DB_PASSWORD', '', 'Enter the password for the database user.'],
                ['URL', 'https://example.org/crm', urlMessage],
                ['URL', 'ftp://example.org/crm/', urlMessage],
                ['ROOT_PATH', 'crm', 'Enter the folder starting with /, like /churchcrm, or leave it empty.'],
                ['OWNER_FIRST_NAME', '', 'Enter your first name.'],
                ['OWNER_EMAIL', 'not-an-email', 'Enter your email address.'],
                ['OWNER_PASSWORD', 'short', 'Choose a password of at least 8 characters.'],
            ].forEach(([id, value, message]) => {
                fillSetupForm();
                cy.get('#URL').clear().type('https://example.org/crm/');
                cy.get('#ROOT_PATH').clear().type('/crm');
                cy.get(`#${id}`).clear();
                if (value) {
                    cy.get(`#${id}`).type(value);
                }
                cy.get('#submit-setup').click();
                cy.get('#setup-form .is-invalid').should('have.length', 1);
                cy.get(`#${id}`).should('have.class', 'is-invalid').and('have.focus')
                    .parents('.mb-3, .mb-0').first().find('.invalid-feedback')
                    .should('be.visible').and('contain.text', message);
            });
            cy.get('@setupPost.all').should('have.length', 0);
            captureSetupLayout('setup-wizard-field-check', '#ROOT_PATH');
        });

        it('asks for the same Owner password twice', () => {
            cy.intercept('POST', /\/setup\/?$/).as('setupPost');
            openConfigureStep();
            fillSetupForm();
            cy.get('#OWNER_PASSWORD_CONFIRM').clear().type('DifferentP@ss1', { log: false });
            cy.get('#submit-setup').click();
            cy.get('#OWNER_PASSWORD_CONFIRM').should('have.class', 'is-invalid');
            cy.contains('.invalid-feedback', 'Enter the same password again.').should('be.visible');
            cy.get('@setupPost.all').should('have.length', 0);
        });

        it('still marks a field the server rejects after the browser accepts it', () => {
            cy.intercept('POST', /\/setup\/?$/).as('setupPost');
            openConfigureStep();
            fillSetupForm({ port: '70000' });
            cy.get('#submit-setup').click();
            cy.wait('@setupPost').its('response.statusCode').should('eq', 400);
            cy.get('#DB_SERVER_PORT').should('have.class', 'is-invalid');
            cy.contains('.invalid-feedback', 'Enter the database port as a number.').should('be.visible');

            // The server sends the same web address message the wizard shows.
            cy.get('#setup-form').then(([form]) => {
                const body = { ...Object.fromEntries(new FormData(form)), DB_SERVER_PORT: '3306', URL: 'https://example.org/crm' };
                cy.request({ method: 'POST', url: '/setup/', body, failOnStatusCode: false }).then(({ status, body: answer }) => {
                    expect(status).to.eq(400);
                    expect(answer.errors).to.deep.eq({ URL: JSON.parse(form.dataset.fieldMessages).URL });
                });
            });
        });

        it('shows the field messages in the chosen language, accents included', () => {
            cy.intercept('POST', '**/setup/Language').as('setupLanguage');
            openConfigureStep();
            cy.get('#LOCALE').select('pt_BR');
            cy.wait('@setupLanguage');
            cy.get('#LOCALE').should('have.value', 'pt_BR');
            fillSetupForm();
            cy.get('#DB_PASSWORD').clear();

            // The server's Portuguese sentence has accents, which the page must carry unchanged.
            cy.get('#setup-form').then(([form]) => {
                const body = { ...Object.fromEntries(new FormData(form)), LOCALE: 'pt_BR' };
                cy.request({ method: 'POST', url: '/setup/', body, failOnStatusCode: false }).then(({ status, body: answer }) => {
                    expect(status).to.eq(400);
                    const message = answer.errors.DB_PASSWORD;
                    expect(message).to.match(/[^\x00-\x7F]/);
                    expect(JSON.parse(form.dataset.fieldMessages).DB_PASSWORD).to.eq(message);
                    cy.get('#submit-setup').click();
                    cy.get('#DB_PASSWORD').should('have.class', 'is-invalid');
                    cy.get('#DB_PASSWORD').closest('.mb-3').find('.invalid-feedback').should('have.text', message);
                });
            });
        });

        it('shows the security token message in the chosen language', () => {
            // No csrf_token, so the server rejects the post; its refresh message
            // must still be in the language the form carries, not the default.
            cy.request({
                method: 'POST',
                url: '/setup/',
                body: { LOCALE: 'pt_BR' },
                failOnStatusCode: false,
            }).then(({ status, body: answer }) => {
                expect(status).to.eq(403);
                expect(answer.reason).to.eq('setup_token_invalid');
                expect(answer.message).to.eq('Token de segurança ausente. Atualize a página.');
            });
        });

        it('sends the form with Enter from a field', () => {
            cy.intercept('POST', /\/setup\/?$/, {
                valid: true,
                correct: false,
                reason: 'database_not_found',
                message: 'The user name and password worked, but there is no database with that name.',
            }).as('setupPost');
            openConfigureStep();
            fillSetupForm();
            cy.get('#submit-setup').should('be.enabled');
            cy.get('#DB_PASSWORD').type('{enter}');
            cy.wait('@setupPost').its('request.body.DB_PASSWORD').should('eq', dbConfig.password);
            cy.get('#db-connection-result').should('be.visible');
            cy.get('#DB_SERVER_NAME').type('{enter}');
            cy.wait('@setupPost');
            cy.get('@setupPost.all').should('have.length', 2);
        });

        it('stops install when the database is older than the minimum', () => {
            const message = 'Your database (MySQL 5.7.44) is older than ChurchCRM can install or upgrade. Move it to MySQL 8.0 or newer, or MariaDB 10.6 or newer, first. ChurchCRM left the database unchanged. Ask your host for MySQL 8.4+ or MariaDB 10.11+, the recommended versions.';
            cy.intercept('POST', /\/setup\/?$/, {
                valid: true,
                correct: false,
                reason: 'database_below_minimum',
                message,
            }).as('setupPost');
            openConfigureStep();
            cy.contains('Requires MySQL 8.0 or newer, or MariaDB 10.6 or newer. MySQL 8.4+ or MariaDB 10.11+ is recommended.').should('be.visible');
            fillSetupForm();

            cy.get('#submit-setup').click();
            cy.wait('@setupPost');
            cy.get('#db-connection-result').should('be.visible').and('have.text', message);
            cy.get('#db-connection-help a').should('be.visible').and('have.attr', 'href').and('include', 'database-setup-troubleshooting');
            cy.get('#setup-form .is-invalid').should('not.exist');
            cy.get('#setupModal').should('not.be.visible');
            cy.get('#setup-success').should('not.be.visible');
            cy.get('#php-extensions').should('contain.text', 'Database version')
                .and('contain.text', 'MySQL 8.0')
                .and('contain.text', 'MariaDB 10.6');
        });

        it('installs on an out-of-support database with a security warning and no prompt', () => {
            cy.intercept('POST', /\/setup\/?$/, {
                valid: true,
                correct: true,
                databaseWarning: 'Your database (MySQL 8.0.36) is a security risk: its vendor no longer ships security fixes for that version.',
            }).as('setupPost');
            openConfigureStep();
            fillSetupForm();

            cy.get('#submit-setup').click();
            cy.wait('@setupPost');
            cy.get('#setupModal').should('be.visible');
            cy.contains('#setupModal', 'Settings saved').should('be.visible');
            cy.get('#htaccess-warning').should('not.be.visible');
            cy.get('#db-version-warning').should('be.visible');
            cy.get('#setup-init-guidance').should('be.visible').and('contain.text', 'Finish setup creates the database tables');
            cy.get('#db-version-message').should('contain.text', 'MySQL 8.0.36').and('contain.text', 'security risk');
            cy.get('#setupModal input[type="checkbox"]').should('not.exist');
            cy.get('@setupPost.all').should('have.length', 1);
        });

        it('says the account was not created when connecting to an existing database', () => {
            cy.intercept('POST', /\/setup\/?$/, {
                valid: true,
                correct: true,
                isFreshInstall: false,
            }).as('setupPost');
            openConfigureStep();
            fillSetupForm();

            cy.get('#submit-setup').click();
            cy.wait('@setupPost');
            cy.get('#setupModal').should('be.visible');
            cy.get('#setup-existing-db-note')
                .should('be.visible')
                .and('contain.text', 'This database already has its own logins');
            cy.get('#setup-owner-note').should('not.be.visible');
        });

        it('tells the installer when the .htaccess rewrite rules could not be saved', () => {
            const htaccessWarning = 'ChurchCRM could not set RewriteBase in the .htaccess files below, so pages will return 404 errors. Ask your web host to make them writable, or add RewriteBase with your install path to each file.';
            cy.intercept('POST', /\/setup\/?$/, {
                valid: true,
                correct: true,
                htaccessFailures: ['.htaccess', 'api/.htaccess'],
                htaccessWarning,
            }).as('setupPost');
            openConfigureStep();
            fillSetupForm();

            cy.get('#submit-setup').click();
            cy.wait('@setupPost');
            cy.get('#setupModal').should('be.visible');
            cy.contains('#setupModal', 'Installation Not Finished').should('be.visible');
            cy.get('#setup-complete-title').should('not.be.visible');
            cy.get('#htaccess-warning').should('be.visible');
            cy.get('#htaccess-message').should('have.text', htaccessWarning);
            cy.get('#htaccess-files li').should('have.length', 2)
                .first().should('have.text', '.htaccess');
            cy.get('#htaccess-files li').last().should('have.text', 'api/.htaccess');
            cy.get('#setup-init-guidance').should('not.be.visible');
        });

        it('restores the database password field when language navigation does not complete', () => {
            cy.visit('/setup', { headers: { 'Accept-Language': 'en-US' } });
            cy.get('#DB_PASSWORD').type('test-password', { log: false });

            cy.get('#setup-form').then(($form) => {
                const form = $form[0];
                cy.stub(form, 'submit').callsFake(() => {
                    expect(form.querySelector('#DB_PASSWORD').disabled).to.eq(true);
                    expect(new FormData(form).has('DB_PASSWORD')).to.eq(false);
                }).as('languageSubmit');
            });

            cy.get('#LOCALE').select('pt_BR');
            cy.get('@languageSubmit').should('have.been.calledOnce');
            cy.get('#DB_PASSWORD').should('be.enabled').and('have.value', 'test-password');

            cy.get('#setup-form').then(($form) => {
                expect(new FormData($form[0]).get('DB_PASSWORD')).to.eq('test-password');
            });
        });

        it('switches the wizard language and keeps the installer’s entries', () => {
            const typedPassword = 'temporary\\<"&password';
            cy.intercept('POST', /\/setup\/?$/, { valid: true, correct: true }).as('setupPost');
            cy.intercept('POST', '**/setup/Language').as('setupLanguage');
            cy.visit('/setup', { headers: { 'Accept-Language': 'en-US,en;q=0.9' } });
            cy.get('#status-banner', { timeout: 30000 }).should('not.have.class', 'status-checking');
            cy.contains('h1', 'Install ChurchCRM').should('be.visible');
            fillSetupForm({ port: '3307', password: typedPassword });
            cy.get('[data-bs-target="#advanced-settings-collapse"]').click();
            cy.get('#URL').clear().type('https://example.org/crm/');
            cy.get('#ROOT_PATH').clear().type('/crm');

            cy.get('#LOCALE').should('have.value', 'en_US').select('pt_BR');
            cy.wait('@setupLanguage').then(({ request, response }) => {
                expect(request.body).not.to.include('DB_PASSWORD');
                expect(response.headers['cache-control']).to.include('no-store');
                expect(response.body).not.to.include(typedPassword);
            });
            cy.title().should('include', 'Configuração');
            cy.contains('h1', 'Instalar o ChurchCRM').should('be.visible');
            cy.contains('#submit-setup', 'Instalar o ChurchCRM').should('be.visible');
            cy.get('#LOCALE').should('have.value', 'pt_BR');
            cy.get('#DB_SERVER_NAME').should('have.value', dbConfig.host);
            cy.get('#DB_SERVER_PORT').should('have.value', '3307');
            cy.get('#DB_NAME').should('have.value', dbConfig.name);
            cy.get('#DB_USER').should('have.value', dbConfig.user);
            cy.get('#DB_PASSWORD').should('have.value', '');
            cy.get('#DB_PASSWORD').type(typedPassword, { log: false, parseSpecialCharSequences: false });
            cy.get('#OWNER_EMAIL').should('have.value', ownerCredentials.email);
            cy.get('#OWNER_PASSWORD').should('have.value', '');
            cy.get('#OWNER_PASSWORD').type(ownerCredentials.password, { log: false });
            cy.get('#OWNER_PASSWORD_CONFIRM').type(ownerCredentials.password, { log: false });
            cy.get('#URL').should('be.visible').and('have.value', 'https://example.org/crm/');
            cy.get('#ROOT_PATH').should('have.value', '/crm');
            cy.get('#setup-url-display').should('have.text', 'https://example.org/crm/');

            cy.get('#submit-setup').click();
            cy.wait('@setupPost').its('request.body.LOCALE').should('eq', 'pt_BR');
            cy.contains('#submit-setup', 'Instalar o ChurchCRM').should('have.text', 'Instalar o ChurchCRM');
        });

        it('answers the server and release checks in the chosen language', () => {
            cy.intercept('GET', '**/setup/System*Check*').as('check');
            cy.visit('/setup', { headers: { 'Accept-Language': 'de-DE' } });
            cy.get('#status-banner', { timeout: 30000 }).should('not.have.class', 'status-checking');
            cy.get('@check.all').should('have.length', 4).each(({ request }) => {
                expect(new URL(request.url).searchParams.get('locale')).to.eq('de_DE');
            });

            const releaseMessage = (locale) => cy
                .request({ url: '/setup/SystemIntegrityCheck', qs: { locale } })
                .its('body.message');
            releaseMessage('en_US').then((english) => {
                releaseMessage('de_DE').should('not.eq', english).then((german) => {
                    cy.get('#integrity-checks').should('contain.text', german);
                });
                releaseMessage('xx_XX').should('eq', english);
            });
        });

        it('preselects a shipped language for a browser tag written differently', () => {
            cy.visit('/setup', { headers: { 'Accept-Language': 'zh-Hant,en;q=0.8' } });
            cy.get('#LOCALE').should('have.value', 'zh_TW');
        });

        it('lays out the wizard right to left for a right-to-left language', () => {
            cy.visit('/setup', { headers: { 'Accept-Language': 'ar-EG,ar;q=0.9,en;q=0.8' } });
            cy.get('#LOCALE').should('have.value', 'ar_EG');
            cy.get('html').should('have.attr', 'dir', 'rtl');
            cy.get('html').should('have.attr', 'lang', 'ar-EG');
            cy.get('link[href*="/skin/v2/setup-rtl.min.css"]').should(($link) => {
                expect($link[0].sheet, 'RTL stylesheet loaded').to.not.equal(null);
            });
            cy.get('#setup-url-display').should('have.attr', 'dir', 'ltr');

            ['#URL', '#ROOT_PATH', '#DB_SERVER_NAME', '#DB_SERVER_PORT', '#DB_NAME', '#DB_USER', '#DB_PASSWORD'].forEach((field) => {
                cy.get(field).should('have.css', 'direction', 'ltr');
            });

            cy.get('[data-bs-target="#advanced-settings-collapse"]').click();
            cy.get('#URL_HELP code, #ROOT_PATH_HELP code').should('have.length', 4).each(($code) => {
                cy.wrap($code).should('be.visible').and(($el) => {
                    const text = $el[0].firstChild;
                    const charLeft = (index) => {
                        const range = text.ownerDocument.createRange();
                        range.setStart(text, index);
                        range.setEnd(text, index + 1);
                        return range.getBoundingClientRect().left;
                    };
                    expect(charLeft(0), `${text.data} reads left to right`).to.be.at.most(charLeft(text.length - 1));
                });
            });

            cy.get('#DB_PASSWORD').then(($password) => {
                cy.get('#toggle-db-password').should(($toggle) => {
                    expect($toggle[0].getBoundingClientRect().right).to.be.at.most($password[0].getBoundingClientRect().left + 1);
                });
            });
        });

        it('keeps the wizard left to right for a left-to-right language', () => {
            cy.visit('/setup', { headers: { 'Accept-Language': 'en-US,en;q=0.9' } });
            cy.get('#LOCALE').should('have.value', 'en_US');
            cy.get('html').should('not.have.attr', 'dir');
            cy.get('link[href*="/skin/v2/setup.min.css"]').should(($link) => {
                expect($link[0].sheet, 'LTR stylesheet loaded').to.not.equal(null);
            });
        });

        it('installs with the browser locale and opens the localized first login', () => {
            // Left behind by an earlier install; the new database numbers its records from 1 again.
            writeLegacyPhoto('Person', 1, 'jpg');
            writeLegacyPhoto('Family', 1, 'jpg');

            // The server checks answer in the language the wizard is rendered in
            // (es_MX here), so the check is reported under its Spanish name.
            const failedCheck = 'La carpeta Images/Family tiene permisos de escritura';
            cy.intercept('GET', '**/setup/SystemFilesystemCheck*', (request) => {
                request.continue((response) => {
                    const prerequisite = response.body.find((check) => check.Name === failedCheck);
                    expect(prerequisite).to.include({ Id: 'images-family-writable', Satisfied: true, Soft: false });
                    prerequisite.Satisfied = false;
                    response.send({ body: response.body });
                });
            });
            cy.intercept('GET', '**/setup/SystemIntegrityCheck*', { status: 'success', files: [] });
            cy.intercept('POST', /\/setup\/?$/).as('setupPost');
            cy.visit('/setup/', { headers: { 'Accept-Language': 'en-US;q=0.4,es-MX;q=0.9' } });
            cy.get('#LOCALE').should('have.value', 'es_MX');
            cy.get('#status-banner', { timeout: 30000 }).should('have.class', 'status-error');
            captureSetupLayout('setup-wizard', '#LOCALE');

            fillSetupForm();
            cy.get('#submit-setup').click();
            cy.get('.setup-check-confirmation').should('be.visible').and('contain.text', failedCheck);
            cy.get('@setupPost.all').should('have.length', 0);
            cy.get('.setup-check-confirmation .bootbox-accept').click();
            
            cy.wait('@setupPost').should(({ request, response }) => {
                // The modal shows the Spanish name; the server gets the fixed id.
                expect(request.body.FAILED_SYSTEM_CHECKS).to.deep.equal(['images-family-writable']);
                expect(response.body.correct).to.eq(true);
            });

            // Wait for setup modal to appear
            cy.get('#setupModal', { timeout: 60000 }).should('be.visible');
            
            cy.get('#setup-success', { timeout: 120000 }).should('be.visible');
            
            cy.contains('#setup-success h3', 'Configuración guardada').should('be.visible');
            cy.contains('#setup-success', 'changeme').should('not.exist');
            cy.get('#setup-telemetry-note').should('be.visible').and('contain', 'Admin → Debug');
            
            // Wait for footer with login button to appear and be visible
            cy.get('#setup-footer', { timeout: 10000 }).should('be.visible');
            cy.get('#continue-to-login').should('be.visible').click();
            
            // Should redirect to login page
            cy.location('pathname', { timeout: 10000 }).should('match', /\/session\/begin$/);
            cy.get('input[name=User]', { timeout: 10000 }).should('be.visible');
            cy.contains('.login-form-title h1', 'Iniciar sesión').should('be.visible');
            captureSetupLayout('setup-first-sign-in', '#UserBox');

            // The schema is installed on the way to the login page.
            photoFiles().should('deep.equal', {});
            for (const type of ['Person', 'Family']) {
                cy.readFile(`${IMAGES_ROOT}/${type}/.htaccess`).should('contain', 'Require all denied');
            }

            // The Owner entered in the wizard signs in with the password they chose.
            cy.get('input[name=User]').type(ownerCredentials.email);
            cy.get('input[name=Password]').type(ownerCredentials.password + '{enter}', { log: false });
            cy.location('pathname', { timeout: 15000 }).should('match', /\/admin\/setup$/);
        });
    });

    describe('Owner Sign-In', () => {
        it('does not sign in with the old default account', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type('admin');
            cy.get('input[name=Password]').type('changeme{enter}', { log: false });

            // The install created no default account: the sign-in is refused and
            // the form is shown again, never the password change or the dashboard.
            cy.url({ timeout: 15000 }).should('not.include', '/account/password');
            cy.url().should('not.include', '/admin');
            cy.get('input[name=User]').should('be.visible');
        });

        it('signs in as the Owner entered in the wizard, with the setup locale in force', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerCredentials.email);
            cy.get('input[name=Password]').type(ownerCredentials.password + '{enter}');

            // No forced password change: the Owner chose this password in the wizard.
            cy.location('pathname', { timeout: 15000 }).should('match', /\/admin\/setup$/);
            cy.get('#setupLanguage').should('have.value', 'es_MX');
            cy.window().should((win) => {
                expect(win.CRM.localesLoaded).to.eq(true);
                const { t } = win.i18next;
                expect(t('Finish setup')).to.eq('Finalizar configuración');
            });
            captureSetupLayout('setup-dashboard', '#setupLanguage');
            cy.request('/admin/api/system/config/sSetupLocale').its('body.value').should('eq', 'es_MX');

            cy.request({
                method: 'POST',
                url: '/admin/api/system/config/sSetupLocale',
                body: { value: 'pt_BR' },
                failOnStatusCode: false,
            }).its('status').should('eq', 400);
            cy.request('POST', '/admin/api/system/config/sLanguage', { value: 'en_US' })
                .its('body.value').should('eq', 'en_US');
            cy.request('/admin/api/system/config/sSetupLocale').its('body.value').should('eq', 'es_MX');

            // The install seeds the Owner's own UI locale with es_MX, and that
            // beats sLanguage. The English specs that follow need it back.
            cy.request('POST', '/api/user/1/setting/ui.locale', { value: 'en_US' })
                .its('body.value').should('eq', 'en_US');
        });
    });

    describe('Church Info Setup', () => {
        it('keeps the admin on the Setup Dashboard until the church has a name', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerCredentials.email);
            cy.get('input[name=Password]').type(ownerCredentials.password + '{enter}');

            cy.location('pathname', { timeout: 15000 }).should('match', /\/admin\/setup$/);
            cy.get('#sidebar').should('not.exist');
            cy.get('#globalSearch').should('not.exist');
            cy.get('#setupLanguage').should('exist');
            cy.get('#setupChoiceRestore #restoreBackupSetup').should('be.visible');
            cy.get('#moveFromChurchInfo').should('be.visible');

            cy.visit('/people/dashboard');
            cy.location('pathname').should('match', /\/admin\/setup$/);
            cy.visit('/admin/system/restore');
            cy.location('pathname').should('match', /\/admin\/system\/restore$/);
        });

        it('should fill and save church information to complete first-run setup', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerCredentials.email);
            cy.get('input[name=Password]').type(ownerCredentials.password + '{enter}');

            cy.location('pathname', { timeout: 15000 }).should('match', /\/admin\/setup$/);
            cy.get('#startChurchSetup').click();
            cy.location('pathname').should('match', /\/admin\/system\/church-info$/);

            // Wait for page to fully load — country defaults to US and populates state dropdown
            cy.get('#sChurchCountry', { timeout: 10000 }).siblings('.ts-wrapper').should('exist');


            // Fill required fields (single-page layout, no tabs)
            cy.get('#sChurchName').clear().type('Test Community Church');
            cy.get('#sChurchPhone').clear().type('(555) 123-4567');
            cy.get('#sChurchEmail').clear().type('info@testchurch.org');
            cy.get('#sChurchAddress').clear().type('123 Main Street');
            cy.get('#sChurchCity').clear().type('Springfield');

            // Country defaults to US — wait for state dropdown then select state
            cy.get('#sChurchState', { timeout: 10000 }).siblings('.ts-wrapper').should('exist');
            cy.tomSelectByValue('#sChurchState', 'IL');
            cy.get('#sChurchState').should('have.value', 'IL');

            cy.get('#sChurchZip').clear().type('62701');
            // Entered coordinates keep the save off the live geocoder.
            cy.get('#iChurchLatitude').clear().type('39.8');
            cy.get('#iChurchLongitude').clear().type('-89.65');
            cy.get('#sChurchZip').should('have.value', '62701');

            // Submit via the real button, settled first - a programmatic
            // .submit() raced the page on master run 45204267654 and the
            // success toast never landed inside the 10s window. The save
            // posts and reloads the page, so give the toast the same 30s
            // the other heavy setup steps in this spec use.
            cy.get('#church-info-form button[type=submit]').should('be.visible').click();

            // The first save returns to the data setup page.
            cy.location('pathname', { timeout: 10000 }).should('match', /\/admin\/setup$/);
            cy.contains('Church information saved successfully', { timeout: 30000 }).should('be.visible');
            cy.get('#globalSearch').should('exist');
            cy.get('#firstWalk').should('not.exist');

            cy.visit('/admin/people');
            cy.get("#peopleMap select[name='sGeocoderProviders']").should('have.value', 'Nominatim');
        });
    });

    describe('First Owner Login', () => {
        // Church info has been saved by now, so a normal login lands on the dashboard.
        // The Owner's password is still the one the wizard set: specs 02-06 sign in
        // with the same credentials.

        it('should login as the Owner and reach the dashboard', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerCredentials.email);
            cy.get('input[name=Password]').type(ownerCredentials.password + '{enter}');
            cy.expectStaffSignedIn({ timeout: 15000 });
        });

        it('should show admin dashboard after church info is configured', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerCredentials.email);
            cy.get('input[name=Password]').type(ownerCredentials.password + '{enter}');
            cy.expectStaffSignedIn({ timeout: 15000 });

            cy.url().then((url) => {
                cy.log('Redirected to: ' + url);
                // Church info is now saved so the middleware no longer redirects;
                // expect the Tabler page layout.
                cy.get('.page, .page-wrapper, .navbar').should('exist');
            });
        });

        it('should verify system is empty (no people/families)', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerCredentials.email);
            cy.get('input[name=Password]').type(ownerCredentials.password + '{enter}');
            cy.expectStaffSignedIn({ timeout: 15000 });

            // Check people API - should return mostly empty (only admin user)
            cy.request({
                method: 'GET',
                url: '/api/persons/latest',
                failOnStatusCode: false
            }).then((response) => {
                // Either 200 with few/no people or some other valid response
                if (response.status === 200 && response.body.people) {
                    // Only the Owner should exist (created by the wizard)
                    expect(response.body.people.length).to.be.lessThan(3);
                }
            });
        });

        it('should not show the earlier install photo on the new first person', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerCredentials.email);
            cy.get('input[name=Password]').type(ownerCredentials.password + '{enter}');
            cy.expectStaffSignedIn({ timeout: 15000 });

            cy.request('/api/person/1/avatar').its('body.hasPhoto').should('eq', false);
        });

        it('should start with the "Other" event type (#10561)', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerCredentials.email);
            cy.get('input[name=Password]').type(ownerCredentials.password + '{enter}');
            cy.expectStaffSignedIn({ timeout: 15000 });

            cy.request('/api/events/types').then((response) => {
                expect(JSON.stringify(response.body)).to.contain('"Name":"Other"');
            });
        });

        it('should start with Do Not Email selected as the exclusion property', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerCredentials.email);
            cy.get('input[name=Password]').type(ownerCredentials.password + '{enter}');
            cy.expectStaffSignedIn({ timeout: 15000 });

            cy.visit('/admin/email');
            cy.get('#iDoNotEmailPropertyId option:selected').should('have.text', 'Do Not Email');
        });


        it('should seed the starter person and family properties (#12676)', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerCredentials.email);
            cy.get('input[name=Password]').type(ownerCredentials.password + '{enter}');
            cy.expectStaffSignedIn({ timeout: 15000 });

            const prompts = (list) => Object.fromEntries(list.map((p) => [p.ProName, p.ProPrompt]));

            cy.request('/api/people/properties/person').then(({ body }) => {
                expect(prompts(body)).to.deep.include({
                    'Disabled': 'What is the nature of the disability?',
                    'Safeguarding Training Completed': 'When was the training completed?',
                    'Allergies': 'Which allergies?',
                });
            });

            cy.request('/api/people/properties/family').then(({ body }) => {
                expect(prompts(body)).to.deep.equal({
                    'Single Parent': '',
                    'Hosts a Home Group': 'Which group?',
                    'Foster Family': '',
                    'Needs Transportation': 'Pickup notes?',
                    'Blended Family': '',
                });
            });
        });
    });

    describe('Access', () => {
        it('uses only roles, and cannot go back to the old permissions', () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerCredentials.email);
            cy.get('input[name=Password]').type(ownerCredentials.password + '{enter}');
            cy.expectStaffSignedIn({ timeout: 15000 });
            cy.visit('/admin/system/access');
            cy.get('[data-cy="legacy-card"]').should('contain', 'Only roles grant access.').find('a, button').should('not.exist');

            cy.request('/admin/system/users/1/edit').then(({ body }) => {
                const token = Cypress.$(new DOMParser().parseFromString(body, 'text/html')).find('input[name=csrf_token]').val();
                cy.request({
                    method: 'POST',
                    url: '/admin/api/system/config/sAuthorizationMode',
                    headers: { 'X-CSRF-Token': token },
                    body: { value: 'both' },
                    failOnStatusCode: false,
                }).then(({ status, body: answer }) => {
                    expect(status).to.eq(400);
                    expect(answer.message).to.contain('cannot go back');
                });
            });
            cy.request('/admin/api/system/config/sAuthorizationMode').its('body.value').should('eq', 'roles-only');
        });
    });

    describe('Email Disabled UI (fresh install has no SMTP)', () => {
        // In a fresh install, SMTP is unconfigured, so SystemConfig::isEmailEnabled()
        // returns false. All UI that depends on sending email must hide or warn.

        const loginAsOwner = () => {
            cy.visit('/login');
            cy.get('input[name=User]').type(ownerCredentials.email);
            cy.get('input[name=Password]').type(ownerCredentials.password + '{enter}');
            cy.expectStaffSignedIn({ timeout: 15000 });
        };

        it('should not show "Forgot password?" link on the login page', () => {
            cy.visit('/login');
            cy.contains('Forgot password?').should('not.exist');
        });

        it('should return an email-disabled error when hitting the reset-request route', () => {
            cy.visit('/session/forgot-password/reset-request', { failOnStatusCode: false });
            cy.contains('Password reset is unavailable because email is disabled').should('be.visible');
        });

        it('should return success (for enumeration safety) without minting a token on the public API', () => {
            cy.request({
                method: 'POST',
                url: '/api/public/user/password-reset',
                body: { userName: ownerCredentials.email },
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.eq(200);
                expect(response.body).to.have.property('success', true);
            });
        });

        it('should show the "Email is disabled" banner on the admin users page', () => {
            loginAsOwner();
            cy.visit('/admin/system/users');
            cy.contains('Email is disabled').should('be.visible');
            cy.contains('Set Up Email').should('be.visible');
        });

        it('should hide the "Reset Password via Email" action from user dropdowns', () => {
            loginAsOwner();
            cy.visit('/admin/system/users');
            cy.contains('Reset Password via Email').should('not.exist');
        });
    });
});
