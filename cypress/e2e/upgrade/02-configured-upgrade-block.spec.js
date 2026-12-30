describe('Upgrade on a configured database below the minimum', () => {
    before(() => {
        cy.rememberTestEnv(['UPGRADE_BLOCK_DETECTED_VERSION']);
    });

    it('shows the upgrade block before writing version history or progress', () => {
        // The block message names the detected version. It defaults to the
        // MySQL 5.7 stop of the tier journey; the MariaDB lane passes its
        // own (CYPRESS_UPGRADE_BLOCK_DETECTED_VERSION=MariaDB 10.5).
        const detectedVersion = Cypress.testEnv('UPGRADE_BLOCK_DETECTED_VERSION') || 'MySQL 5.7';
        cy.visit('/', { headers: { 'Accept-Language': 'en-US,en;q=0.9' } });
        cy.location('pathname').should('eq', '/external/system/db-upgrade');
        cy.get('#db-version-block')
            .should('be.visible')
            .and('contain.text', detectedVersion)
            .and('contain.text', 'MySQL 8.0')
            .and('contain.text', 'MariaDB 10.6')
            .and('contain.text', 'ChurchCRM left the database unchanged.');
        // Unauthenticated visitors must not see ChurchCRM/DB versions or server info in the report link.
        cy.contains('Current DB Version').should('not.exist');
        cy.contains('Installed Software Version').should('not.exist');
        cy.contains('a', 'Report Issue')
            .should('have.attr', 'href')
            .and('not.include', 'ChurchCRM%20Version')
            .and('not.include', 'PHP%20Version')
            .and('not.include', encodeURIComponent(detectedVersion));

        cy.dbQuery('SELECT ver_version FROM version_ver').then(({ error, rows }) => {
            expect(error).to.be.null;
            expect(rows).to.deep.equal([{ ver_version: '1.3.1' }]);
        });
        cy.dbQuery(
            'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            ['database_upgrade_progress'],
        ).then(({ error, rows }) => {
            expect(error).to.be.null;
            expect(rows).to.be.empty;
        });
    });
});
