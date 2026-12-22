/// <reference types="cypress" />

import { CHILD, createHousehold, HEAD, SPOUSE, setDirectoryChoice } from "../../../../support/directory-listing";
import { pointAtMissingFamily } from "../../../../support/directory-listing-fixtures";
import { clearAwaitingReview, markAwaitingReview } from "../../../../support/member-sign-in-fixtures";
import { buildBlankPng } from "../../../../support/synthetic-png";

// Mathew Campbell (2) is a seeded Member who may open the directory.
const VIEWER = 2;
const DIRECTORY_URL = "/api/portal/directory";
const SETTINGS_URL = "/admin/api/member-portal/directory";

const suffix = Cypress._.random(1e5, 1e6);
const FAMILY = `Quillon${suffix}`;
const CHILDREN_ONLY = `Brennick${suffix}`;
const AVERY = `Avery${suffix}`;
const BLAIR = `Blair${suffix}`;
const CASEY = `Casey${suffix}`;
const DORIAN = `Dorian${suffix}`;
const EMBER = `Ember${suffix}`;
const PENDING_FAMILY = `Fenwick${suffix}`;
const GARNET = `Garnet${suffix}`;
const HOLLIS = `Hollis${suffix}`;
const IVO = `Ivo${suffix}`;

const asAdmin = (method, url, body) =>
    cy.request({
        method,
        url,
        headers: { "content-type": "application/json", "x-api-key": Cypress.testEnv("admin.api.key") },
        body,
        failOnStatusCode: false,
    });

const directory = (path = "") => {
    cy.useMemberSession(VIEWER);
    return cy.request({ url: `${DIRECTORY_URL}${path}`, failOnStatusCode: false });
};
const entries = () => directory().then(({ body }) => body.groups.flatMap((group) => group.entries));
const listedIds = () => entries().then((list) => list.flatMap((entry) => entry.members.map((member) => member.id)));

before(() => {
    cy.rememberTestEnv(["admin.api.key"]);
});

describe("Member Portal directory: households with someone left out", () => {
    const familyIds = [];
    const ids = {};
    const familyEntry = () => entries().then((list) => list.find((entry) => entry.kind === "family" && entry.id === familyIds[0]));

    before(() => {
        asAdmin("POST", SETTINGS_URL, { listed: [1], viewers: [1], browse: true, fields: { photo: true }, anniversary: "withYear" })
            .its("status")
            .should("eq", 200);
        asAdmin("POST", "/admin/api/system/config/bPortalShowDirectory", { value: "1" }).its("status").should("eq", 200);

        createHousehold({ name: FAMILY, address1: "12 Larch Row", city: "Springfield", weddingDate: "2001-06-09" }, [
            { firstName: AVERY, lastName: FAMILY, roleId: HEAD, birthDate: "1975-03-04" },
            { firstName: BLAIR, lastName: FAMILY, roleId: SPOUSE, birthDate: "1977-08-09" },
            { firstName: CASEY, lastName: FAMILY, roleId: CHILD, birthDate: "2012-05-06" },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
        });
        createHousehold({ name: PENDING_FAMILY }, [
            { firstName: GARNET, lastName: PENDING_FAMILY, roleId: HEAD, birthDate: "1974-04-05" },
            { firstName: HOLLIS, lastName: PENDING_FAMILY, roleId: SPOUSE, birthDate: "1979-06-07" },
            { firstName: IVO, lastName: PENDING_FAMILY, roleId: CHILD, birthDate: "2013-09-10" },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
        });
        createHousehold({ name: CHILDREN_ONLY }, [
            { firstName: DORIAN, lastName: CHILDREN_ONLY, roleId: CHILD, birthDate: "2010-01-02" },
            { firstName: EMBER, lastName: CHILDREN_ONLY, roleId: CHILD, birthDate: "2011-02-03" },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
        });
        cy.wrap(buildBlankPng(40, 40)).then((imgBase64) => {
            cy.then(() => cy.makePrivateAdminAPICall("POST", `/api/family/${familyIds[0]}/photo`, { imgBase64 }, 200));
        });
    });

    after(() => {
        cy.cleanupFamilies(familyIds);
        asAdmin("POST", SETTINGS_URL, { anniversary: "withoutYear" });
        asAdmin("POST", "/admin/api/system/config/bPortalShowDirectory", { value: "0" });
    });

    it("shows the family photo and anniversary while everyone is listed", () => {
        familyEntry().then((entry) => {
            expect(entry.anniversary).to.not.eq("");
            expect(entry.photoUrl).to.not.eq("");
        });
        directory(`/family/${familyIds[0]}/photo`).its("status").should("eq", 200);
    });

    it("drops the family photo and anniversary when a spouse leaves the directory", () => {
        setDirectoryChoice(ids[BLAIR], { listed: false });
        familyEntry().then((entry) => {
            expect(entry.members.map((member) => member.id)).to.deep.eq([ids[AVERY], ids[CASEY]]);
            expect(entry.anniversary).to.eq("");
            expect(entry.photoUrl).to.eq("");
            expect(entry.address).to.include("12 Larch Row");
        });
        directory(`/family/${familyIds[0]}/photo`).its("status").should("eq", 404);
    });

    it("leaves the children out once every adult of the family has left", () => {
        setDirectoryChoice(ids[AVERY], { listed: false });
        listedIds().then((listed) => {
            [AVERY, BLAIR, CASEY].forEach((name) => expect(listed, name).to.not.include(ids[name]));
        });
        directory(`/person/${ids[CASEY]}/photo`).its("status").should("eq", 404);

        setDirectoryChoice(ids[AVERY], { listed: true });
        setDirectoryChoice(ids[BLAIR], { listed: true });
        listedIds().should("include.members", [ids[AVERY], ids[BLAIR], ids[CASEY]]);
        familyEntry().its("anniversary").should("not.eq", "");
    });

    it("leaves the children out when every approved adult has left, whoever still waits for approval", () => {
        listedIds().should("include.members", [ids[GARNET], ids[HOLLIS], ids[IVO]]);

        markAwaitingReview(ids[HOLLIS]);
        setDirectoryChoice(ids[GARNET], { listed: false });
        listedIds().then((listed) => {
            [GARNET, HOLLIS, IVO].forEach((name) => expect(listed, name).to.not.include(ids[name]));
        });

        clearAwaitingReview([ids[HOLLIS]]);
        listedIds().should("include.members", [ids[HOLLIS], ids[IVO]]);
        setDirectoryChoice(ids[GARNET], { listed: true });
    });

    it("goes by each person's own choice in a family without adults", () => {
        setDirectoryChoice(ids[DORIAN], { listed: false });
        listedIds().then((listed) => {
            expect(listed).to.include(ids[EMBER]);
            expect(listed).to.not.include(ids[DORIAN]);
        });
    });
});

