/// <reference types="cypress" />

import { CHILD, createHousehold, HEAD, SPOUSE, setDirectoryChoice, setOwnAddress, setOwnDetails } from "../../../../support/directory-listing";

// Mathew Campbell (2) is a seeded Member who may open the directory.
const VIEWER = 2;
const SETTINGS_URL = "/admin/api/member-portal/directory";
const EVERY_FIELD = {
    address: true,
    mailingAddress: true,
    homePhone: true,
    personalPhone: true,
    workPhone: true,
    cellPhone: true,
    email: true,
    workEmail: true,
    photo: true,
};

const suffix = Cypress._.random(1e5, 1e6);
const FAMILY = `Quillon${suffix}`;
const SINGLE_FAMILY = `Brennick${suffix}`;
const AVERY = `Avery${suffix}`;
const BLAIR = `Blair${suffix}`;
const CASEY = `Casey${suffix}`;
const DORIAN = `Dorian${suffix}`;
const OWN_FAMILY = `Pellam${suffix}`;
const EMERY = `Emery${suffix}`;
const HOME_PHONE = "(555) 010-4400";
const SINGLE_HOME_PHONE = "(555) 010-4480";
const BLAIR_WORK = "(555) 010-4412";

const asAdmin = (method, url, body) =>
    cy.request({
        method,
        url,
        headers: { "content-type": "application/json", "x-api-key": Cypress.testEnv("admin.api.key") },
        body,
        failOnStatusCode: false,
    });

const entries = () => {
    cy.useMemberSession(VIEWER);
    return cy.request("/api/portal/directory").then(({ body }) => body.groups.flatMap((group) => group.entries));
};
const entryOf = (list, name) => list.find((entry) => entry.members.some((member) => member.name.includes(name)));
const memberOf = (list, name) => entryOf(list, name).members.find((member) => member.name.includes(name));

before(() => {
    cy.rememberTestEnv(["admin.api.key"]);
});

