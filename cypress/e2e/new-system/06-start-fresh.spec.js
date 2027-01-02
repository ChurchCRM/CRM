/// <reference types="cypress" />

/**
 * The Owner explores the demo data, backs it up, starts fresh, then takes the
 * Restore a Backup path from the Setup Dashboard.
 * Runs after 05, which leaves a clean install with the Owner's account and church info saved.
 * Start Fresh returns it to a new install: the Owner keeps their account, no church name.
 */

describe('06 - Explore demo data, start fresh, restore a backup', () => {
    beforeEach(() => {
        cy.intercept('POST', '**/session/begin', (request) => {
            request.headers['accept-language'] = '*';
        });
    });

    const username = 'owner@testchurch.org';
    const ownerPassword = 'OwnerP@ss1234!';
    let backupFile;

    // The page may be the getting-ready 503, which reloads itself until the rebuild is done.
    const signIn = (password) => {
        cy.clearCookies();
        cy.task('rebuild:resume');
        cy.waitUntilAppReady();
        cy.visit('/session/begin');
        cy.get('input[name=User]', { timeout: 60000 }).type(username);
        cy.get('input[name=Password]').type(`${password}{enter}`);
    };

    const expectGettingReady = () => {
        cy.request({ url: '/session/begin', failOnStatusCode: false, timeout: 15000 }).then((response) => {
            expect(response.status).to.eq(503);
            expect(response.headers).to.have.property('retry-after', '5');
            expect(response.body).to.contain('ChurchCRM is getting ready');
            expect(response.body).to.contain('http-equiv="refresh"');
        });
    };

    afterEach(() => {
        cy.task('rebuild:resume');
        cy.task('demoImport:restoreFinance');
    });

    it('keeps member sign-in off when the Owner retries the demo giving import', () => {
        signIn(ownerPassword);
        cy.location('pathname', { timeout: 30000 }).should('match', /\/admin\/setup$/);

        cy.task('demoImport:hideFinance');
        cy.intercept({ method: 'POST', url: '**/admin/api/demo/load', times: 1 }).as('initialDemoImport');
        cy.get('#importDemoDataSetup').click();
        cy.get('#demoImportConfirmBtn').click();
        cy.wait('@initialDemoImport', { responseTimeout: 300000 }).then(({ response }) => {
            expect(response.statusCode).to.eq(200);
            expect(response.body).to.include({ success: true, givingFailed: true });
        });
        cy.task('demoImport:restoreFinance');
        cy.get('#demoGivingFailed').should('be.visible');
        cy.get('#tryMemberPortal').should('be.visible');

        cy.request('POST', '/admin/api/system/config/bMemberSignIn', { value: '0' });
        cy.visit('/admin/setup');
        cy.intercept('POST', '**/admin/api/demo/load').as('retryDemoGiving');
        cy.get('#retryDemoGiving').click();
        cy.wait('@retryDemoGiving', { responseTimeout: 300000 }).then(({ request, response }) => {
            expect(request.body.force).to.eq(false);
            expect(response.statusCode).to.eq(200);
            expect(response.body).to.include({ success: true, givingFailed: false });
            expect(response.body.imported.payments).to.be.greaterThan(0);
            expect(response.body.imported.people).to.eq(0);
        });
        cy.request('/admin/api/system/config/bMemberSignIn').its('body.value').should('eq', '0');
        cy.request('/portal/login').its('body').should('not.contain', 'portalDemoSignInForm');
        cy.visit('/admin/setup');
        cy.get('#retryDemoGiving').should('not.exist');
        cy.get('#tryMemberPortal').should('not.exist');
    });

    it('backs up the demo data and starts fresh from the demo banner', () => {
        signIn(ownerPassword);
        cy.visit('/admin/setup');
        cy.get('#keepExploring').click();
        cy.location('pathname').should('match', /\/people\/dashboard$/);
        cy.request('/api/families/latest').its('body.families').should('have.length.greaterThan', 0);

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
        cy.task('rebuild:stall');
        cy.get('.bootbox .btn-danger').click();
        cy.task('rebuild:waitUntilStarted');
        expectGettingReady();
        cy.task('rebuild:resume');
        cy.get('.bootbox', { timeout: 60000 }).should('contain.text', 'Listo para su iglesia');
        cy.get('.bootbox .btn-primary').click();
        cy.location('pathname', { timeout: 30000 }).should('match', /\/session\/begin$/);
    });

    it('continues to the requested page on its own once the rebuild is done', () => {
        cy.clearCookies();
        cy.task('rebuild:hold');
        cy.visit('/session/begin', { failOnStatusCode: false });
        cy.contains('#getting-ready h1', 'ChurchCRM is getting ready').should('be.visible');
        cy.get('input[name=User]').should('not.exist');

        cy.task('rebuild:resume');
        cy.get('input[name=User]', { timeout: 30000 }).should('be.visible');
        cy.location('pathname').should('match', /\/session\/begin$/);
    });

    it('leaves a clean production install in setup mode', () => {
        // Start Fresh kept the Owner's account and password: no forced change.
        signIn(ownerPassword);
        cy.location('pathname', { timeout: 15000 }).should('match', /\/admin\/setup$/);
        cy.get('[data-notification-id="demo-mode"]').should('not.exist');
        cy.get('#setupState').should('have.attr', 'data-state', 'new');
        cy.get('#setupChoiceDemo #importDemoDataSetup').should('be.visible');
        cy.get('#setupChoiceDemo #importDemoDataSetup').click();
        cy.get('#demoImportModal').should('be.visible').and('contain.text', 'PostHog');
        cy.get('#demoImportCancelBtn').should('be.focused').click();
        cy.get('#demoImportModal').should('not.be.visible');

        cy.request('/admin/api/system/config/sInstallDataProfile').its('body.value').should('eq', 'production');
        cy.request('/admin/api/system/config/sChurchName').its('body.value').should('eq', '');
        cy.request('/admin/api/system/config/sTelemetryLevel').its('body.value').should('eq', '');
        cy.request('/api/persons/latest').its('body.people').should('have.length.lessThan', 2);
        cy.request('/api/families/latest').its('body.families').should('have.length', 0);
        cy.request('/api/groups/').its('body').should('have.length', 0);
        cy.request('/api/deposits?fyid=0').its('body.Deposits').should('have.length', 0);
    });

    it('stays signed in when a ChurchInfo backup is damaged so another file can be chosen', () => {
        signIn(ownerPassword);
        cy.location('pathname', { timeout: 30000 }).should('match', /\/admin\/setup$/);
        cy.get('#moveFromChurchInfo').click();
        cy.location('search').should('eq', '?context=churchinfo');

        // A gzip member with its trailer cut off. The header is intact, so the upload is
        // accepted, and decompress fails before the schema is dropped.
        // Do not cy.intercept this POST. Cypress rewrites an intercepted multipart body,
        // and bytes at or above 0x80 become the UTF-8 replacement character. The gzip
        // magic is then gone, and PHP rejects the file as application/octet-stream.
        const damaged = 'cypress/fixtures/upgrade/damaged.sql.gz';

        const uploadDamaged = () => {
            cy.window().then((win) => {
                const completed = new Promise((resolve) => {
                    const onComplete = (_event, xhr, settings) => {
                        if (!String(settings.url).includes('/database/restore/churchinfo')) {
                            return;
                        }
                        win.$(win.document).off('ajaxComplete', onComplete);
                        // Resolve with a plain snapshot, not the jqXHR itself: a jqXHR is a
                        // thenable, so the promise would adopt its rejected state and cy.wrap
                        // would fail this test with the jqXHR as the thrown object, even though
                        // the page handled the 500 correctly.
                        resolve({ status: xhr.status, responseJSON: xhr.responseJSON });
                    };
                    // win.document, not document: the bare name is the Cypress runner
                    // document, and the app's jQuery fires ajaxComplete on its own.
                    win.$(win.document).on('ajaxComplete', onComplete);
                });
                cy.get('#restoreFile').selectFile(damaged, { force: true });
                cy.get('#submitRestore').click();
                cy.wrap(completed, { timeout: 30000 }).then((xhr) => {
                    expect(xhr.status).to.eq(500);
                    expect(xhr.responseJSON.signIn).to.equal(undefined);
                });
            });
            cy.get('#statusError').should('be.visible');
            cy.get('#errorMessage').invoke('text').should('match', /dañado o incompleto|damaged or incomplete/);
            cy.get('#submitRestore').should('not.be.disabled');
            cy.location('search').should('eq', '?context=churchinfo');
        };

        uploadDamaged();
        uploadDamaged();

        cy.visit('/admin/setup');
        cy.location('pathname').should('match', /\/admin\/setup$/);
        cy.get('#moveFromChurchInfo').should('be.visible');
    });

    it('restores the demo backup from the Setup Dashboard', () => {
        signIn(ownerPassword);
        cy.location('pathname', { timeout: 30000 }).should('match', /\/admin\/setup$/);
        cy.get('#restoreBackupSetup').click();
        cy.location('pathname').should('match', /\/admin\/system\/restore$/);

        cy.get('#restoreFile').selectFile(backupFile, { force: true });
        cy.task('rebuild:stall');
        cy.get('#submitRestore').click();
        cy.task('rebuild:waitUntilStarted');
        expectGettingReady();
        cy.task('rebuild:resume');
        cy.get('#restoreSuccessModal', { timeout: 120000 }).should('be.visible');
        cy.location('pathname', { timeout: 30000 }).should('match', /\/session\/begin$/);

        signIn(ownerPassword);
        cy.get('[data-notification-id="demo-mode"]', { timeout: 30000 }).should('exist');
        cy.request('/admin/api/system/config/sChurchName').its('body.value').should('eq', 'Main St. Cathedral');
        cy.request('/api/families/latest').its('body.families').should('have.length.greaterThan', 0);
    });

    it('moves a ChurchInfo backup through setup and shows the upgraded counts', () => {
        // The upgrade page reloads once per migration file. ChurchInfo 1.3.1 takes more
        // than Cypress's default of 20 loads of the same address.
        Cypress.config('redirectionLimit', 100);

        signIn(ownerPassword);
        cy.get('[data-notification-id="demo-mode"]').should('exist');
        cy.visit('/admin/setup');
        cy.get('#moveFromChurchInfo').should('not.exist');
        cy.visit('/admin/system/restore?context=churchinfo');
        cy.location('pathname').should('match', /\/admin\/setup$/);
        cy.sessionCsrfToken().then((csrfToken) => {
            cy.request({
                method: 'POST',
                url: '/admin/api/database/restore/churchinfo',
                headers: { Accept: 'application/json' },
                body: { csrf_token: csrfToken },
                failOnStatusCode: false,
            }).its('status').should('eq', 409);
        });

        cy.get('#setupChoiceDemo .js-start-fresh').click();
        cy.get('.bootbox .btn-danger').click();
        cy.get('.bootbox .btn-primary', { timeout: 60000 }).click();
        cy.location('pathname', { timeout: 30000 }).should('match', /\/session\/begin$/);

        signIn(ownerPassword);
        cy.location('pathname', { timeout: 30000 }).should('match', /\/admin\/setup$/);

        cy.get('#moveFromChurchInfo').click();
        cy.location('search').should('eq', '?context=churchinfo');
        cy.get('#restoreFile').selectFile('cypress/fixtures/upgrade/churchinfo-1.3.1.sql', { force: true });
        cy.get('#submitRestore').click();

        cy.get('#churchInfoMoveCounts', { timeout: 240000 }).should('be.visible').within(() => {
            cy.get('[data-count="families"]').should('have.text', '0');
            cy.get('[data-count="people"]').should('have.text', '1');
            cy.get('[data-count="givingRecords"]').should('have.text', '0');
        });
        cy.get('#churchInfoMoveSignIn').click();
        cy.get('input[name=User]').type('Admin');
        cy.get('input[name=Password]').type('churchinfoadmin{enter}');
        cy.location('pathname', { timeout: 30000 }).should('match', /\/account\/password$/);
        cy.get('#OldPassword').type('churchinfoadmin');
        cy.get('#NewPassword1').type('Cypress@01!');
        cy.get('#NewPassword2').type('Cypress@01!');
        cy.get('button[type=submit]').click();

        cy.expectStaffSignedIn({ timeout: 30000 });
        cy.request('/admin/api/system/config/sChurchName').its('body.value').should('eq', 'Some Church');
        cy.request('/api/person/1').its('body.FirstName').should('eq', 'ChurchInfo');
    });
});
