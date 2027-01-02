/// <reference types="cypress" />

import { CHILD, createHousehold, HEAD, SPOUSE, setDirectoryChoice, setOwnAddress, setOwnDetails } from "../../../support/directory-listing";
import { pdfText } from "../../../support/pdf-text";

const suffix = Cypress._.random(1e5, 1e6);
const FAMILY = `Quillon${suffix}`;
const SINGLE_FAMILY = `Brennick${suffix}`;
const AVERY = `Avery${suffix}`;
const BLAIR = `Blair${suffix}`;
const CASEY = `Casey${suffix}`;
const DORIAN = `Dorian${suffix}`;
const OWN_FAMILY = `Pellam${suffix}`;
const EMERY = `Emery${suffix}`;
// sDateFormatLong in the seed is m/d/Y.
const BIRTHDAY_AVERY = "03/14/1975";
const BIRTHDAY_CASEY = "05/06/2012";
const WEDDING_QUILLON = "06/16/2001";
const WEDDING_BRENNICK = "09/09/1999";

const MEMBERS = [["sDirClassifications[]", "1"]];

const printDirectory = (scope = MEMBERS, options = [], without = []) =>
    cy
        .downloadExport({
            method: "POST",
            url: "/people/reports/directory",
            form: true,
            encoding: "binary",
            body: new URLSearchParams([
                ...scope,
                ["sDirRoleHead[]", "1"],
                ["sDirRoleSpouse[]", "2"],
                ["sDirRoleChild[]", "3"],
                ["bDirAddress", "1"],
                ["bDirBirthday", "1"],
                ["bDirWedding", "1"],
                ["bDirFamilyPhone", "1"],
                ["bDirPersonalCell", "1"],
                ["bDirPersonalWork", "1"],
                ["bDirPersonalEmail", "1"],
                ["sDirLayout", "pages"],
                ["NumCols", "1"],
                ["PageSize", "letter"],
                ["FSize", "10"],
                ...options,
            ].filter(([name]) => !without.includes(name))).toString(),
        })
        .then((response) => pdfText(response.body).then((lines) => lines.join("\n")));

const cart = (method, body) => cy.request({ method, url: "/api/cart/", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });

