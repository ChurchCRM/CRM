/// <reference types="cypress" />

const locale = Cypress.expose('SETUP_LOCALE') || 'pt_BR';

const translations = {
    pt_BR: {
        settingsSaved: 'Configurações salvas',
        loginTitle: "Entre na sua conta",
        passwordRequired: 'Alteração de senha necessária',
        churchSaved: 'Informações da igreja salvas com sucesso',
    },
    pt_PT: {
        settingsSaved: 'Definições guardadas',
        loginTitle: "Iniciar sessão na sua conta",
        passwordRequired: 'Alteração de palavra-passe necessária',
        churchSaved: 'Informações da igreja guardadas com sucesso',
    },
};

const expected = translations[locale];

if (!expected) {
    throw new Error(`Unsupported setup locale: ${locale}`);
}

describe(`Real Portuguese installation (${locale})`, () => {
    before(() => {
        cy.rememberTestEnv([
            'db.host',
            'db.port',
            'db.name',
            'db.user',
            'db.password',
            'admin.new.password',
        ]);
    });

    it('installs and completes first-run setup in Portuguese', () => {
        const newPassword =
            Cypress.testEnv('admin.new.password') || 'AdminP@ss1234!';

        cy.intercept('POST', '**/setup/Language').as('setupLanguage');
        cy.intercept('POST', /\/setup\/?$/).as('setupPost');

        cy.intercept('POST', '**/session/begin', (request) => {
            request.headers['accept-language'] = 'en-US,en;q=0.9';
        });

        // Setup wizard
        cy.visit('/setup/', {
            headers: { 'Accept-Language': 'en-US,en;q=0.9' },
        });

        cy.get('#LOCALE').select(locale);
        cy.wait('@setupLanguage');
        cy.get('#LOCALE').should('have.value', locale);
        cy.contains('h1', 'Instalar o ChurchCRM').should('be.visible');

        cy.get('#status-banner').should('not.have.class', 'status-checking');

        cy.get('#DB_SERVER_NAME').clear()
            .type(Cypress.testEnv('db.host') || 'database-new-system');
        cy.get('#DB_SERVER_PORT').clear()
            .type(String(Cypress.testEnv('db.port') || '3306'));
        cy.get('#DB_NAME').clear()
            .type(Cypress.testEnv('db.name') || 'churchcrm');
        cy.get('#DB_USER').clear()
            .type(Cypress.testEnv('db.user') || 'churchcrm');
        cy.get('#DB_PASSWORD').clear()
            .type(Cypress.testEnv('db.password') || 'changeme', { log: false });

        // Real installation
        cy.get('#submit-setup').should('be.enabled').click();

        cy.wait('@setupPost').should(({ request, response }) => {
            expect(request.body.LOCALE).to.eq(locale);
            expect(response.body.correct).to.eq(true);
        });

        cy.get('#setup-success', { timeout: 120000 }).should('be.visible');
        cy.contains('#setup-success h3', expected.settingsSaved).should('be.visible');
        cy.get('#continue-to-login').should('be.visible').click();

        // First sign-in
        cy.location('pathname').should('match', /\/session\/begin$/);
        cy.contains('.login-form-title', expected.loginTitle)
            .should('be.visible');

        cy.get('input[name=User]').type('admin');
        cy.get('input[name=Password]').type('changeme{enter}', { log: false });

        // Required password change
        cy.location('pathname').should('match', /\/account\/password$/);
        cy.contains('.login-card', expected.passwordRequired)
            .should('be.visible');

        cy.get('#OldPassword').type('changeme', { log: false });
        cy.get('#NewPassword1').type(newPassword, { log: false });
        cy.get('#NewPassword2').type(newPassword, { log: false });
        cy.get('#passwordChangeForm button[type=submit]').click();

        cy.location('pathname').should('match', /\/admin\/setup$/);
        cy.get('#setupLanguage').should('have.value', locale);

        cy.request('/admin/api/system/config/sSetupLocale')
            .its('body.value').should('eq', locale);

        // Church information
        cy.get('#startChurchSetup').click();
        cy.location('pathname').should('match', /\/admin\/system\/church-info$/);
        cy.contains('#church-info-form', 'Nome da igreja').should('be.visible');

        cy.get('#sChurchName').clear().type('Igreja de Teste');
        cy.get('#sChurchPhone').clear().type('(555) 123-4567');
        cy.get('#sChurchEmail').clear().type('info@testchurch.org');
        cy.get('#sChurchAddress').clear().type('123 Main Street');
        cy.get('#sChurchCity').clear().type('Springfield');
        cy.get('#sChurchState').siblings('.ts-wrapper').should('exist');
        cy.tomSelectByValue('#sChurchState', 'IL');
        cy.get('#sChurchZip').clear().type('62701');

        cy.get('#church-info-form button[type=submit]')
            .should('be.visible').click();

        // Data choice page
        cy.location('pathname').should('match', /\/admin\/setup$/);
        cy.contains(expected.churchSaved, { timeout: 30000 })
            .should('be.visible');
        cy.get('#setupChoiceImport').should('be.visible');
        cy.contains('#setupChoiceRestore .card-title',
            'Restaurar uma cópia de segurança').should('be.visible');
        cy.get('#importDemoDataSetup').should('be.visible');
    });
});
