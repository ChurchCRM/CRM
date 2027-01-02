/// <reference types="cypress" />

import { createHousehold, HEAD, SPOUSE, setDirectoryChoice, setOwnAddress } from "../../../support/directory-listing";
import { pdfText } from "../../../support/pdf-text";

const suffix = Cypress._.random(1e5, 1e6);
const FAMILY = `Quillon${suffix}`;
const AVERY = `Avery${suffix}`;
const BLAIR = `Blair${suffix}`;
const OWN_FAMILY = `Pellam${suffix}`;
const EMERY = `Emery${suffix}`;

describe("Group leader prints the group directory without the people who opted out or the birthdays they hide", () => {
    const familyIds = [];
    const ids = {};
    let groupId;

    before(() => {
        createHousehold({ name: FAMILY, homePhone: "555-010-8800" }, [
            { firstName: AVERY, lastName: FAMILY, roleId: HEAD, birthDate: "1975-03-14", email: `avery${suffix}@example.com` },
            { firstName: BLAIR, lastName: FAMILY, roleId: SPOUSE, email: `blair${suffix}@example.com` },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
        });
        // Emery lives on their own at an address of their own; the family's address has a second line.
        createHousehold({ name: OWN_FAMILY, address1: "40 Quarry Road", address2: "Unit 9", city: "Springfield" }, [
            { firstName: EMERY, lastName: OWN_FAMILY, roleId: HEAD },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
            setOwnAddress(household.ids[EMERY], { Address1: "8 Sorrel Court", City: "Shelbyville" });
        });
        cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName: `Choir ${suffix}` }, 200).then(({ body }) => {
            groupId = body.Id;
            [AVERY, BLAIR, EMERY].forEach((name) => cy.makePrivateAdminAPICall("POST", `/api/groups/${groupId}/addperson/${ids[name]}`, {}, 200));
        });
        cy.then(() => setDirectoryChoice(ids[BLAIR], { listed: false }));
    });

    after(() => {
        cy.then(() => groupId && cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, [200, 404]));
        cy.cleanupFamilies(familyIds);
    });

    const printGroupDirectory = (fields = {}) =>
        cy
            .downloadExport({
                method: "POST",
                url: "/groups/reports/group-directory",
                form: true,
                encoding: "binary",
                body: { GroupID: groupId, GroupRole: "", EmailEnable: "1", BirthdayEnable: "1", HomePhoneEnable: "1", ...fields },
            })
            .then((response) => {
                expect(response.headers["content-type"]).to.include("application/pdf");
                return pdfText(response.body);
            })
            .then((lines) => lines.join("\n"));

    it("prints only the members who stay listed", () => {
        cy.setupAdminSession();
        printGroupDirectory().then((text) => {
            expect(text).to.contain(AVERY);
            expect(text).to.contain(`avery${suffix}@example.com`);
            expect(text).to.not.contain(BLAIR);
            expect(text).to.not.contain(`blair${suffix}@example.com`);
        });
    });

    it("leaves out the birthday of a member who hides it", () => {
        cy.setupAdminSession();
        printGroupDirectory().should("contain", "03/14/1975");
        setDirectoryChoice(ids[AVERY], { listed: true, show: { birthday: false } });
        printGroupDirectory().then((text) => {
            expect(text).to.contain(AVERY);
            expect(text).to.contain(`avery${suffix}@example.com`);
            expect(text).to.not.contain("03/14/1975");
        });
    });

    it("leaves out the family's home phone when the head of household hides it", () => {
        cy.setupAdminSession();
        printGroupDirectory().should("contain", "010-8800");
        setDirectoryChoice(ids[AVERY], { listed: true, show: { familyHomePhone: false } });
        printGroupDirectory().then((text) => {
            expect(text).to.contain(AVERY);
            expect(text).to.not.contain("010-8800");
        });
    });

    it("fills none of a member's own address from a family address the head of household hides", () => {
        cy.setupAdminSession();
        printGroupDirectory({ AddressEnable: "1" }).then((text) => {
            expect(text).to.contain("8 Sorrel Court");
            expect(text).to.contain("Unit 9");
        });
        setDirectoryChoice(ids[EMERY], { show: { familyAddress: false } });
        printGroupDirectory({ AddressEnable: "1" }).then((text) => {
            expect(text).to.contain(EMERY);
            expect(text).to.contain("8 Sorrel Court");
            expect(text).to.contain("Shelbyville");
            expect(text).to.not.contain("Unit 9");
        });
        setDirectoryChoice(ids[EMERY], { show: { familyAddress: true } });
    });
});