describe("Secretary prints the church directory without the details people hide", () => {
    const familyIds = [];
    const ids = {};

    before(() => {
        createHousehold({ name: FAMILY, address1: "12 Larch Row", city: "Springfield", homePhone: "555-010-4400", weddingDate: "2001-06-16" }, [
            { firstName: AVERY, lastName: FAMILY, roleId: HEAD, birthDate: "1975-03-14", email: `avery${suffix}@example.com`, cellPhone: "555-010-4401" },
            { firstName: BLAIR, lastName: FAMILY, roleId: SPOUSE, email: `blair${suffix}@example.com`, cellPhone: "555-010-4402" },
            { firstName: CASEY, lastName: FAMILY, roleId: CHILD, birthDate: "2012-05-06", cellPhone: "555-010-4403" },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
            setOwnDetails(household.ids[BLAIR], { workPhone: "555-010-4412" });
        });
        createHousehold({ name: SINGLE_FAMILY, address1: "3 Birch Lane", city: "Springfield", weddingDate: "1999-09-09" }, [
            { firstName: DORIAN, lastName: SINGLE_FAMILY, roleId: HEAD, email: `dorian${suffix}@example.com`, cellPhone: "555-010-4404" },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
        });
        // Emery lives on their own at an address of their own; the family has a second line and a mailing address.
        createHousehold(
            { name: OWN_FAMILY, address1: "40 Quarry Road", address2: "Unit 9", city: "Springfield", secondAddress: { address1: "PO Box 77", city: "Springfield", isMailing: true } },
            [{ firstName: EMERY, lastName: OWN_FAMILY, roleId: HEAD }],
        ).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
            setOwnAddress(household.ids[EMERY], { Address1: "8 Sorrel Court", City: "Shelbyville" });
        });
    });

    beforeEach(() => {
        cy.setupAdminSession();
    });

    after(() => {
        cy.cleanupFamilies(familyIds);
    });

    it("leaves out the email of a person who hides it", () => {
        setDirectoryChoice(ids[DORIAN], { listed: true, show: { email: false } });
        printDirectory().then((text) => {
            expect(text).to.contain(DORIAN);
            expect(text).to.contain("3 Birch Lane");
            expect(text).to.contain("010-4404");
            expect(text).to.not.contain(`dorian${suffix}@example.com`);
        });
        setDirectoryChoice(ids[DORIAN], { listed: true, show: { email: true } });
    });

    it("leaves out the work phone of a spouse who hides it, and keeps their cell phone", () => {
        printDirectory().then((text) => {
            expect(text).to.contain("010-4412");
        });
        setDirectoryChoice(ids[BLAIR], { listed: true, show: { workPhone: false } });
        printDirectory().then((text) => {
            expect(text).to.not.contain("010-4412");
            expect(text).to.contain("010-4402");
            expect(text).to.contain("010-4400");
        });
        setDirectoryChoice(ids[BLAIR], { listed: true, show: { workPhone: true } });
    });

    it("leaves out the family's home phone when the head of household hides it", () => {
        setDirectoryChoice(ids[AVERY], { listed: true, show: { familyHomePhone: false } });
        printDirectory().then((text) => {
            expect(text).to.contain("12 Larch Row");
            expect(text).to.not.contain("010-4400");
            expect(text).to.contain("010-4401");
            expect(text).to.contain("010-4402");
            expect(text).to.contain("010-4403");
        });
        setDirectoryChoice(ids[AVERY], { listed: true, show: { familyHomePhone: true } });
    });

    it("prints each home phone under the option for whose number it is", () => {
        const personalOnly = [["bDirPersonalPhone", "1"]];
        setOwnDetails(ids[DORIAN], { homePhone: "555-010-4490" });
        setOwnDetails(ids[BLAIR], { homePhone: "555.010.4400" });
        printDirectory().then((text) => {
            expect(text, "Dorian's own number, with only Family Home Phone on").to.not.contain("010-4490");
        });
        printDirectory(MEMBERS, personalOnly, ["bDirFamilyPhone"]).then((text) => {
            expect(text).to.contain("010-4490");
            expect(text, "Blair's copy of the family's number, with only Personal Home Phone on").to.not.contain("010.4400");
            expect(text).to.not.contain("010-4400");
        });
        setOwnDetails(ids[DORIAN], { homePhone: "" });
        setOwnDetails(ids[BLAIR], { homePhone: "" });
    });

    it("leaves out the family's address when the head of household who left the directory hides it", () => {
        setDirectoryChoice(ids[AVERY], { listed: false, show: { familyAddress: false } });
        printDirectory().then((text) => {
            expect(text).to.contain(BLAIR);
            expect(text).to.not.contain(AVERY);
            expect(text).to.not.contain("12 Larch Row");
            expect(text).to.contain("010-4400");
        });
        setDirectoryChoice(ids[AVERY], { listed: true, show: { familyAddress: true } });
    });

    it("fills none of a person's own address, and adds no mailing address, from a family address the head of household hides", () => {
        const withMailing = [["bDirMailingAddress", "1"]];
        printDirectory(MEMBERS, withMailing).then((text) => {
            expect(text).to.contain("8 Sorrel Court");
            expect(text).to.contain("Unit 9");
            expect(text).to.contain("PO Box 77");
        });
        setDirectoryChoice(ids[EMERY], { show: { familyAddress: false } });
        printDirectory(MEMBERS, withMailing).then((text) => {
            expect(text).to.contain(EMERY);
            expect(text).to.contain("8 Sorrel Court");
            expect(text).to.contain("Shelbyville");
            expect(text).to.not.contain("Unit 9");
            expect(text).to.not.contain("PO Box 77");
        });
        setDirectoryChoice(ids[EMERY], { show: { familyAddress: true } });
    });

    it("prints birthdays and wedding dates until someone hides them", () => {
        printDirectory().then((text) => {
            expect(text).to.contain(BIRTHDAY_AVERY);
            expect(text).to.contain(BIRTHDAY_CASEY);
            expect(text).to.contain(WEDDING_QUILLON);
            expect(text).to.contain(WEDDING_BRENNICK);
        });
    });

    it("leaves out the birthday of a person who hides it", () => {
        setDirectoryChoice(ids[CASEY], { listed: true, show: { birthday: false } });
        printDirectory().then((text) => {
            expect(text).to.contain(CASEY);
            expect(text).to.not.contain(BIRTHDAY_CASEY);
            expect(text).to.contain(BIRTHDAY_AVERY);
        });
        setDirectoryChoice(ids[CASEY], { listed: true, show: { birthday: true } });
    });

    it("leaves out the household's wedding date when the spouse hides it", () => {
        setDirectoryChoice(ids[BLAIR], { listed: true, show: { wedding: false } });
        printDirectory().then((text) => {
            expect(text).to.contain(BLAIR);
            expect(text).to.not.contain(WEDDING_QUILLON);
            expect(text).to.contain(WEDDING_BRENNICK);
            expect(text).to.contain(BIRTHDAY_AVERY);
        });
        setDirectoryChoice(ids[BLAIR], { listed: true, show: { wedding: true } });
    });

    it("leaves out the wedding date of a one-person entry whose head of household hides it", () => {
        setDirectoryChoice(ids[DORIAN], { listed: true, show: { wedding: false } });
        printDirectory().then((text) => {
            expect(text).to.contain(DORIAN);
            expect(text).to.not.contain(WEDDING_BRENNICK);
            expect(text).to.contain(WEDDING_QUILLON);
        });
        setDirectoryChoice(ids[DORIAN], { listed: true, show: { wedding: true } });
    });

    it("leaves out hidden birthdays, wedding dates, work phones and the family's home phone in a cart directory too", () => {
        setDirectoryChoice(ids[CASEY], { listed: true, show: { birthday: false } });
        setDirectoryChoice(ids[BLAIR], { listed: true, show: { wedding: false, workPhone: false } });
        setDirectoryChoice(ids[AVERY], { listed: true, show: { familyHomePhone: false } });
        cart("DELETE", {});
        cart("POST", { Family: familyIds[0] });
        printDirectory([["cartdir", "M"]]).then((text) => {
            expect(text).to.contain(CASEY);
            expect(text).to.not.contain(BIRTHDAY_CASEY);
            expect(text).to.not.contain(WEDDING_QUILLON);
            expect(text).to.not.contain("010-4412");
            expect(text).to.not.contain("010-4400");
            expect(text).to.contain(BIRTHDAY_AVERY);
            expect(text).to.contain("010-4402");
        });
        cart("DELETE", {});
        setDirectoryChoice(ids[CASEY], { listed: true, show: { birthday: true } });
        setDirectoryChoice(ids[BLAIR], { listed: true, show: { wedding: true, workPhone: true } });
        setDirectoryChoice(ids[AVERY], { listed: true, show: { familyHomePhone: true } });
    });
});
