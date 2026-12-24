const TRIGGER = 'family_cyrillic';

const triggers = () =>
    cy.dbQuery('SELECT TRIGGER_NAME, CHARACTER_SET_CLIENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = ?', [TRIGGER]).its('rows');

const succeeds = ({ error }) => expect(error).to.equal(null);

const dropTrigger = () => cy.dbQuery(`DROP TRIGGER IF EXISTS \`${TRIGGER}\``).then(succeeds);

const sqlBackup = () =>
    cy.request({ method: 'POST', url: '/admin/api/database/backup', body: { BackupType: 2 }, timeout: 60000 }).then((response) => {
        const backupName = response.body.BackupDownloadFileName.replace(/^.*[\\/]/, '');
        return cy.sessionCsrfToken().then((csrfToken) =>
            cy
                .request({
                    method: 'POST',
                    url: `/admin/api/database/download/${backupName}`,
                    form: true,
                    body: { csrf_token: csrfToken },
                    encoding: 'binary',
                    timeout: 60000,
                })
                .then((download) => Cypress.Buffer.from(download.body, 'binary')),
        );
    });

describe('Admin Restore Database with a custom trigger', () => {
    beforeEach(() => {
        cy.setupAdminSession();
        dropTrigger();
    });

    afterEach(() => {
        dropTrigger();
    });

    it('names a live trigger created with cp1251 and leaves the database as it was', () => {
        cy.request('/api/deposits').its('body.Deposits').should('be.an', 'array').and('not.be.empty').as('depositsBefore', { type: 'static' });
        sqlBackup().as('backup', { type: 'static' });
        cy.dbQuery(
            `CREATE TRIGGER \`${TRIGGER}\` BEFORE UPDATE ON \`family_fam\` FOR EACH ROW SET NEW.\`fam_City\` = IF(NEW.\`fam_City\` = 'Киев', 'Kyiv', NEW.\`fam_City\`)`,
            [],
            { charset: 'cp1251_general_ci' },
        ).then(succeeds);
        triggers().should('deep.equal', [{ TRIGGER_NAME: TRIGGER, CHARACTER_SET_CLIENT: 'cp1251' }]);

        cy.freshAdminFormLogin();
        cy.visit('/admin/system/restore');
        cy.get('#dropzone').should(($dropzone) => {
            const win = $dropzone[0].ownerDocument.defaultView;
            expect(win.jQuery._data($dropzone[0], 'events')).to.have.property('drop');
        });
        cy.get('@backup').then((backup) => {
            cy.get('#dropzone').selectFile({ contents: backup, fileName: 'Church Backup.sql' }, { action: 'drag-drop' });
        });
        cy.get('#submitRestore').click();
        cy.get('#errorMessage', { timeout: 60000 })
            .should('be.visible')
            .and('contain', `"${TRIGGER}"`)
            .and('contain', 'character set cp1251')
            .and('contain', 'The cause is this database, not the backup file.')
            .and('contain', 'The database was not changed.')
            .find('*')
            .should('not.exist');

        triggers().should('deep.equal', [{ TRIGGER_NAME: TRIGGER, CHARACTER_SET_CLIENT: 'cp1251' }]);
        cy.get('@depositsBefore').then((depositsBefore) => {
            cy.request('/api/deposits').its('body.Deposits').should('deep.equal', depositsBefore);
        });
    });
});
