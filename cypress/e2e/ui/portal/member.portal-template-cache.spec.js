/// <reference types="cypress" />

/**
 * Compiled portal templates are cached per installed version, so an upgrade
 * never serves pages compiled by the previous release (issue #14794).
 */
describe("Member Portal template cache", () => {
    it("compiles templates into a folder for the installed version", () => {
        cy.signInAsMember(100);
        cy.visit("/portal/");

        cy.readFile("src/composer.json").then(({ version }) => {
            cy.shell(`find src/Include/cache/twig-portal/${version} -name '*.php'`)
                .its("stdout")
                .should("include", ".php");
        });
    });
});
