/// <reference types="cypress" />

import { CHILD, createHousehold, HEAD, SPOUSE, setDirectoryChoice } from "../../../support/directory-listing";
import { pdfText } from "../../../support/pdf-text";

const suffix = Cypress._.random(1e5, 1e6);
const FAMILY = `Quillon${suffix}`;
const AVERY = `Avery${suffix}`;
const BLAIR = `Blair${suffix}`;
const CASEY = `Casey${suffix}`;

const printDirectory = () =>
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
                ["bDirWedding", "1"],
                ["sDirLayout", "pages"],
                ["NumCols", "1"],
                ["PageSize", "letter"],
                ["FSize", "10"],
            ]).toString(),
        })
        .then((response) => pdfText(response.body).then((lines) => lines.join("\n")));

// The household entry: from its name to its last member.
const familyBlock = (text) => {
    const start = text.indexOf(FAMILY);
    const end = text.indexOf(CASEY, start);
    return start === -1 || end === -1 ? "" : text.slice(start, end + CASEY.length);
};

describe("Secretary prints a household where someone left the directory", () => {
    const familyIds = [];
    const ids = {};

    before(() => {
        createHousehold({ name: FAMILY, address1: "12 Larch Row", city: "Springfield", weddingDate: "2001-06-09" }, [
            { firstName: AVERY, lastName: FAMILY, roleId: HEAD, birthDate: "1975-03-04" },
            { firstName: BLAIR, lastName: FAMILY, roleId: SPOUSE, birthDate: "1977-08-09" },
            { firstName: CASEY, lastName: FAMILY, roleId: CHILD, birthDate: "2012-05-06" },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
        });
    });

    beforeEach(() => {
        cy.setupAdminSession();
    });

    after(() => {
        cy.cleanupFamilies(familyIds);
    });

    it("prints the wedding while everyone is listed", () => {
        printDirectory().then((text) => {
            expect(familyBlock(text)).to.contain("Wedding:");
        });
    });

    it("leaves out the wedding when a spouse leaves the directory", () => {
        setDirectoryChoice(ids[BLAIR], { listed: false });
        printDirectory().then((text) => {
            const block = familyBlock(text);
            expect(block).to.contain(AVERY);
            expect(block).to.contain(CASEY);
            expect(block).to.not.contain("Wedding:");
        });
    });

    it("leaves out the children once every adult of the family has left", () => {
        setDirectoryChoice(ids[AVERY], { listed: false });
        printDirectory().then((text) => {
            expect(text).to.not.contain(AVERY);
            expect(text).to.not.contain(BLAIR);
            expect(text).to.not.contain(CASEY);
        });
        setDirectoryChoice(ids[AVERY], { listed: true });
        setDirectoryChoice(ids[BLAIR], { listed: true });
    });
});
