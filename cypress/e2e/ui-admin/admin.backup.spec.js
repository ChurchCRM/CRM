import { giveAdminWithoutBackup, removeAdminWithoutBackup } from '../../support/backup-permission-fixtures';

describe('Admin Backup Database', () => {
    beforeEach(() => {
        cy.setupAdminSession();
    });

    it('should load the backup page', () => {
        cy.visit('/admin/system/backup');
        cy.contains('Back Up Database').should('be.visible');
    });

    it('should display backup options', () => {
        cy.visit('/admin/system/backup');
        
        // Should have backup type selection
        cy.get('select, input[type="radio"], .btn-group').should('exist');
    });

    it('should compress a database-only backup by default', () => {
        cy.visit('/admin/system/backup');
        cy.get('#archiveType0').should('be.checked');
        cy.get('#doBackup').click();
        cy.get('#downloadbutton', { timeout: 60000 }).should('contain', '.sql.gz');
    });

    [true, false].forEach((exceeds) => {
        it(`should ${exceeds ? '' : 'not '}warn when the backup ${exceeds ? 'exceeds' : 'fits'} the upload limit`, () => {
            cy.intercept('POST', '**/admin/api/database/backup', {
                BackupDownloadFileName: 'Church.sql.gz',
                ExceedsUploadLimit: exceeds,
            });
            cy.visit('/admin/system/backup');
            cy.get('#doBackup').click();
            cy.get('#downloadbutton').should('be.visible');
            cy.get('#uploadLimitWarning').should(exceeds ? 'be.visible' : 'not.be.visible');
        });
    });
});

describe('Backup and restore need their own permission', () => {
    const STAFF = 'zero-permission-staff';
    const STAFF_ID = 901;
    const PLUGIN = '/plugins/api/plugins/external-backup';
    const pageRefused = (url) =>
        cy.request({ url, followRedirect: false, failOnStatusCode: false }).then(({ status, headers }) => {
            expect(status, url).to.eq(302);
            expect(headers.location, url).to.contain('/system/access-denied');
        });
    const apiRefused = (url) =>
        cy.request({ method: 'POST', url, failOnStatusCode: false }).then(({ status, body }) => {
            expect(status, url).to.eq(403);
            expect(body.message, url).to.eq('User must be an Admin');
        });

    before(() => {
        giveAdminWithoutBackup(STAFF_ID);
        cy.setupAdminSession();
        cy.request({ method: 'POST', url: `${PLUGIN}/enable`, headers: { 'Content-Type': 'application/json' } });
    });
    after(() => {
        removeAdminWithoutBackup();
        cy.setupAdminSession();
        cy.request({ method: 'POST', url: `${PLUGIN}/disable`, headers: { 'Content-Type': 'application/json' }, failOnStatusCode: false });
    });

    it('refuses the backup and restore pages and API to an administrator without it', () => {
        cy.setupPersonaSession(STAFF);
        pageRefused('/admin/system/backup');
        pageRefused('/admin/system/restore');
        pageRefused('/admin/system/restore?context=churchinfo');
        for (const path of ['backup', 'backupRemote', 'restore', 'restore/churchinfo', 'download/ChurchCRM.sql.gz']) {
            apiRefused(`/admin/api/database/${path}`);
        }
        apiRefused('/plugins/external-backup/api/backup');
    });

    it('shows that administrator no backup or restore links', () => {
        cy.setupPersonaSession(STAFF);
        cy.visit('/admin/');
        cy.contains('System Logs').should('be.visible');
        cy.get('a[href$="/admin/system/backup"], a[href*="/admin/system/restore"]').should('not.exist');
        cy.visit('/admin/import');
        cy.get('#importBackup').should('not.exist');
        cy.visit('/admin/export');
        cy.get('a[href$="/admin/system/backup"]').should('not.exist');
        cy.visit('/admin/setup');
        cy.get('#stepBackup').should('not.exist');
    });
});
