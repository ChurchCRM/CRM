/// <reference types="cypress" />

import { CHILD, createHousehold, HEAD, SPOUSE, setDirectoryChoice } from "../../../../support/directory-listing";
import { buildBlankPng } from "../../../../support/synthetic-png";

// Mathew Campbell (2) is a seeded Member who may open the directory.
const VIEWER = 2;
const DIRECTORY_URL = "/api/portal/directory";
const SETTINGS_URL = "/admin/api/member-portal/directory";

const suffix = Cypress._.random(1e5, 1e6);
const FAMILY = `Quillon${suffix}`;
const SINGLE_FAMILY = `Brennick${suffix}`;
const AVERY = `Avery${suffix}`;
const BLAIR = `Blair${suffix}`;
const CASEY = `Casey${suffix}`;
const DORIAN = `Dorian${suffix}`;

const asAdmin = (method, url, body) =>
    cy.request({
        method,
        url,
        headers: { "content-type": "application/json", "x-api-key": Cypress.testEnv("admin.api.key") },
        body,
        failOnStatusCode: false,
    });

const directory = (query = "") => {
    cy.useMemberSession(VIEWER);
    return cy.request({ url: `${DIRECTORY_URL}${query}`, failOnStatusCode: false });
};

const entriesOf = (body) => body.groups.flatMap((group) => group.entries);
const peopleOf = (body) => entriesOf(body).flatMap((entry) => entry.members);

before(() => {
    cy.rememberTestEnv(["admin.api.key"]);
});

describe("Member Portal directory: people who opted out", () => {
    const familyIds = [];
    const ids = {};

    before(() => {
        asAdmin("POST", SETTINGS_URL, { listed: [1], viewers: [1], browse: true, fields: { photo: true } }).its("status").should("eq", 200);
        asAdmin("POST", "/admin/api/system/config/bPortalShowDirectory", { value: "1" }).its("status").should("eq", 200);

        createHousehold({ name: FAMILY, address1: "12 Larch Row", city: "Springfield" }, [
            { firstName: AVERY, lastName: FAMILY, roleId: HEAD, birthDate: "1975-03-04" },
            { firstName: BLAIR, lastName: FAMILY, roleId: SPOUSE, birthDate: "1977-08-09" },
            { firstName: CASEY, lastName: FAMILY, roleId: CHILD, birthDate: "2012-05-06" },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
        });
        createHousehold({ name: SINGLE_FAMILY }, [{ firstName: DORIAN, lastName: SINGLE_FAMILY, roleId: HEAD }]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
        });
        cy.wrap(buildBlankPng(40, 40)).then((imgBase64) => {
            [BLAIR, DORIAN].forEach((name) => cy.makePrivateAdminAPICall("POST", `/api/person/${ids[name]}/photo`, { imgBase64 }, 200));
        });
        cy.then(() => {
            setDirectoryChoice(ids[BLAIR], { listed: false });
            setDirectoryChoice(ids[DORIAN], { listed: false });
        });
    });

    after(() => {
        cy.cleanupFamilies(familyIds);
        asAdmin("POST", "/admin/api/system/config/bPortalShowDirectory", { value: "0" });
    });

    it("leaves the person out of the family entry and keeps the rest of the family", () => {
        directory().then(({ status, body }) => {
            expect(status).to.eq(200);
            const family = entriesOf(body).find((entry) => entry.kind === "family" && entry.id === familyIds[0]);
            expect(family.name).to.eq(`${FAMILY}, ${AVERY}`);
            expect(family.members.map((person) => person.id)).to.deep.eq([ids[AVERY], ids[CASEY]]);
            expect(peopleOf(body).map((person) => person.id)).to.not.include.members([ids[BLAIR], ids[DORIAN]]);
        });
    });

    it("finds nobody by the name of someone who opted out, browsing or search only", () => {
        directory(`?q=${BLAIR}`).its("body.groups").should("deep.eq", []);
        asAdmin("POST", SETTINGS_URL, { browse: false });
        directory(`?q=${DORIAN}`).its("body.groups").should("deep.eq", []);
        directory(`?q=${AVERY}`).then(({ body }) => {
            expect(peopleOf(body).map((person) => person.id)).to.include(ids[AVERY]);
            expect(entriesOf(body).every((entry) => !entry.searchText.includes(BLAIR.toLowerCase()))).to.eq(true);
        });
        asAdmin("POST", SETTINGS_URL, { browse: true });
    });

    it("serves no photo of someone who opted out", () => {
        directory(`/person/${ids[BLAIR]}/photo`).its("status").should("eq", 404);
        directory(`/person/${ids[DORIAN]}/photo`).its("status").should("eq", 404);
    });

    it("lists the person again once they choose to be listed", () => {
        setDirectoryChoice(ids[DORIAN], { listed: true });
        directory().then(({ body }) => {
            expect(peopleOf(body).map((person) => person.id)).to.include(ids[DORIAN]);
        });
        directory(`/person/${ids[DORIAN]}/photo`).its("status").should("eq", 200);
        setDirectoryChoice(ids[DORIAN], { listed: false });
    });
});