describe("Member Portal directory: details people hide", () => {
    const familyIds = [];
    const ids = {};

    before(() => {
        asAdmin("POST", SETTINGS_URL, { listed: [1], viewers: [1], browse: true, fields: EVERY_FIELD, birthday: "withYear", anniversary: "withYear" })
            .its("status")
            .should("eq", 200);
        asAdmin("POST", "/admin/api/system/config/bPortalShowDirectory", { value: "1" }).its("status").should("eq", 200);

        createHousehold({ name: FAMILY, address1: "12 Larch Row", city: "Springfield", homePhone: HOME_PHONE, weddingDate: "2001-06-16" }, [
            { firstName: AVERY, lastName: FAMILY, roleId: HEAD, birthDate: "1975-03-14", email: `avery${suffix}@example.com`, cellPhone: "(555) 010-4401" },
            { firstName: BLAIR, lastName: FAMILY, roleId: SPOUSE, email: `blair${suffix}@example.com`, cellPhone: "(555) 010-4402" },
            { firstName: CASEY, lastName: FAMILY, roleId: CHILD, birthDate: "2012-05-06", cellPhone: "(555) 010-4403" },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
            setOwnDetails(household.ids[BLAIR], { workPhone: BLAIR_WORK });
        });
        createHousehold({ name: SINGLE_FAMILY, address1: "3 Birch Lane", city: "Springfield", homePhone: SINGLE_HOME_PHONE }, [
            { firstName: DORIAN, lastName: SINGLE_FAMILY, roleId: HEAD, email: `dorian${suffix}@example.com`, cellPhone: "(555) 010-4404" },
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

    after(() => {
        cy.cleanupFamilies(familyIds);
        asAdmin("POST", SETTINGS_URL, { fields: { ...EVERY_FIELD, mailingAddress: false }, birthday: "withoutYear", anniversary: "withoutYear" });
        asAdmin("POST", "/admin/api/system/config/bPortalShowDirectory", { value: "0" });
    });

    it("shows everything until someone hides something", () => {
        entries().then((list) => {
            expect(entryOf(list, AVERY).address).to.include("12 Larch Row");
            expect(entryOf(list, AVERY).homePhone).to.eq(HOME_PHONE);
            expect(memberOf(list, DORIAN).email).to.eq(`dorian${suffix}@example.com`);
            expect(entryOf(list, AVERY).anniversary).to.contain("2001");
            expect(memberOf(list, AVERY).birthday).to.contain("1975");
            expect(memberOf(list, CASEY).birthday).to.contain("2012");
        });
    });

    it("hides the birthday of a person who hides it, and keeps the others'", () => {
        setDirectoryChoice(ids[CASEY], { listed: true, show: { birthday: false } });
        entries().then((list) => {
            expect(memberOf(list, CASEY).birthday).to.eq("");
            expect(memberOf(list, CASEY).cellPhone).to.eq("(555) 010-4403");
            expect(memberOf(list, AVERY).birthday).to.contain("1975");
            expect(entryOf(list, AVERY).anniversary).to.contain("2001");
        });
        setDirectoryChoice(ids[CASEY], { listed: true, show: { birthday: true } });
    });

    it("hides the family's wedding date when the spouse hides it, and keeps the birthdays", () => {
        setDirectoryChoice(ids[BLAIR], { listed: true, show: { wedding: false } });
        entries().then((list) => {
            expect(entryOf(list, AVERY).anniversary).to.eq("");
            expect(memberOf(list, AVERY).birthday).to.contain("1975");
            expect(memberOf(list, BLAIR).name).to.contain(BLAIR);
        });
        setDirectoryChoice(ids[BLAIR], { listed: true, show: { wedding: true } });
        entries().then((list) => {
            expect(entryOf(list, AVERY).anniversary).to.contain("2001");
        });
    });

    it("hides the family's wedding date when the head of household hides it", () => {
        setDirectoryChoice(ids[AVERY], { listed: true, show: { wedding: false } });
        entries().then((list) => {
            expect(entryOf(list, BLAIR).anniversary).to.eq("");
        });
        setDirectoryChoice(ids[AVERY], { listed: true, show: { wedding: true } });
    });

    it("hides a person's email and keeps the rest of their entry", () => {
        setDirectoryChoice(ids[DORIAN], { listed: true, show: { email: false } });
        entries().then((list) => {
            const dorian = memberOf(list, DORIAN);
            expect(dorian.email).to.eq("");
            expect(dorian.cellPhone).to.eq("(555) 010-4404");
            expect(entryOf(list, DORIAN).address).to.include("3 Birch Lane");
        });
        setDirectoryChoice(ids[DORIAN], { listed: true, show: { email: true } });
    });

    it("hides a spouse's work phone and keeps their cell phone and the family's home phone", () => {
        entries().then((list) => {
            expect(memberOf(list, BLAIR).workPhone).to.eq(BLAIR_WORK);
        });
        setDirectoryChoice(ids[BLAIR], { listed: true, show: { workPhone: false } });
        entries().then((list) => {
            expect(memberOf(list, BLAIR).workPhone).to.eq("");
            expect(memberOf(list, BLAIR).cellPhone).to.eq("(555) 010-4402");
            expect(memberOf(list, BLAIR).email).to.eq(`blair${suffix}@example.com`);
            expect(entryOf(list, AVERY).homePhone).to.eq(HOME_PHONE);
        });
        setDirectoryChoice(ids[BLAIR], { listed: true, show: { workPhone: true } });
    });

    it("hides the family's home phone when the head of household hides it, with a member's copy of it", () => {
        setOwnDetails(ids[BLAIR], { homePhone: "555.010.4400" });
        entries().then((list) => {
            expect(entryOf(list, AVERY).homePhone).to.eq(HOME_PHONE);
            expect(memberOf(list, BLAIR).homePhone, "the family's number, written another way, shows once").to.eq("");
        });
        setDirectoryChoice(ids[AVERY], { listed: true, show: { familyHomePhone: false } });
        entries().then((list) => {
            expect(entryOf(list, AVERY).homePhone).to.eq("");
            expect(memberOf(list, BLAIR).homePhone).to.eq("");
            expect(memberOf(list, AVERY).cellPhone).to.eq("(555) 010-4401");
            expect(entryOf(list, AVERY).address).to.include("12 Larch Row");
        });
        setDirectoryChoice(ids[AVERY], { listed: true, show: { familyHomePhone: true } });
    });

    it("keeps a member's copy of the family's home phone out when Family Home Phone is off", () => {
        setOwnDetails(ids[BLAIR], { homePhone: "555.010.4400" });
        asAdmin("POST", SETTINGS_URL, { fields: { ...EVERY_FIELD, homePhone: false } }).its("status").should("eq", 200);
        entries().then((list) => {
            expect(entryOf(list, AVERY).homePhone).to.eq("");
            expect(memberOf(list, BLAIR).homePhone, "the family's number, under Personal Home Phone").to.eq("");
        });
        asAdmin("POST", SETTINGS_URL, { fields: EVERY_FIELD }).its("status").should("eq", 200);
        setOwnDetails(ids[BLAIR], { homePhone: "" });
    });

    it("keeps a member's own home phone to them", () => {
        setOwnDetails(ids[BLAIR], { homePhone: "(555) 010-4499" });
        setDirectoryChoice(ids[AVERY], { listed: true, show: { familyHomePhone: false } });
        entries().then((list) => {
            expect(entryOf(list, AVERY).homePhone).to.eq("");
            expect(memberOf(list, BLAIR).homePhone).to.eq("(555) 010-4499");
        });
        setDirectoryChoice(ids[BLAIR], { listed: true, show: { homePhone: false } });
        entries().then((list) => {
            expect(memberOf(list, BLAIR).homePhone).to.eq("");
        });
        setDirectoryChoice(ids[BLAIR], { listed: true, show: { homePhone: true } });
        setDirectoryChoice(ids[AVERY], { listed: true, show: { familyHomePhone: true } });
        setOwnDetails(ids[BLAIR], { homePhone: "" });
    });

    it("shows a one-person entry's own home phone under Personal Home Phone, not Family Home Phone", () => {
        setOwnDetails(ids[DORIAN], { homePhone: "(555) 010-4490" });
        asAdmin("POST", SETTINGS_URL, { fields: { ...EVERY_FIELD, personalPhone: false } }).its("status").should("eq", 200);
        entries().then((list) => {
            expect(entryOf(list, DORIAN).kind).to.eq("person");
            expect(entryOf(list, DORIAN).homePhone, "Dorian's own number, with Personal Home Phone off").to.eq("");
            expect(memberOf(list, DORIAN).homePhone).to.eq("");
        });
        asAdmin("POST", SETTINGS_URL, { fields: { ...EVERY_FIELD, homePhone: false } }).its("status").should("eq", 200);
        entries().then((list) => {
            expect(entryOf(list, DORIAN).homePhone, "Dorian's own number, with Family Home Phone off").to.eq("(555) 010-4490");
        });
        setOwnDetails(ids[DORIAN], { homePhone: "0" });
        setDirectoryChoice(ids[DORIAN], { listed: true, show: { familyHomePhone: false } });
        entries().then((list) => {
            expect(entryOf(list, DORIAN).homePhone, "Dorian's own \"0\", never the hidden family number").to.eq("0");
        });
        setDirectoryChoice(ids[DORIAN], { listed: true, show: { familyHomePhone: true } });
        asAdmin("POST", SETTINGS_URL, { fields: EVERY_FIELD }).its("status").should("eq", 200);
        setOwnDetails(ids[DORIAN], { homePhone: "" });
    });

    it("fills none of a person's own address, and adds no mailing address, from a family address the head of household hides", () => {
        entries().then((list) => {
            const entry = entryOf(list, EMERY);
            expect(entry.kind).to.eq("person");
            expect(entry.address.join(" ")).to.contain("8 Sorrel Court").and.contain("Shelbyville").and.contain("Unit 9");
            expect(entry.mailingAddress.join(" ")).to.contain("PO Box 77");
        });
        setDirectoryChoice(ids[EMERY], { show: { familyAddress: false } });
        entries().then((list) => {
            const entry = entryOf(list, EMERY);
            expect(entry.address.join(" ")).to.contain("8 Sorrel Court").and.contain("Shelbyville").and.not.contain("Unit 9");
            expect(entry.mailingAddress).to.deep.eq([]);
        });
        setDirectoryChoice(ids[EMERY], { show: { familyAddress: true } });
    });

    it("keeps the family's addresses out when the head of household who left the directory hides them", () => {
        setDirectoryChoice(ids[AVERY], { listed: false, show: { familyAddress: false } });
        entries().then((list) => {
            const entry = entryOf(list, BLAIR);
            expect(entry.members.map((member) => member.name).join(" ")).to.not.contain(AVERY);
            expect(entry.address).to.deep.eq([]);
            expect(entry.mailingAddress).to.deep.eq([]);
            expect(entry.homePhone).to.eq(HOME_PHONE);
        });
        setDirectoryChoice(ids[AVERY], { listed: true, show: { familyAddress: true } });
        entries().then((list) => {
            expect(entryOf(list, AVERY).address).to.include("12 Larch Row");
        });
    });
});
