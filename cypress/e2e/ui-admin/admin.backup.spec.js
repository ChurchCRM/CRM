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
