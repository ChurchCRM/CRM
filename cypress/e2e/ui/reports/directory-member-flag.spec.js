/// <reference types="cypress" />

describe("Directory report member flag (#4615)", () => {
    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("defaults the member flag to ' *' and accepts a custom marker", () => {
        cy.visit("/people/reports/directory");
        cy.get("#sDirMemberFlag").should("have.value", " *");

        cy.intercept("POST", "**/people/reports/directory").as("generatePdf");
        cy.get("#sDirMemberFlag").clear().type(" (M)");
        cy.get("#sDirMemberFlag").should("have.value", " (M)");
        cy.get('input[type="submit"][name="Submit"]').click();

        cy.wait("@generatePdf").then(({ request, response }) => {
            expect(request.body).to.include("sDirMemberFlag=+%28M%29");
            expect(response.statusCode).to.eq(200);
            expect(response.headers["content-type"]).to.include("application/pdf");
        });
    });

    it("restores custom and blank member flags from saved presets", () => {
        const suffix = Date.now();
        const customPreset = `MemberFlagCustom ${suffix}`;
        const blankPreset = `MemberFlagBlank ${suffix}`;

        cy.visit("/people/reports/directory");
        cy.get("#sDirMemberFlag").clear().type(" (M)");
        cy.get("#reportPresetName").clear().type(customPreset);
        cy.get("#reportPresetSave").click();
        cy.get("#reportPresetSelect option").should("contain", customPreset);

        cy.get("#sDirMemberFlag").clear();
        cy.get("#reportPresetName").clear().type(blankPreset);
        cy.get("#reportPresetSave").click();
        cy.get("#reportPresetSelect option").should("contain", blankPreset);

        cy.visit("/people/reports/directory");
        cy.get("#reportPresetSelect").select(customPreset);
        cy.get("#reportPresetLoad").click();
        cy.get("#sDirMemberFlag").should("have.value", " (M)");

        cy.get("#reportPresetSelect").select(blankPreset);
        cy.get("#reportPresetLoad").click();
        cy.get("#sDirMemberFlag").should("have.value", "");

        for (const name of [customPreset, blankPreset]) {
            cy.get("#reportPresetSelect").select(name);
            cy.get("#reportPresetDelete").click();
            cy.get(".bootbox .btn-danger").click();
            cy.get("#reportPresetSelect option").should("not.contain", name);
        }
    });
});
