const TRIGGER = 'family_cyrillic';

const succeeds = ({ error }) => expect(error).to.equal(null);

const triggers = () =>
    cy
        .dbQuery('SELECT TRIGGER_NAME, CHARACTER_SET_CLIENT, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = ?', [TRIGGER])
        .its('rows');

const familyChecksum = () => cy.dbQuery('CHECKSUM TABLE family_fam').its('rows.0.Checksum');

const dropTrigger = () => cy.dbQuery(`DROP TRIGGER IF EXISTS \`${TRIGGER}\``).then(succeeds);

describe('Admin Restore Database with a custom trigger', () => {
    beforeEach(() => {
        cy.setupAdminSession();
        dropTrigger();
    });

    afterEach(() => {
        dropTrigger();
    });

    it('names a live trigger created with cp1251 and leaves the database as it was', () => {
        cy.dbQuery(
            `CREATE TRIGGER \`${TRIGGER}\` BEFORE UPDATE ON \`family_fam\` FOR EACH ROW SET NEW.\`fam_City\` = IF(NEW.\`fam_City\` = 'Киев', 'Kyiv', NEW.\`fam_City\`)`,
            [],
            { charset: 'cp1251_general_ci' },
        ).then(succeeds);
        triggers()
            .should('have.length', 1)
            .and((rows) => expect(rows[0].CHARACTER_SET_CLIENT).to.equal('cp1251'))
            .as('triggerBefore', { type: 'static' });
        familyChecksum().as('familiesBefore', { type: 'static' });
        cy.request('/api/deposits?fyid=0').its('body.Deposits').should('be.an', 'array').and('not.be.empty').as('depositsBefore', { type: 'static' });

        // A file that fails to load: if the trigger check ever let the restore start, the import would roll back.
        cy.freshAdminFormLogin();
        cy.visit('/admin/system/restore');
        cy.get('#dropzone').should(($dropzone) => {
            const win = $dropzone[0].ownerDocument.defaultView;
            expect(win.jQuery._data($dropzone[0], 'events')).to.have.property('drop');
        });
        cy.get('#dropzone').selectFile({ contents: Cypress.Buffer.from('CREATE this is not a dump;\n'), fileName: 'Church Backup.sql' }, { action: 'drag-drop' });
        cy.get('#submitRestore').click();
        cy.get('#errorMessage', { timeout: 60000 })
            .should('be.visible')
            .and('contain', `"${TRIGGER}"`)
            .and('contain', 'character set cp1251')
            .and('contain', 'The cause is this database, not the backup file.')
            .and('contain', 'The database was not changed.')
            .find('*')
            .should('not.exist');

        cy.get('@triggerBefore').then((triggerBefore) => triggers().should('deep.equal', triggerBefore));
        cy.get('@familiesBefore').then((familiesBefore) => familyChecksum().should('equal', familiesBefore));
        cy.get('@depositsBefore').then((depositsBefore) => {
            cy.request('/api/deposits?fyid=0').its('body.Deposits').should('deep.equal', depositsBefore);
        });
    });
});
