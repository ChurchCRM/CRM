/// <reference types="cypress" />
import { storedDirectoryNotes } from "../../../../support/directory-listing-fixtures";
import { CHILD, createHousehold, HEAD, SPOUSE, setDirectoryChoice, setOwnAddress, setOwnDetails } from "../../../../support/directory-listing";
import { clearAwaitingReview, markAwaitingReview } from "../../../../support/member-sign-in-fixtures";
import { buildBlankPng } from "../../../../support/synthetic-png";

// private.portal.directory.spec.js
{
describe("private.portal.directory", () => {
/**
 * GET /api/portal/directory and the directory photos, plus the admin settings behind them.
 *
 * Seed facts: Mathew Campbell (2) is a Member in the Campbell family with Albert (5), born
 * 15 June 1970, with a photo. Lena Black (100) is a Regular Attender with a photo. Salvador
 * Berry (68) is a deceased Member; Kathryn Ray (18) is a Member of the deactivated Ray family;
 * Mark Smith (104) is Unassigned and awaiting review. The Riley family (18) married on
 * 22 December 2010.
 */
const MEMBER = 2;
const ALBERT_CAMPBELL = 5;
const REGULAR_ATTENDER = 100;
const DECEASED_MEMBER = 68;
const MEMBER_OF_DEACTIVATED_FAMILY = 18;
const AWAITING_REVIEW = 104;
const CAMPBELL_FAMILY = 1;
const RILEY_FAMILY = 18;

const MEMBER_CLASSIFICATION = 1;
const REGULAR_ATTENDER_CLASSIFICATION = 2;
const UNASSIGNED = 0;

const DIRECTORY_URL = "/api/portal/directory";
const SETTINGS_URL = "/admin/api/member-portal/directory";

const DEFAULTS = {
    listed: [MEMBER_CLASSIFICATION],
    viewers: [MEMBER_CLASSIFICATION],
    fields: {
        address: true,
        mailingAddress: false,
        homePhone: true,
        personalPhone: true,
        workPhone: true,
        cellPhone: true,
        email: true,
        workEmail: true,
        photo: true,
    },
    birthday: "withoutYear",
    anniversary: "withoutYear",
    browse: true,
};
const EVERY_CLASSIFICATION = [0, 1, 2, 3, 4, 5];

const adminKey = () => Cypress.testEnv("admin.api.key");

const asAdmin = (method, url, body) =>
    cy.request({
        method,
        url,
        headers: { "content-type": "application/json", "x-api-key": adminKey() },
        body,
        failOnStatusCode: false,
    });

const saveSettings = (settings) => asAdmin("POST", SETTINGS_URL, settings);
const setSwitch = (on) => asAdmin("POST", "/admin/api/system/config/bPortalShowDirectory", { value: on ? "1" : "0" });

const getAs = (who, url) => {
    cy.useMemberSession(who);
    return cy.request({ url, failOnStatusCode: false });
};

const entriesOf = (body) => body.groups.flatMap((group) => group.entries);
const peopleOf = (body) => entriesOf(body).flatMap((entry) => entry.members);
const personOf = (body, id) => peopleOf(body).find((person) => person.id === id);

before(() => {
    cy.rememberTestEnv(["admin.api.key", "user.api.key"]);
});

describe("Member Portal directory API", () => {
    beforeEach(() => {
        saveSettings(DEFAULTS).its("status").should("eq", 200);
        setSwitch(true).its("status").should("eq", 200);
    });

    after(() => {
        saveSettings(DEFAULTS);
        setSwitch(false);
    });

    it("refuses an API key", () => {
        cy.request({ url: DIRECTORY_URL, headers: { "x-api-key": adminKey() }, failOnStatusCode: false })
            .its("status")
            .should("eq", 403);
    });

    it("answers 404 while the directory is switched off", () => {
        setSwitch(false);
        getAs(MEMBER, DIRECTORY_URL).its("status").should("eq", 404);
    });

    it("answers 403 to a member whose classification may not see it, from the next request on", () => {
        getAs(REGULAR_ATTENDER, DIRECTORY_URL).its("status").should("eq", 403);

        saveSettings({ viewers: [MEMBER_CLASSIFICATION, REGULAR_ATTENDER_CLASSIFICATION] });
        getAs(REGULAR_ATTENDER, DIRECTORY_URL).its("status").should("eq", 200);

        saveSettings({ viewers: [MEMBER_CLASSIFICATION] });
        getAs(REGULAR_ATTENDER, DIRECTORY_URL).its("status").should("eq", 403);
    });

    it("lists living, active, reviewed people of the listed classifications only", () => {
        getAs(MEMBER, DIRECTORY_URL).then(({ status, body }) => {
            expect(status).to.eq(200);
            const ids = peopleOf(body).map((person) => person.id);
            expect(ids).to.include(MEMBER);
            expect(ids).to.not.include.members([REGULAR_ATTENDER, DECEASED_MEMBER, MEMBER_OF_DEACTIVATED_FAMILY]);
        });

        saveSettings({ listed: [UNASSIGNED] });
        getAs(MEMBER, DIRECTORY_URL).then(({ body }) => {
            const ids = peopleOf(body).map((person) => person.id);
            expect(ids).to.not.include(MEMBER);
            expect(ids).to.not.include(AWAITING_REVIEW);
        });
    });

    it("hides a member's home phone that is the family's number typed another way", () => {
        getAs(MEMBER, DIRECTORY_URL).then(({ body }) => {
            const campbell = entriesOf(body).find((entry) => entry.kind === "family" && entry.id === CAMPBELL_FAMILY);
            expect(campbell.homePhone).to.eq("(728) 139-0768");
            // Mathew's own number is "(728)-139-0768": the same digits.
            expect(personOf(body, MEMBER).homePhone).to.eq("");
            // Albert's is a different number, so it stays.
            expect(personOf(body, ALBERT_CAMPBELL).homePhone).to.eq("(389) 860-7800");
        });
    });

    it("groups a family with two or more listed members, head first", () => {
        getAs(MEMBER, DIRECTORY_URL).then(({ body }) => {
            const campbell = entriesOf(body).find((entry) => entry.kind === "family" && entry.id === CAMPBELL_FAMILY);
            expect(campbell.name).to.eq("Campbell, Mathew");
            expect(campbell.members.map((person) => person.id)).to.deep.eq([MEMBER, ALBERT_CAMPBELL]);
        });
    });

    it("sends only the fields the administrator switches on", () => {
        saveSettings({ fields: { address: false, homePhone: false, cellPhone: false, email: false, photo: false } });
        getAs(MEMBER, DIRECTORY_URL).then(({ body }) => {
            entriesOf(body).forEach((entry) => {
                expect(entry.address, entry.name).to.deep.eq([]);
                expect(entry.homePhone, entry.name).to.eq("");
                expect(entry.photoUrl, entry.name).to.eq("");
            });
            peopleOf(body).forEach((person) => {
                expect(person.cellPhone, person.name).to.eq("");
                expect(person.email, person.name).to.eq("");
                expect(person.photoUrl, person.name).to.eq("");
            });
        });
    });

    it("shows birthdays and anniversaries with the year, without it, or not at all", () => {
        saveSettings({ birthday: "withYear", anniversary: "withYear" });
        getAs(MEMBER, DIRECTORY_URL).then(({ body }) => {
            expect(personOf(body, MEMBER).birthday).to.contain("1970");
            expect(entriesOf(body).find((entry) => entry.id === RILEY_FAMILY && entry.kind === "family").anniversary).to.contain("2010");
        });

        saveSettings({ birthday: "withoutYear", anniversary: "withoutYear" });
        getAs(MEMBER, DIRECTORY_URL).then(({ body }) => {
            expect(personOf(body, MEMBER).birthday).to.match(/15/).and.not.contain("1970");
            const riley = entriesOf(body).find((entry) => entry.id === RILEY_FAMILY && entry.kind === "family");
            expect(riley.anniversary).to.match(/22/).and.not.contain("2010");
        });

        saveSettings({ birthday: "hidden", anniversary: "hidden" });
        getAs(MEMBER, DIRECTORY_URL).then(({ body }) => {
            peopleOf(body).forEach((person) => expect(person.birthday, person.name).to.eq(""));
            entriesOf(body).forEach((entry) => expect(entry.anniversary, entry.name).to.eq(""));
        });
    });

    it("answers search only with nothing until two characters are typed", () => {
        saveSettings({ browse: false });
        getAs(MEMBER, DIRECTORY_URL).then(({ status, body }) => {
            expect(status).to.eq(200);
            expect(body.browse).to.eq(false);
            expect(body.groups).to.deep.eq([]);
        });
        getAs(MEMBER, `${DIRECTORY_URL}?q=c`).its("body.groups").should("deep.eq", []);
        getAs(MEMBER, `${DIRECTORY_URL}?q=campbell`).then(({ body }) => {
            const entries = entriesOf(body);
            expect(entries).to.not.be.empty;
            entries.forEach((entry) => expect(entry.searchText).to.contain("campbell"));
        });
    });

    it("answers search only with the first 20 matches, and says there are more", () => {
        saveSettings({ listed: EVERY_CLASSIFICATION });
        getAs(MEMBER, `${DIRECTORY_URL}?q=on`).then(({ body }) => {
            const everyMatch = entriesOf(body).map((entry) => `${entry.kind}-${entry.id}`);
            expect(everyMatch.length, "matches while browsing").to.be.greaterThan(20);

            saveSettings({ browse: false });
            getAs(MEMBER, `${DIRECTORY_URL}?q=on`).then(({ body: searched }) => {
                expect(searched.truncated).to.eq(true);
                expect(entriesOf(searched).map((entry) => `${entry.kind}-${entry.id}`)).to.deep.eq(everyMatch.slice(0, 20));
            });
        });
    });

    it("serves the photo of a listed person and nobody else's", () => {
        getAs(MEMBER, `${DIRECTORY_URL}/person/${MEMBER}/photo`).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.headers["cache-control"]).to.contain("no-store");
        });
        getAs(MEMBER, `${DIRECTORY_URL}/person/${REGULAR_ATTENDER}/photo`).its("status").should("eq", 404);
        getAs(MEMBER, `${DIRECTORY_URL}/family/${RILEY_FAMILY}/photo`).its("status").should("eq", 404);

        saveSettings({ fields: { photo: false } });
        getAs(MEMBER, `${DIRECTORY_URL}/person/${MEMBER}/photo`).its("status").should("eq", 404);
    });
});

