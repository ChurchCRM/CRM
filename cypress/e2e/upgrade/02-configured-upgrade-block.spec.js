describe('Upgrade on a configured database below the minimum', () => {
    it('shows the upgrade block before writing version history or progress', () => {
        cy.visit('/', { headers: { 'Accept-Language': 'en-US,en;q=0.9' } });
        cy.location('pathname').should('eq', '/external/system/db-upgrade');
        cy.get('#db-version-block')
            .should('be.visible')
            .and('contain.text', 'MySQL 5.7')
            .and('contain.text', 'MySQL 8.0')
            .and('contain.text', 'MariaDB 10.6')
            .and('contain.text', 'ChurchCRM left the database unchanged.');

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
