/// <reference types="cypress" />

/**
 * Canada demo gift group keys (#13712): one key per donor month, shared by that month's
 * fund rows, and a second import fills only a missing month. The single profile load in
 * the first test also covers the Canadian church country and the receipt register, so
 * no second spec loads the profile into the shared database ahead of this one.
 */
describe('02c - Canada demo gift group keys', () => {
    // Fraser gives to a second fund in even months; the first donor's December receipt is replaced.
    const FAMILY = 'Fraser';
    const MONTH = 4;
    const DEPOSIT_COMMENT = 'Demo Canadian offering';
    let familyId;

    const loadCanada = () =>
        cy
            .request({
                method: 'POST',
                url: '/admin/api/demo/load',
                body: { force: true, profile: 'canada' },
                timeout: 180000,
            })
            .then(({ status, body }) => {
                expect(status).to.eq(200);
                expect(body.success).to.eq(true);
                // A failed Canada import is reported as a warning while success stays true.
                const canadaWarnings = body.warnings.filter((warning) => warning.startsWith('Canada dataset import failed'));
                expect(canadaWarnings, 'Canada import warnings').to.deep.eq([]);
                return body.imported;
            });

    const demoDeposits = () =>
        cy
            .request('/api/deposits?fyid=0')
            .its('body.Deposits')
            .then((deposits) => deposits.filter((deposit) => deposit.Comment === DEPOSIT_COMMENT));

    const monthOf = (deposit) => Number(deposit.Date.slice(5, 7));

    // A deposit lists one row per group key, naming every fund in it.
    const giftGroupsByMonth = () =>
        demoDeposits().then((deposits) => {
            const months = {};
            deposits.forEach((deposit) => {
                cy.request(`/api/deposits/${deposit.Id}/payments`).then(({ body }) => {
                    const groups = body
                        .filter((row) => row.FamId === familyId)
                        .map((row) => ({ GroupKey: row.GroupKey, funds: row.FundName.split(', ').sort() }));
                    if (groups.length > 0) {
                        months[monthOf(deposit)] = groups;
                    }
                });
            });
            return cy.wrap(months);
        });

    const reopenDeposit = (deposit) =>
        cy.sessionCsrfToken().then((csrfToken) =>
            cy.request({
                method: 'POST',
                url: `/api/deposits/${deposit.Id}/reopen`,
                headers: { 'X-CSRF-Token': csrfToken },
                body: { reason: 'Removing one month to test the second import' },
            }),
        );

    const closeDeposit = (deposit) =>
        cy.request('POST', `/api/deposits/${deposit.Id}`, {
            depositType: deposit.Type,
            depositComment: deposit.Comment,
            depositDate: deposit.Date.slice(0, 10),
            depositClosed: true,
        });

    beforeEach(() => {
        cy.visit('/login');
        cy.get('input[name=User]').type('owner@testchurch.org');
        cy.get('input[name=Password]').type('OwnerP@ss1234!{enter}', { log: false });
        cy.expectStaffSignedIn({ timeout: 15000 });
    });

    it('loads the Canada profile', () => {
        loadCanada().then((imported) => {
            expect(imported.canadianFamilies).to.eq(10);
            expect(imported.receipts).to.eq(9);
            expect(imported.replacements).to.eq(1);
        });
        cy.request(`/api/families/search/${FAMILY}`)
            .its('body.Families')
            .should('have.length', 1)
            .then(([family]) => {
                familyId = family.Id;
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

    it("gives each month its own key, shared by that month's fund rows", () => {
        giftGroupsByMonth().then((months) => {
            expect(Object.keys(months).map(Number)).to.deep.eq([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12]);
            Object.entries(months).forEach(([month, groups]) => {
                expect(groups, `gift groups in month ${month}`).to.have.length(1);
            });
            const keys = Object.values(months).map(([group]) => group.GroupKey);
            expect(new Set(keys).size, 'distinct monthly keys').to.eq(12);
            expect(months[MONTH][0].funds).to.deep.eq(['General Fund', 'Missions & Outreach']);
        });
    });

    it('fills only the missing month on a second import', () => {
        giftGroupsByMonth().then((before) => {
            const [removed] = before[MONTH];
            demoDeposits().then((deposits) => {
                const deposit = deposits.find((row) => monthOf(row) === MONTH);
                // Payments on a closed deposit cannot be deleted.
                reopenDeposit(deposit);
                cy.request('DELETE', `/api/payments/${removed.GroupKey}`);
                closeDeposit(deposit);
            });
            giftGroupsByMonth().then((months) => expect(months[MONTH], `month ${MONTH} after the delete`).to.be.undefined);

            loadCanada().then((imported) => {
                expect(imported.canadianPayments).to.eq(removed.funds.length);
                expect(imported.receipts).to.eq(0);
                expect(imported.replacements).to.eq(0);
            });
            giftGroupsByMonth().should('deep.eq', before);
        });
    });
});
