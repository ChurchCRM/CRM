/// <reference types="cypress" />

/**
 * System Reset Tests (Step 10)
 * 
 * Tests the complete reset workflow:
 * 10. Do a system reset, login, ensure everything is blank
 * 
 * Prerequisites: Previous tests must have run (backup/restore completed)
 * 
 * After reset:
 * - All database tables are recreated
 * - Config.php persists (no setup wizard)
 * - The admin who ran the reset keeps their account and signs back in as the
 *   Owner with the password they already had; there are no default credentials
 */

describe('04 - System Reset', () => {
    // The Owner created by the wizard in spec 01. A reset keeps this account:
    // the admin who resets signs back in with the same password, as the Owner.
    const ownerCredentials = {
        username: 'owner@testchurch.org',
        password: 'OwnerP@ss1234!'
    };

    // Helper to manually login as the Owner
    const manualLogin = () => {
        cy.clearCookies();
        cy.clearLocalStorage();
        const password = ownerCredentials.password;
        cy.visit('/login');
        cy.get('input[name=User]', { timeout: 15000 }).type(ownerCredentials.username);
        cy.get('input[name=Password]').type(password, { log: false });
        cy.get('input[name=Password]').type('{enter}');
        // Signed in: a page with the user menu (the dashboard or Set Up Your Data).
        cy.get('a[href$="/session/end"]', { timeout: 30000 }).should('exist');
        cy.get('#UserBox, #PasswordBox').should('not.exist');

        // After a DB reset sChurchName is empty; fill in the minimum required fields so the
        // middleware stops redirecting and subsequent test navigation works normally.
        cy.url().then((url) => {
            if (url.includes('/admin/system/church-info')) {
                // Wait for page to fully load — country defaults to US and populates state dropdown
                cy.get('#sChurchCountry', { timeout: 10000 }).siblings('.ts-wrapper').should('exist');
                cy.get('#sChurchName').clear().type('Test Community Church');
                cy.get('#sChurchPhone').clear().type('(555) 123-4567');
                cy.get('#sChurchEmail').clear().type('info@testchurch.org');
                cy.get('#sChurchAddress').clear().type('123 Main Street');
                cy.get('#sChurchCity').clear().type('Springfield');
                // Country defaults to US — wait for state dropdown then verify value is set
                cy.get('#sChurchState', { timeout: 10000 }).siblings('.ts-wrapper').should('exist');
                cy.tomSelectByValue('#sChurchState', 'IL');
                cy.get('#sChurchState').should('have.value', 'IL');
                cy.get('#sChurchZip').clear().type('62701');
                cy.get('#church-info-form').submit();
                cy.location('pathname', { timeout: 10000 }).should('match', /\/admin\/setup$/);
            }
        });
    };

    describe('Step 10a: Navigate to Reset Page', () => {
        it('should display danger warning and reset card', () => {
            manualLogin();
            cy.visit('/admin/system/reset');

            // Danger banner at top — scope to the top warning banner so it
            // doesn't match hidden backup status alerts also in the DOM.
            cy.contains('.alert-danger', 'Destructive Operation', { timeout: 15000 })
                .should('be.visible');

            // Reset button should be disabled until user types RESET
            cy.get('#resetBtn').should('be.disabled');
        });

        it('should enable reset button after typing RESET', () => {
            manualLogin();
            cy.visit('/admin/system/reset');

            cy.get('#confirmInput', { timeout: 15000 }).type('RESET');
            cy.get('#resetBtn').should('not.be.disabled');
        });
    });

    describe('Step 10b: Perform System Reset', () => {
        it('should show host-password instructions when reset returns passwordConfiguredByHost true', () => {
            manualLogin();
            cy.visit('/admin/system/reset');
            cy.intercept('DELETE', '**/admin/api/database/reset', {
                statusCode: 200,
                body: {
                    success: true,
                    msg: 'The database has been cleared.',
                    dropped: 1,
                    defaultUsername: 'admin',
                    defaultPassword: null,
                    passwordConfiguredByHost: true,
                },
            }).as('resetDb');

            cy.get('#confirmInput', { timeout: 15000 }).type('RESET');
            cy.get('#resetBtn').should('not.be.disabled').click();
            cy.get('.bootbox .btn-danger', { timeout: 10000 }).should('be.visible').click();
            cy.wait('@resetDb');
            cy.get('.bootbox', { timeout: 15000 }).should('be.visible')
                .and('contain.text', 'admin')
                .and('contain.text', 'Use the admin password configured by your host.')
                .and('not.contain.text', 'changeme');
        });

        it('should reset the database via API', () => {
            manualLogin();

            // Navigate to the reset page BEFORE firing the destructive API call.
            // manualLogin() leaves the browser on /people/dashboard (or church-info),
            // which fires async widget XHRs (cart, familiesInCart,
            // deposits/dashboard, calendar counters, ...). If any are still
            // in-flight when /admin/api/database/reset invalidates the session
            // and wipes tables, they reject with unexpected payloads and
            // surface as "An unknown error has occurred: [object Object]"
            // unhandled rejections that fail the test — a pure race condition.
            //
            // The reset page is simple (one confirmation form, no DataTable,
            // no charts) — loading it replaces the dashboard, aborts any
            // pending dashboard XHRs, and gives the header cart-count refresh
            // time to complete before we fire the destructive call.
            cy.visit('/admin/system/reset');
            cy.contains('.alert-danger', 'Destructive Operation', { timeout: 15000 })
                .should('be.visible');
            cy.get('#resetBtn').should('be.disabled');

            // Browser is now idle on a static page. Perform reset via API.
            cy.request({
                method: 'DELETE',
                url: '/admin/api/database/reset',
                timeout: 60000
            }).then((response) => {
                expect(response.status).to.equal(200);
                expect(response.body).to.have.property('success', true);
                expect(response.body).to.have.property('msg');
                expect(response.body).to.have.property('signInUserName', ownerCredentials.username);

                cy.log('Database reset successful');
            });
        });
    });
});

// Post-reset verification (Steps 10c / 10d / 10e) lives in
// 05-post-reset-verification.spec.js so Cypress tears down the browser context
// between the destructive reset and the verification steps. This eliminates
// any possibility of lingering XHRs from the pre-reset session interacting
// with the freshly-wiped database.
