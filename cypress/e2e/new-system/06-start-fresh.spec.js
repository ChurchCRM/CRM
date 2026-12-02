/// <reference types="cypress" />

/**
 * A first-time admin explores the demo data, backs it up, starts fresh, then takes the
 * Restore a Backup path from the Setup Dashboard.
 * Runs after 05, which leaves a clean install with admin / changeme and church info saved.
 * Start Fresh returns it to a new install: default password, no church name.
 */

describe('06 - Explore demo data, start fresh, restore a backup', () => {
    const username = 'admin';
    const newPassword = 'Cypress@01!';
    let backupFile;

    // Start Fresh (and Restore) return to /session/begin as soon as the
    // redirect lands, but the fresh schema reinstall can still be settling:
    // on master run 46314343538 the first GET /session/begin after
    // start-fresh answered 500 for about a second (concurrent requests raced
    // the Bootstrapper's reinstall) and 200 immediately after. cy.visit()
    // treats that 500 as a hard failure, so poll until the page answers 200
    // before visiting it.
    const waitForSignInPage = (attempt = 1) => {
        cy.request({ url: '/session/begin', failOnStatusCode: false }).then((resp) => {
            if (resp.status !== 200) {
                expect(attempt, 'sign-in page still not ready after 30 polls').to.be.lessThan(30);
                cy.wait(1000);
                waitForSignInPage(attempt + 1);
            }
        });
    };

    const signIn = (password) => {
        cy.clearCookies();
        waitForSignInPage();
        cy.visit('/session/begin');
        cy.get('input[name=User]', { timeout: 15000 }).type(username);
        cy.get('input[name=Password]').type(`${password}{enter}`);
    };

    it('imports the demo data from the Setup Dashboard, backs it up, and starts fresh from the demo banner', () => {
        signIn('changeme');
        cy.location('pathname', { timeout: 30000 }).should('match', /\/admin\/setup$/);

        cy.get('#importDemoDataSetup').click();
        cy.get('#demoImportConfirmBtn').click();
        cy.location('pathname', { timeout: 120000 }).should('match', /\/people\/dashboard$/);
        cy.request('/api/families/latest').its('body.families').should('have.length.greaterThan', 0);

        // 0 = gzipped SQL: the plain SQL backup of the expanded demo data (#12207)
        // is ~5.3 MB, over the restore page's 2 MB upload limit, so a plain SQL
        // backup can no longer be restored through the page.
        cy.request({ method: 'POST', url: '/admin/api/database/backup', body: { BackupType: 0 }, timeout: 60000 }).then(({ body }) => {
            const name = body.BackupDownloadFileName.replace(/^.*[\\/]/, '');
            backupFile = `${Cypress.config('downloadsFolder')}/${name}`;
            cy.sessionCsrfToken().then((csrfToken) =>
                cy.request({
                    method: 'POST',
                    url: `/admin/api/database/download/${name}`,
                    form: true,
                    body: { csrf_token: csrfToken },
                    encoding: 'binary',
                    timeout: 30000,
                }).then((download) => cy.writeFile(backupFile, download.body, 'binary')),
            );
        });

        cy.visit('/people/dashboard');
        cy.get('#notificationCenterMenu').click();
        cy.get('[data-notification-id="demo-mode"] .js-start-fresh').click();
        cy.get('.bootbox .btn-danger').click();
        cy.get('.bootbox', { timeout: 60000 }).should('contain.text', 'Listo para su iglesia');
        cy.get('.bootbox .btn-primary').click();
        cy.location('pathname', { timeout: 30000 }).should('match', /\/session\/begin$/);
    });

    it('leaves a clean production install in setup mode', () => {
        signIn('changeme');
        cy.location('pathname', { timeout: 30000 }).should('match', /\/account\/password$/);
        cy.get('#OldPassword').type('changeme');
        cy.get('#NewPassword1').type(newPassword);
        cy.get('#NewPassword2').type(newPassword);
        cy.get('button[type=submit]').click();

        cy.location('pathname', { timeout: 15000 }).should('match', /\/admin\/setup$/);
        cy.get('[data-notification-id="demo-mode"]').should('not.exist');
        cy.get('#sidebar').should('not.exist');
        cy.get('#setupChoiceDemo #importDemoDataSetup').should('be.visible');

        cy.request('/admin/api/system/config/sInstallDataProfile').its('body.value').should('eq', 'production');
        cy.request('/admin/api/system/config/sChurchName').its('body.value').should('eq', '');
        cy.request('/admin/api/system/config/sTelemetryLevel').its('body.value').should('eq', 'default');
        cy.request('/api/persons/latest').its('body.people').should('have.length.lessThan', 2);
        cy.request('/api/families/latest').its('body.families').should('have.length', 0);
        cy.request('/api/groups/').its('body').should('have.length', 0);
        cy.request('/api/deposits').its('body.Deposits').should('have.length', 0);
    });

    it('restores the demo backup from the Setup Dashboard', () => {
        signIn(newPassword);
        cy.location('pathname', { timeout: 30000 }).should('match', /\/admin\/setup$/);
        cy.get('#setupChoiceRestore a').click();
        cy.location('pathname').should('match', /\/admin\/system\/restore$/);

        cy.get('#restoreFile').selectFile(backupFile, { force: true });
        cy.get('#submitRestore').click();
        cy.get('#restoreSuccessModal', { timeout: 120000 }).should('be.visible');
        cy.location('pathname', { timeout: 30000 }).should('match', /\/session\/begin$/);

        signIn('changeme');
        cy.get('[data-notification-id="demo-mode"]', { timeout: 30000 }).should('exist');
        cy.request('/admin/api/system/config/sChurchName').its('body.value').should('eq', 'Main St. Cathedral');
        cy.request('/api/families/latest').its('body.families').should('have.length.greaterThan', 0);
    });
});
