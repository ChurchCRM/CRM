/// <reference types="cypress" />

describe('Event type Linked Group', () => {
    const typeName = `LinkedGroupCheck ${Date.now()}`;
    let typeId = 0;
    const eventIds = [];

    const linkedGroupId = () =>
        cy.request('/api/events/types').then((resp) => {
            const types = Object.values(resp.body).flat();
            return types.find((type) => type.Id === typeId).GroupId;
        });

    before(() => {
        cy.setupAdminSession();
        cy.visit('/event/types/new');
        cy.get('#newEvtName').type(typeName);
        cy.contains('button', 'Save Event Type').click();
        cy.location('pathname', { timeout: 10000 }).should('match', /\/event\/types\/?$/);
        cy.request('/api/events/types').then((resp) => {
            const types = Object.values(resp.body).flat();
            typeId = types.find((type) => type.Name === typeName).Id;
        });
    });

    beforeEach(() => {
        cy.setupAdminSession();
    });

    after(() => {
        cy.setupAdminSession();
        eventIds.forEach((eventId) => {
            cy.request({ method: 'DELETE', url: `/api/events/${eventId}`, failOnStatusCode: false });
        });
        if (typeId > 0) {
            cy.request({ method: 'POST', url: `/event/types/${typeId}/delete`, form: true, body: {}, failOnStatusCode: false });
        }
    });

    it('refuses a group that does not exist and keeps the type unchanged (#13974)', () => {
        linkedGroupId().as('before');
        cy.request({
            method: 'POST',
            url: `/event/types/${typeId}`,
            form: true,
            body: { Action: 'SAVE', type_active: '1', type_grpid: '999999' },
            followRedirect: false,
        }).its('status').should('eq', 302);

        cy.get('@before').then((before) => linkedGroupId().should('eq', before));
        cy.visit(`/event/types/${typeId}`);
        cy.get('#crm-global-message')
            .should('have.attr', 'data-type', 'danger')
            .and('have.attr', 'data-message')
            .and('contain', 'The selected Linked Group no longer exists');
        cy.get('#type_grpid').should('have.value', '0');
    });

    it('still saves No Group and an existing group', () => {
        cy.visit(`/event/types/${typeId}`);
        cy.get('#type_grpid option').eq(1).invoke('val').then((groupId) => {
            cy.get('#type_grpid').select(groupId);
            cy.contains('button', 'Save Settings').click();
            cy.get('#type_grpid').should('have.value', groupId);
            linkedGroupId().should('eq', Number(groupId));
        });

        cy.get('#type_grpid').select('0');
        cy.contains('button', 'Save Settings').click();
        cy.get('#type_grpid').should('have.value', '0');
        linkedGroupId().should('be.null');
    });

    it('shows why a type that events use cannot be deleted', () => {
        const day = new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10);
        cy.request('POST', '/api/events', {
            Title: `${typeName} event`,
            Type: typeId,
            Start: `${day}T09:00:00`,
            End: `${day}T10:00:00`,
            PinnedCalendars: [1],
        }).then((resp) => {
            eventIds.push(resp.body.eventId);
        });

        cy.request({ method: 'POST', url: `/event/types/${typeId}/delete`, form: true, body: {}, followRedirect: false })
            .its('status')
            .should('eq', 302);
        cy.visit(`/event/types/${typeId}`);
        cy.get('#crm-global-message')
            .should('have.attr', 'data-type', 'danger')
            .and('have.attr', 'data-message')
            .and('contain', 'Cannot delete this event type');
    });
});
