/// <reference types="cypress" />

import { CHILD, createHousehold, HEAD, SPOUSE, setDirectoryChoice } from "../../../support/directory-listing";
import { pdfText } from "../../../support/pdf-text";

const suffix = Cypress._.random(1e5, 1e6);
const FAMILY = `Quillon${suffix}`;
const SINGLE_FAMILY = `Brennick${suffix}`;
const AVERY = `Avery${suffix}`;
const BLAIR = `Blair${suffix}`;
const CASEY = `Casey${suffix}`;
const DORIAN = `Dorian${suffix}`;

const directoryFields = [
    ["sDirRoleHead[]", "1"],
    ["sDirRoleSpouse[]", "2"],
    ["sDirRoleChild[]", "3"],
    ["bDirAddress", "1"],
    ["bDirPersonalEmail", "1"],
    ["sDirLayout", "pages"],
    ["NumCols", "1"],
    ["PageSize", "letter"],
    ["FSize", "10"],
];

const printDirectory = (extra) =>
    cy
        .downloadExport({
            method: "POST",
            url: "/people/reports/directory",
            form: true,
            encoding: "binary",
            body: new URLSearchParams([...extra, ...directoryFields]).toString(),
        })
        .then((response) => {
            expect(response.headers["content-type"]).to.include("application/pdf");
            return pdfText(response.body);
        });

const cart = (method, body) => cy.request({ method, url: "/api/cart/", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });

describe("Secretary prints the church directory without the people who opted out", () => {
    const familyIds = [];
    const ids = {};

    before(() => {
        createHousehold({ name: FAMILY, address1: "12 Larch Row", city: "Springfield" }, [
            { firstName: AVERY, lastName: FAMILY, roleId: HEAD, email: `avery${suffix}@example.com` },
            { firstName: BLAIR, lastName: FAMILY, roleId: SPOUSE, email: `blair${suffix}@example.com` },
            { firstName: CASEY, lastName: FAMILY, roleId: CHILD, birthDate: "2012-05-06" },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
        });
        createHousehold({ name: SINGLE_FAMILY }, [{ firstName: DORIAN, lastName: SINGLE_FAMILY, roleId: HEAD, email: `dorian${suffix}@example.com` }]).then(
            (household) => {
                familyIds.push(household.familyId);
                Object.assign(ids, household.ids);
            },
        );
        cy.then(() => {
            setDirectoryChoice(ids[BLAIR], { listed: false });
            setDirectoryChoice(ids[DORIAN], { listed: false });
        });
    });

    beforeEach(() => {
        cy.setupAdminSession();
    });

    after(() => {
        cy.setupAdminSession();
        cart("DELETE", {});
        cy.cleanupFamilies(familyIds);
    });

    it("prints the family under the adult who stays listed, without the one who opted out", () => {
        printDirectory([["sDirClassifications[]", "1"]]).then((lines) => {
            const text = lines.join("\n");
            expect(lines).to.include(`${FAMILY}, ${AVERY} *`);
            expect(text).to.contain(CASEY);
            expect(text).to.not.contain(BLAIR);
            expect(text).to.not.contain(`blair${suffix}@example.com`);
            expect(text).to.not.contain(DORIAN);
        });
    });

    it("leaves them out of a cart directory too", () => {
        cart("DELETE", {});
        cart("POST", { Family: familyIds[0] });
        cart("POST", { Family: familyIds[1] });
        printDirectory([["cartdir", "M"]]).then((lines) => {
            const text = lines.join("\n");
            expect(text).to.contain(AVERY);
            expect(text).to.not.contain(BLAIR);
            expect(text).to.not.contain(DORIAN);
        });
    });

    it("tells the secretary how many people asked not to be listed", () => {
        const count = () =>
            cy
                .get("#directory-opt-out-count")
                .invoke("text")
                .then((text) => Number(/(\d+)\s*$/.exec(text.trim())[1]));

        cy.visit("/people/reports/directory");
        count().then((before) => {
            setDirectoryChoice(ids[CASEY], { listed: false });
            cy.reload();
            count().should("eq", before + 1);
            setDirectoryChoice(ids[CASEY], { listed: true });
        });
    });
});
