/// <reference types="cypress" />

import { storedDirectoryNotes } from "../../../../support/directory-listing-fixtures";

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
