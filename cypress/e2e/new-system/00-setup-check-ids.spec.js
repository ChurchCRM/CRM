/// <reference types="cypress" />

/**
 * Setup checks keyed by a fixed id (#13265)
 *
 * Check names are translated, so the wizard's rows and the failed-check report use
 * each check's Id. Runs against the throwaway setup copy (isolatedSetup:* tasks in
 * cypress/configs/new-system.config.ts) so it also runs on an installed stack.
 */
describe('00 - Setup checks keyed by a fixed id', () => {
    let root = '';

    const setupPath = (path = '') => `/${root}/setup/${path}`;
    const ids = (checks) => checks.map((check) => check.Id);

    before(() => {
        cy.task('isolatedSetup:create').then((dir) => {
            root = dir;
        });
    });

    after(() => {
        cy.task('isolatedSetup:remove');
    });

    it('reports the same check ids in every language, under translated names', () => {
        ['SystemPrerequisiteCheck', 'SystemFilesystemCheck'].forEach((check) => {
            cy.request(setupPath(check)).then(({ body: english }) => {
                cy.request(setupPath(`${check}?locale=es_MX`)).then(({ body: spanish }) => {
                    expect(ids(english), check).to.have.length.greaterThan(0);
                    expect(ids(spanish), check).to.deep.equal(ids(english));
                    expect(new Set(ids(english)).size, `${check} ids are unique`).to.eq(english.length);
                });
            });
        });

        cy.request(setupPath('SystemFilesystemCheck?locale=es_MX')).then(({ body }) => {
            expect(body.find((check) => check.Id === 'images-family-writable').Name).to.eq(
                'La carpeta Images/Family tiene permisos de escritura',
            );
        });
    });

    it('keeps two checks apart when their labels share the same ASCII letters', () => {
        cy.intercept('GET', `**/${root}/setup/SystemPrerequisiteCheck*`, {
            body: [
                { Id: 'first-check', Name: 'Prüfung', Satisfied: true, Soft: false },
                { Id: 'second-check', Name: 'Prfung', Satisfied: false, Soft: false },
            ],
        });
        cy.intercept('GET', `**/${root}/setup/SystemIntegrityCheck*`, { status: 'success', files: [] });

        cy.visit(setupPath());
        cy.get('#server-details').should('have.class', 'show');
        cy.get('#php-first-check').should('be.visible').within(() => {
            cy.get('td').first().should('have.text', 'Prüfung');
            cy.get('td').last().should('have.class', 'text-success');
        });
        cy.get('#php-second-check').should('be.visible').within(() => {
            cy.get('td').first().should('have.text', 'Prfung');
            cy.get('td').last().should('have.class', 'text-danger');
        });
    });
});