describe("Member Portal directory: a household whose family row is gone", () => {
    const VANISHED = `Vanmere${suffix}`;
    const JUNO = `Juno${suffix}`;
    const KESTREL = `Kestrel${suffix}`;
    const LARK = `Lark${suffix}`;
    const ids = {};
    let familyId;

    before(() => {
        asAdmin("POST", SETTINGS_URL, { listed: [1], viewers: [1], browse: true, fields: { address: true } }).its("status").should("eq", 200);
        asAdmin("POST", "/admin/api/system/config/bPortalShowDirectory", { value: "1" }).its("status").should("eq", 200);
        createHousehold({ name: VANISHED, address1: "4 Vanished Row", city: "Springfield" }, [
            { firstName: JUNO, lastName: VANISHED, roleId: HEAD, birthDate: "1970-02-03" },
            { firstName: KESTREL, lastName: VANISHED, roleId: SPOUSE, birthDate: "1972-05-06" },
            { firstName: LARK, lastName: VANISHED, roleId: CHILD, birthDate: "2014-07-08" },
        ]).then((household) => {
            familyId = household.familyId;
            Object.assign(ids, household.ids);
        });
        cy.then(() => [JUNO, KESTREL, LARK].forEach((name) => pointAtMissingFamily(ids[name])));
    });

    after(() => {
        cy.cleanupPeople(Object.values(ids));
        cy.cleanupFamilies([familyId]);
        asAdmin("POST", "/admin/api/system/config/bPortalShowDirectory", { value: "0" });
    });

    it("lists the adults on their own, with no address, and leaves the children out", () => {
        listedIds().then((listed) => {
            expect(listed).to.include.members([ids[JUNO], ids[KESTREL]]);
            expect(listed).to.not.include(ids[LARK]);
        });
        entries().then((list) => {
            const adults = list.filter((entry) => entry.members.some((member) => [ids[JUNO], ids[KESTREL]].includes(member.id)));
            expect(adults.map((entry) => entry.kind)).to.deep.eq(["person", "person"]);
            adults.forEach((entry) => expect(entry.address).to.deep.eq([]));
        });
    });
});
