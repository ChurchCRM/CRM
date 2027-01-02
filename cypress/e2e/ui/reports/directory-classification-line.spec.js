/// <reference types="cypress" />

/**
 * GitHub Issue #7286: the Directory report's optional Classification line.
 */
import { createHousehold, HEAD, SPOUSE } from "../../../support/directory-listing";
import { pdfText } from "../../../support/pdf-text";

const suffix = Cypress._.random(1e5, 1e6);
const FAMILY = `Classline${suffix}`;
const AVERY = `Avery${suffix}`;
const BLAIR = `Blair${suffix}`;
const CHECKBOX = "#bDirClassification";

const printDirectory = (extra = []) =>
    cy
        .downloadExport({
            method: "POST",
            url: "/people/reports/directory",
            form: true,
            encoding: "binary",
            body: new URLSearchParams([
                ["sDirClassifications[]", "1"],
                ["sDirRoleHead[]", "1"],
                ["sDirRoleSpouse[]", "2"],
                ["sDirRoleChild[]", "3"],
                ["bDirAddress", "1"],
                ["sDirLayout", "pages"],
                ["NumCols", "1"],
                ["PageSize", "letter"],
                ["FSize", "10"],
                ...extra,
            ]).toString(),
        })
        .then((response) => pdfText(response.body).then((lines) => lines.map((line) => line.trim())));

// The line printed directly under a member's own name line.
const lineAfter = (lines, name) => lines[lines.indexOf(name) + 1];

describe("Directory report - Classification line (#7286)", () => {
    const familyIds = [];

    before(() => {
        createHousehold({ name: FAMILY, address1: "12 Larch Row", city: "Springfield" }, [
            { firstName: AVERY, lastName: FAMILY, roleId: HEAD },
            { firstName: BLAIR, lastName: FAMILY, roleId: SPOUSE },
        ]).then((household) => familyIds.push(household.familyId));
    });

    beforeEach(() => {
        cy.setupAdminSession();
        cy.clearDirectoryReportPrefs();
    });

    after(() => {
        cy.clearDirectoryReportPrefs();
        cy.cleanupFamilies(familyIds);
    });

    it("leaves the option off by default", () => {
        cy.visit("/people/reports/directory");
        cy.get(CHECKBOX).should("not.be.checked");
    });

    it("prints each member's classification when ticked", () => {
        printDirectory([["bDirClassification", "1"]]).then((lines) => {
            expect(lineAfter(lines, `${AVERY} *`)).to.eq("Classification: Member");
            expect(lineAfter(lines, `${BLAIR} *`)).to.eq("Classification: Member");
        });
    });

    it("prints no classification when unticked", () => {
        printDirectory().then((lines) => {
            expect(lines).to.include(`${AVERY} *`);
            expect(lines.join("\n")).to.not.contain("Classification:");
        });
    });

    it("restores the option from a saved preset", () => {
        const name = `Classification ${suffix}`;
        cy.visit("/people/reports/directory");
        cy.get(CHECKBOX).check();
        cy.get("#reportPresetName").type(name);
        cy.get("#reportPresetSave").click();
        cy.get("#reportPresetSelect option").should("contain", name);

        cy.visit("/people/reports/directory");
        cy.get(CHECKBOX).uncheck();
        cy.get("#reportPresetSelect").select(name);
        cy.get("#reportPresetLoad").click();
        cy.get(CHECKBOX).should("be.checked");

        cy.get("#reportPresetSelect").select(name);
        cy.get("#reportPresetDelete").click();
        cy.get(".bootbox .btn-danger").click();
        cy.get("#reportPresetSelect option").should("not.contain", name);
    });
});
