/// <reference types="cypress" />

describe("Telegram, MAX and VKontakte contact fields (#14750)", () => {
    it("saves the person's messenger fields and shows them as links", () => {
        cy.setupAdminSession();
        cy.visit("/people/person/2/edit");
        cy.get("#Telegram").clear().type("ivan_p");
        cy.get("#Max").clear().type("ivan_max");
        cy.get("#VK").clear().type("id12345");
        cy.get('button[name="PersonSubmit"]').click();
        cy.url().should("include", "/people/view/2");
        cy.get("#person-telegram").should("have.attr", "href", "https://t.me/ivan_p");
        cy.get("#person-max").should("have.attr", "href", "https://max.ru/ivan_max");
        cy.get("#person-vk").should("have.attr", "href", "https://vk.com/id12345");

        cy.visit("/people/person/2/edit");
        cy.get("#Telegram").should("have.value", "ivan_p");
        cy.get("#Telegram").clear();
        cy.get("#Max").clear();
        cy.get("#VK").clear();
        cy.get('button[name="PersonSubmit"]').click();
        cy.get("#person-telegram").should("not.exist");
    });

    it("saves the family's messenger fields and shows them as links", () => {
        cy.setupAdminSession();
        cy.visit("/people/family/1/edit");
        cy.get("#Facebook").clear().type("campbell.family");
        cy.get("#Telegram").clear().type("campbells");
        cy.get("#Max").clear().type("campbells_max");
        cy.get("#VK").clear().type("campbells_vk");
        cy.get('button[name="FamilySubmit"]').click();
        cy.get("#family-facebook").should("have.attr", "href", "https://www.facebook.com/campbell.family");
        cy.get("#family-telegram").should("have.attr", "href", "https://t.me/campbells");
        cy.get("#family-max").should("have.attr", "href", "https://max.ru/campbells_max");
        cy.get("#family-vk").should("have.attr", "href", "https://vk.com/campbells_vk");

        cy.visit("/people/family/1/edit");
        cy.get("#Facebook").clear();
        cy.get("#Telegram").clear();
        cy.get("#Max").clear();
        cy.get("#VK").clear();
        cy.get('button[name="FamilySubmit"]').click();
        cy.get("#family-telegram").should("not.exist");
    });
});
