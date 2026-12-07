describe('Admin Restore Database', () => {
    beforeEach(() => {
        cy.setupAdminSession();
    });

    it('should load the restore page', () => {
        cy.visit('/admin/system/restore');
        cy.contains('Restore Database').should('be.visible');
    });

    it('should display restore options and file upload', () => {
        cy.visit('/admin/system/restore');
        
        // Should have file input or restore interface
        cy.get('.card').should('exist');
    });

    for (const [context, path] of [
        ['standard', '/admin/system/restore'],
        ['onboarding', '/admin/system/restore?context=onboarding'],
    ]) {
        it(`warns about restoring member photos before file selection in the ${context} restore flow`, () => {
            cy.visit(path);
            cy.get('#restoreFile').should('have.value', '');
            cy.get('#photoRestoreWarning')
                .should('be.visible')
                .and('contain.text', 'use a full backup (.tar.gz) that includes the database and photo files')
                .and('contain.text', 'Member photos will no longer appear if you restore a SQL-only backup made before ChurchCRM changed how it names photo files.');
        });
    }

    it('should warn how to raise the limit when the selected file is too large', () => {
        cy.visit('/admin/system/restore');
        cy.get('#uploadLimitWarning').should('not.be.visible');
        // jQuery binds the page handlers asynchronously, possibly after the load event
        cy.get("#restoreFile").should(($input) => {
            const win = $input[0].ownerDocument.defaultView;
            expect(win.jQuery._data($input[0], "events")).to.have.property("change");
        });
        cy.window().then((win) => {
            win.CRM.maxUploadSizeBytes = '10';
        });
        cy.get('#restoreFile').selectFile(
            { contents: Cypress.Buffer.from('-- larger than ten bytes'), fileName: 'big.sql' },
            { force: true },
        );
        cy.get('#uploadLimitWarning').should('be.visible').and('contain', 'upload_max_filesize');
        cy.contains('#uploadLimitWarning a', 'How to restore a larger backup')
            .should('be.visible')
            .and('have.attr', 'href')
            .and('include', 'docs.churchcrm.io/administration/backup-restore')
            .and('include', 'backup-too-large');

        cy.get('#restoreFile').selectFile(
            { contents: Cypress.Buffer.from('--'), fileName: 'small.sql' },
            { force: true },
        );
        cy.get('#uploadLimitWarning').should('not.be.visible');
    });

    it('should show the standard warning card on the normal restore page', () => {
        cy.visit('/admin/system/restore');
        cy.contains('Important Warning').should('be.visible');
        cy.contains('CAUTION').should('be.visible');
    });

    it('should show the onboarding welcome card when context=onboarding', () => {
        cy.visit('/admin/system/restore?context=onboarding');
        cy.contains('Welcome Back!').should('be.visible');
        cy.contains("Let's restore your previous ChurchCRM data.").should('be.visible');
        // Standard warning should NOT appear
        cy.contains('Important Warning').should('not.exist');
    });

    it('should still show the file upload form in onboarding context', () => {
        cy.visit('/admin/system/restore?context=onboarding');
        cy.get('#dropzone').should('be.visible');
        cy.get('#restoreFile').should('exist');
        cy.get('#submitRestore').should('be.visible');
    });
});