describe("Member Portal directory settings API", () => {
    after(() => {
        saveSettings(DEFAULTS);
    });

    it("keeps the parts a request leaves out", () => {
        saveSettings(DEFAULTS);
        saveSettings({ birthday: "hidden" }).then(({ status, body }) => {
            expect(status).to.eq(200);
            expect(body.settings).to.deep.eq({ ...DEFAULTS, birthday: "hidden" });
        });
        asAdmin("GET", SETTINGS_URL).its("body.settings.birthday").should("eq", "hidden");
    });

    [
        ["an unknown classification", { listed: [99] }],
        ["classifications that are not a list", { viewers: "1,2" }],
        ["an unknown field", { fields: { shoeSize: true } }],
        ["a field that is not true or false", { fields: { email: "yes" } }],
        ["an unknown date choice", { anniversary: "sometimes" }],
        ["browse that is not true or false", { browse: "no" }],
        ["an unknown setting", { everyone: true }],
    ].forEach(([what, body]) => {
        it(`refuses ${what} and saves nothing`, () => {
            saveSettings(DEFAULTS);
            saveSettings(body).its("status").should("eq", 400);
            asAdmin("GET", SETTINGS_URL).its("body.settings").should("deep.eq", DEFAULTS);
        });
    });

    it("is for administrators only", () => {
        cy.request({ url: SETTINGS_URL, headers: { "x-api-key": Cypress.testEnv("user.api.key") }, failOnStatusCode: false })
            .its("status")
            .should("be.oneOf", [401, 403]);
    });
});

