describe('Custom Links Plugin UI - Security & Functionality', () => {
    before(() => {
        // Enable the custom-links plugin before running tests
        cy.setupAdminSession();
        cy.request({
            method: 'POST',
            url: '/plugins/api/plugins/custom-links/enable',
            headers: { 'Content-Type': 'application/json' },
            failOnStatusCode: false
        }).then((response) => {
            // Plugin may already be enabled, that's OK
            expect(response.status).to.be.oneOf([200, 400]);
        });
    });

    after(() => {
        // Disable the plugin after tests to leave clean state
        cy.setupAdminSession();
        cy.request({
            method: 'POST',
            url: '/plugins/api/plugins/custom-links/disable',
            headers: { 'Content-Type': 'application/json' },
            failOnStatusCode: false
        });
    });

    beforeEach(() => {
        cy.setupAdminSession();
        cy.visit('/plugins/custom-links/manage');
        // Wait for page to fully load
        cy.get('#link-form').should('be.visible');
    });

    describe('HTML5 Inline Validation & XSS Protection', () => {
        it('should show Bootstrap validation when required fields are empty', () => {
            cy.get('#add-link').click();
            cy.get('#link-form').should('have.class', 'was-validated');
        });

        it('should enforce HTML5 minlength constraint on link name', () => {
            cy.get('#LINK_NAME').invoke('prop', 'minLength').should('equal', 2);
        });

        it('should enforce HTML5 maxlength constraint on link name', () => {
            cy.get('#LINK_NAME').invoke('prop', 'maxLength').should('equal', 50);
        });

        it('should enforce HTML5 url type validation on URL field', () => {
            cy.get('#LINK_URL').invoke('prop', 'type').should('equal', 'url');
        });

        it('should reject HTML tags in link name', () => {
            cy.get('#LINK_NAME').type('<img src=x onerror=alert(1)>');
            cy.get('#LINK_URL').type('https://example.com');
            cy.get('#add-link').click();

            cy.waitForNotification('Link name cannot contain HTML tags');
            cy.get('#LINK_NAME').should('have.value', '');
        });

        let createdLinkId;

        afterEach(() => {
            if (!createdLinkId) {
                return;
            }
            const idToDelete = createdLinkId;
            createdLinkId = undefined;
            cy.request({
                method: 'DELETE',
                url: `/plugins/custom-links/api/links/${idToDelete}`,
                headers: { 'Content-Type': 'application/json' },
                failOnStatusCode: false
            });
        });

        it('should reject HTML tags in URL', () => {
            cy.get('#LINK_NAME').type('Valid Link');
            cy.get('#LINK_URL').type('<script>alert(1)</script>');
            cy.get('#add-link').click();

            cy.waitForNotification('URL cannot contain HTML tags');
            cy.get('#LINK_URL').should('have.value', '');
        });

        it('should attribute-escape double quotes in stored link URLs', () => {
            const payloadUrl = 'https://example.com/"onmouseover="alert(1)';

            cy.request({
                method: 'POST',
                url: '/plugins/custom-links/api/links',
                headers: { 'Content-Type': 'application/json' },
                body: {
                    Name: 'Quote Escape Test',
                    Uri: payloadUrl,
                    Order: 0
                }
            }).then((response) => {
                expect(response.status).to.eq(200);
                expect(response.body.success).to.eq(true);
                createdLinkId = response.body.data.Id;
            });

            cy.intercept('GET', '**/plugins/custom-links/api/links*').as('loadLinks');
            cy.visit('/plugins/custom-links/manage');
            cy.wait('@loadLinks').its('response.statusCode').should('eq', 200);
            cy.contains('#links-table tbody tr', 'Quote Escape Test')
                .find('a')
                .should('have.attr', 'href', payloadUrl)
                .and('not.have.attr', 'onmouseover');
        });
    });

});
