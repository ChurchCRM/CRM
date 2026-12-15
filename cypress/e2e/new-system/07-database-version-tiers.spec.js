/// <reference types="cypress" />

/**
 * Database version tiers on the fresh-install path.
 *
 * The setup wizard checks the database version before it writes anything
 * (DatabaseVersionService, called from src/setup/routes/setup.php), so the
 * tier behavior is asserted here, on install, instead of on the upgrade
 * lanes:
 *
 *   CYPRESS_EXPECT_DB_WARNING — the database is below the supported floor
 *                               but above the minimum (MariaDB 10.6 in CI):
 *                               setup completes and the completion screen
 *                               shows the database security-risk warning.
 *   CYPRESS_EXPECT_DB_BLOCK   — the database is below the minimum
 *                               (MariaDB 10.5 in CI): the setup POST answers
 *                               database_below_minimum, naming the detected
 *                               version and both minimums, and no schema
 *                               change runs.
 *
 * Both describes skip unless their flag is set, so the regular new-system
 * jobs (which run on the supported floor) treat this file as a no-op.
 *
 * The third tier behavior, blocking the upgrade of an already configured
 * system below the minimum, is not asserted here: it needs a written
 * Config.php and a populated legacy database, which a fresh install never
 * has. It stays in cypress/e2e/upgrade/02-configured-upgrade-block.spec.js.
 */

describe('Database version tiers (fresh install)', () => {
    let dbConfig = {
        host: 'database-new-system',
        port: '3306',
        name: 'churchcrm',
        user: 'churchcrm',
        password: 'changeme',
    };

    let expectDbWarning = false;
    let expectDbBlock = false;

    before(() => {
        cy.rememberTestEnv([
            'db.host',
            'db.port',
            'db.name',
            'db.user',
            'db.password',
            'EXPECT_DB_WARNING',
            'EXPECT_DB_BLOCK',
        ]).then(() => {
            dbConfig = {
                host: Cypress.testEnv('db.host') || 'database-new-system',
                port: Cypress.testEnv('db.port') || '3306',
                name: Cypress.testEnv('db.name') || 'churchcrm',
                user: Cypress.testEnv('db.user') || 'churchcrm',
                password: Cypress.testEnv('db.password') || 'changeme',
            };
            expectDbWarning = String(Cypress.testEnv('EXPECT_DB_WARNING')).toLowerCase() === 'true';
            expectDbBlock = String(Cypress.testEnv('EXPECT_DB_BLOCK')).toLowerCase() === 'true';
        });
    });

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

            cy.get('#submit-setup').click();
            cy.wait('@setupPost').its('response.body').should((body) => {
                expect(body.correct).to.eq(false);
                expect(body.reason).to.eq('database_below_minimum');
                expect(body.message).to.match(/MySQL 5\.|MariaDB 10\.5/);
                expect(body.message).to.include('MySQL 8.0');
                expect(body.message).to.include('MariaDB 10.6');
                expect(body.message).to.include('unchanged');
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

    describe('Database in the warning tier', () => {
        before(function () {
            if (!expectDbWarning) {
                this.skip();
            }
        });

        it('installs and shows the database security-risk warning', () => {
            cy.intercept('POST', /\/setup\/?$/).as('setupPost');
            cy.visit('/setup/', { headers: { 'Accept-Language': 'en-US,en;q=0.9' } });
            cy.get('#LOCALE').should('have.value', 'en_US');

            cy.get('#status-banner', { timeout: 30000 }).should('not.have.class', 'status-checking');
            cy.get('#DB_SERVER_NAME').clear().type(dbConfig.host);
            cy.get('#DB_SERVER_PORT').clear().type(dbConfig.port);
            cy.get('#DB_NAME').clear().type(dbConfig.name);
            cy.get('#DB_USER').clear().type(dbConfig.user);
            cy.get('#DB_PASSWORD').clear().type(dbConfig.password);

            cy.get('#submit-setup').click();
            cy.wait('@setupPost').its('response.body.correct').should('eq', true);

            // Wait for setup to complete
            cy.get('#setupModal', { timeout: 60000 }).should('be.visible');
            cy.get('#setup-success', { timeout: 120000 }).should('be.visible');
            cy.contains('Installation Complete!').should('be.visible');

            // A below-floor database must surface the security-risk warning
            // on the completion screen (#12746).
            cy.get('#db-version-warning', { timeout: 30000 }).should('be.visible');
            cy.get('#db-version-message').should('contain.text', 'security risk');
        });
    });
});