describe("A member's own directory listing API", () => {
    const choose = (body) => {
        cy.useMemberSession(REGULAR_ATTENDER);
        return cy.request("/portal/profile/directory").then(({ body: page }) =>
            cy.request({
                method: "POST",
                url: "/api/portal/me/directory",
                body,
                failOnStatusCode: false,
                headers: { "content-type": "application/json", "X-CSRF-Token": page.match(/name="csrf_token"\s+value="([a-f0-9]+)"/i)[1] },
            }),
        );
    };
    const savedChoice = () => getAs(REGULAR_ATTENDER, "/api/portal/me").its("body.profile.directory");

    after(() => {
        choose({ listed: true });
    });

    it("refuses an API key", () => {
        asAdmin("POST", "/api/portal/me/directory", { listed: false }).its("status").should("eq", 403);
    });

    it("saves the member's choice and reports it on their profile", () => {
        // Lena is a spouse: her own details and the wedding date, not the family's address or home phone.
        const everythingShown = { address: true, homePhone: true, cellPhone: true, workPhone: true, email: true, workEmail: true, birthday: true, wedding: true };
        savedChoice().then((directory) => {
            expect(Cypress._.omit(directory, "values")).to.deep.eq({ listed: true, show: everythingShown, summary: "Listed" });
            expect(directory.values).to.be.an("object");
        });
        choose({ listed: false }).then(({ status, body }) => {
            expect(status).to.eq(200);
            expect(body.success).to.eq(true);
            expect(body.changed).to.eq(true);
            expect(Cypress._.omit(body.directory, "values")).to.deep.eq({ listed: false, show: everythingShown, summary: "Not listed" });
        });
        savedChoice().its("listed").should("eq", false);
        choose({ listed: false }).its("body.changed").should("eq", false);
        choose({ listed: true }).its("body.directory.listed").should("eq", true);
        choose({ listed: true, show: { email: false } }).its("body.directory.summary").should("eq", "Listed; hides email");
        choose({ listed: true, show: { email: true, birthday: false, workPhone: false } })
            .its("body.directory.summary")
            .should("eq", "Listed; hides work phone, birthday");
        choose({ listed: true, show: { birthday: true, workPhone: true } }).its("body.directory.summary").should("eq", "Listed");
        // Each change is noted on her timeline as an English sentence and English detail words.
        storedDirectoryNotes(REGULAR_ATTENDER)
            .invoke("slice", -5)
            .should("deep.eq", [
                { sentence: "Directory (via the Member Portal): Not listed", values: [] },
                { sentence: "Directory (via the Member Portal): Listed", values: [] },
                { sentence: "Directory (via the Member Portal): Listed; hides %s", values: [["email"]] },
                { sentence: "Directory (via the Member Portal): Listed; hides %s", values: [["work phone", "birthday"]] },
                { sentence: "Directory (via the Member Portal): Listed", values: [] },
            ]);
    });

    it("answers a request with nothing in it with the current choice, and keeps what a request leaves out", () => {
        choose({ listed: false }).its("body.changed").should("eq", true);
        choose({}).then(({ status, body }) => {
            expect(status).to.eq(200);
            expect(body.changed).to.eq(false);
            expect(body.directory.listed).to.eq(false);
        });
        // A page opened before that change sends only the birthday the member changed.
        choose({ show: { birthday: false } }).its("body.directory.summary").should("eq", "Not listed; hides birthday");
        choose({ listed: true, show: { birthday: true } }).its("body.directory.summary").should("eq", "Listed");
    });

    it("answers 409 to the family's details from someone who is not the head of household, and saves nothing", () => {
        cy.makePrivateAdminAPICall("GET", `/api/person/${REGULAR_ATTENDER}`, null, 200).then(({ body: person }) => {
            choose({ show: { familyHomePhone: false }, familyId: Number(person.FamId) }).then(({ status, body }) => {
                expect(status).to.eq(409);
                expect(body.message).to.contain("you are not the head of your family now");
            });
            choose({ show: { familyHomePhone: false }, familyId: Number(person.FamId) + 1 }).then(({ status, body }) => {
                expect(status).to.eq(409);
                expect(body.message).to.eq("Your family has changed since this page was opened. Reload the page and choose again.");
            });
        });
        savedChoice().its("summary").should("eq", "Listed");
    });

    it("binds the wedding date to the family the page showed", () => {
        cy.makePrivateAdminAPICall("GET", `/api/person/${REGULAR_ATTENDER}`, null, 200).then(({ body: person }) => {
            choose({ show: { wedding: false } }).then(({ status, body }) => {
                expect(status).to.eq(400);
                expect(body.message).to.contain("Send familyId");
            });
            // The stored value from another family: nothing would change, and it is still refused.
            choose({ show: { wedding: true }, familyId: Number(person.FamId) + 1 }).then(({ status, body }) => {
                expect(status).to.eq(409);
                expect(body.message).to.eq("Your family has changed since this page was opened. Reload the page and choose again.");
            });
            choose({ show: { wedding: false }, familyId: Number(person.FamId) }).its("body.directory.summary").should("eq", "Listed; hides wedding date");
            choose({ show: { wedding: true }, familyId: Number(person.FamId) }).its("body.directory.summary").should("eq", "Listed");
        });
    });

    [
        ["listed that is not true or false", { listed: "no" }],
        ["a setting for someone else", { listed: false, personId: MEMBER }],
        ["a show value that is not true or false", { listed: false, show: { birthday: 0 } }],
        ["the old phone setting", { listed: false, show: { phone: false } }],
        ["the family's home phone without the family", { listed: false, show: { familyHomePhone: false } }],
        ["the family's addresses without the family", { listed: false, show: { familyAddress: false } }],
        ["a familyId that is not a number", { listed: false, show: { familyAddress: false }, familyId: "1" }],
    ].forEach(([what, body]) => {
        it(`refuses ${what} and saves nothing`, () => {
            choose(body).its("status").should("eq", 400);
            savedChoice().its("listed").should("eq", true);
        });
    });
});
});
}

// private.portal.directory-hidden-fields.spec.js
{
describe("private.portal.directory-hidden-fields", () => {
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
});
}

// private.portal.directory-households.spec.js
{
describe("private.portal.directory-households", () => {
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
});
}

// private.portal.directory-opt-out.spec.js
{
describe("private.portal.directory-opt-out", () => {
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
});
}
