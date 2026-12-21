/// <reference types="cypress" />

describe('02b - Canada demo profile', () => {
    const loginAsAdmin = () => {
        cy.visit('/login');
        cy.get('input[name=User]').type('admin');
        cy.get('input[name=Password]').type('changeme{enter}');
        cy.expectStaffSignedIn({ timeout: 15000 });
    };

    beforeEach(() => {
        loginAsAdmin();
    });

    it('loads the Canada profile with receipts and one replacement', () => {
        cy.request({
            method: 'POST',
            url: '/admin/api/demo/load',
            body: { force: true, profile: 'canada' },
            timeout: 180000,
        }).then(({ status, body }) => {
            expect(status).to.eq(200);
            expect(body.success).to.eq(true);
            expect(body.warnings, 'import warnings').to.deep.eq([]);
            expect(body.imported.canadianFamilies).to.eq(10);
            expect(body.imported.receipts).to.eq(10);
            expect(body.imported.replacements).to.eq(1);
        });
    });

    it('configures the Canadian church and lists the receipts in the register', () => {
        cy.request('/admin/api/system/config/sChurchCountry')
            .its('body.value').should('eq', 'Canada');
        cy.request('/finance/receipts').its('body').then((html) => {
            expect(html).to.contain('Maple Grove Community Church');
            expect(html).to.contain('Replaced by');
        });
    });
});
