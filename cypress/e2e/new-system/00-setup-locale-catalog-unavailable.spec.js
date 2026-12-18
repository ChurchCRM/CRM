/// <reference types="cypress" />

/**
 * Setup with an unavailable locale catalog (#12937, #13091)
 *
 * Runs against a throwaway copy of the setup document root (see
 * isolatedSetup:* tasks in cypress/configs/new-system.config.ts), so removing
 * or locking locales.json never touches the files the other specs use.
 */
describe('00 - Setup with an unavailable locale catalog', () => {
    const CHECKS = ['SystemPrerequisiteCheck', 'SystemFilesystemCheck', 'SystemIntegrityCheck', 'SystemLocaleCheck'];
    let root = '';

    const setupPath = (path = '') => `/${root}/setup/${path}`;

    const installBody = (token, locale) => ({
        csrf_token: token,
        LOCALE: locale,
        DB_SERVER_NAME: 'database-new-system',
        DB_SERVER_PORT: '3306',
        DB_NAME: 'churchcrm',
        DB_USER: 'churchcrm',
        DB_PASSWORD: 'changeme',
        URL: Cypress.config('baseUrl'),
        ROOT_PATH: '',
    });

    const expectJsonWithoutServerPath = (response, label, allowCatalogPath = false) => {
        expect(response.status, label).to.eq(200);
        expect(response.headers['content-type'], label).to.include('application/json');
        const text = JSON.stringify(response.body);
        expect(response.body, label).not.to.have.property('error');
        let checkedBody = response.body;
        if (allowCatalogPath) {
            const catalogPath = 'locale/locales.json';
            expect(response.body.files, label).to.be.an('array').that.includes(catalogPath);
            expect(response.body.missingFiles, label).to.be.an('array');
            expect(response.body.changedFiles, label).to.be.an('array');
            checkedBody = {
                ...response.body,
                files: response.body.files.filter((file) => file !== catalogPath),
                missingFiles: response.body.missingFiles.filter((file) => file !== catalogPath),
                changedFiles: response.body.changedFiles.filter((file) => file !== catalogPath),
            };
        }
        const checkedText = JSON.stringify(checkedBody);
        expect(checkedText, label).not.to.include('locales.json');
        expect(text, label).not.to.match(/\b(?:exception|trace|uncaught|fatal error|stack trace)\b/i);
        expect(text, label).not.to.match(/\/(var\/www|home\/ChurchCRM)\b/);
        expect(text, label).not.to.include(`/${root}/`);
    };

    const installWithToken = (locale) =>
        cy.get('input[name="csrf_token"]').invoke('val').then((token) =>
            cy.request({ method: 'POST', url: setupPath(), form: true, failOnStatusCode: false, body: installBody(token, locale) }));

    before(() => {
        cy.task('isolatedSetup:create').then((dir) => {
            root = dir;
        });
    });

    after(() => {
        cy.task('isolatedSetup:remove');
    });

    ['missing', 'unreadable'].forEach((state) => {
        it(`opens in English and runs every check when locales.json is ${state}`, () => {
            cy.task('isolatedSetup:catalog', state);
            cy.intercept('GET', `**/${root}/setup/System*Check*`).as('setupCheck');

            // A Spanish browser would normally get the Spanish wizard.
            cy.visit(setupPath(), { headers: { 'Accept-Language': 'es-MX,es;q=0.9' } });
            cy.get('html').should('have.attr', 'lang', 'en-US');
            cy.get('#LOCALE option').should('have.length', 1).first().should('have.value', 'en_US');

            for (let i = 0; i < CHECKS.length; i++) {
                cy.wait('@setupCheck').its('response.statusCode').should('eq', 200);
            }

            // Every check, in English and with the locale a non-English wizard sends.
            CHECKS.forEach((check) => {
                ['', '?locale=es_MX'].forEach((query) => {
                    cy.request({ url: setupPath(check + query), failOnStatusCode: false })
                        .then((response) => expectJsonWithoutServerPath(response, check + query, check === 'SystemIntegrityCheck'));
                });
            });

            installWithToken('en_US').then((response) => {
                expect(response.status).to.eq(200);
                expect(response.body).to.include({ valid: true, correct: false, reason: 'locale_catalog_unavailable' });
                expect(JSON.stringify(response.body)).not.to.include('locales.json');
            });
            cy.task('isolatedSetup:configExists').should('eq', false);
        });
    });

    it('offers every supported language and rejects an unsupported one once the catalog is restored', () => {
        cy.task('isolatedSetup:catalog', 'restored');
        cy.readFile('src/locale/locales.json').then((catalog) => {
            const locales = Object.values(catalog).map((entry) => entry.locale);
            expect(locales.length, 'catalog languages').to.be.greaterThan(1);

            cy.visit(setupPath(), { headers: { 'Accept-Language': 'en-US,en;q=0.9' } });
            cy.get('#LOCALE option').then((options) => {
                expect([...options].map((option) => option.value)).to.have.members(locales);
            });
        });

        installWithToken('xx_XX').then((response) => {
            expect(response.status).to.eq(400);
            expect(response.body.errors).to.have.property('LOCALE');
        });
        cy.task('isolatedSetup:configExists').should('eq', false);
    });
});
