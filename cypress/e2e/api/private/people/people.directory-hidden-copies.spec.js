/// <reference types="cypress" />

import { createHousehold, HEAD, SPOUSE, setDirectoryChoice } from "../../../../support/directory-listing";
import { pointAtMissingFamily } from "../../../../support/directory-listing-fixtures";
import { saveFamilyEditor } from "../../../../support/family-editor";
import { createPersonInEditor, savePersonEditor } from "../../../../support/person-editor";

// Mathew Campbell (2) is a seeded Member who may open the directory.
const VIEWER = 2;
const suffix = Cypress._.random(1e5, 1e6);
const CITY = "Springfield";
const FAMILY_PHONE = "(555) 010-7700";
const FAMILY_STREET = "7 Hidden Way";
const MAILING_STREET = "PO Box 77";

const asAdmin = (url, body) =>
    cy.request({ method: "POST", url, headers: { "content-type": "application/json", "x-api-key": Cypress.testEnv("admin.api.key") }, body });

// What the person's directory choice shows; POST with nothing to change answers with it.
const shows = (personId) => cy.makePrivateAdminAPICall("POST", `/api/person/${personId}/directory`, {}, 200).its("body.directory.show");
const familyOf = (personId) =>
    cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).its("body.FamId").then(Number);

/** The Member Portal directory entry that lists someone whose name includes `name`. */
const portalEntry = (name) => {
    cy.useMemberSession(VIEWER);
    return cy
        .request("/api/portal/directory")
        .then(({ body }) => body.groups.flatMap((group) => group.entries).find((item) => item.members.some((person) => person.name.includes(name))));
};

/**
 * A family whose head hides its home phone and address, with a spouse who stores copies of both,
 * written another way. Yields `{ familyId, head, member }`.
 */
const hiddenHousehold = (tag) => {
    const name = `${tag}${suffix}`;
    const head = `${tag}head${suffix}`;
    const member = `${tag}mem${suffix}`;
    return createHousehold({ name, address1: FAMILY_STREET, city: CITY, homePhone: FAMILY_PHONE }, [
        { firstName: head, lastName: name, roleId: HEAD },
        { firstName: member, lastName: name, roleId: SPOUSE },
    ]).then(({ familyId, ids }) => {
        savePersonEditor(ids[member], { HomePhone: "555.010.7700", NoFormat_HomePhone: true, Address1: "7  hidden WAY", City: "springfield" })
            .its("status")
            .should("eq", 302);
        setDirectoryChoice(ids[head], { show: { familyAddress: false, familyHomePhone: false } });
        // The copies are the family's, so the member's own switches are still on.
        shows(ids[member]).should("include", { homePhone: true, address: true });
        return cy.wrap(null).then(() => ({ familyId, head: ids[head], member: ids[member] }));
    });
};

/** A family with its own home phone and address that it shows. Yields `{ familyId, head }`. */
const openHousehold = (tag) => {
    const name = `${tag}${suffix}`;
    const head = `${tag}head${suffix}`;
    return createHousehold({ name, address1: `${tag} Open Road`, city: CITY, homePhone: "(555) 010-7801" }, [{ firstName: head, lastName: name, roleId: HEAD }]).then(
        ({ familyId, ids }) => ({ familyId, head: ids[head] }),
    );
};

before(() => {
    cy.rememberTestEnv(["admin.api.key"]);
});

describe("Directory: a copy of a family's hidden home phone or address stays hidden when it stops being the family's", () => {
    const familyIds = [];
    const personIds = [];

    after(() => {
        cy.cleanupFamilies(familyIds);
        cy.cleanupPeople(personIds);
    });

    it("hides the copies of a member the person editor moves to another family", () => {
        hiddenHousehold("Movea").then(({ familyId, member }) => {
            familyIds.push(familyId);
            openHousehold("Moveb").then((other) => {
                familyIds.push(other.familyId);
                savePersonEditor(member, { Family: other.familyId, FamilyRole: SPOUSE }).its("status").should("eq", 302);
                familyOf(member).should("eq", other.familyId);
                shows(member).should("include", { homePhone: false, address: false });
            });
        });
    });

    it("gives a family the person editor makes from a member the hidden phone and address it takes", () => {
        hiddenHousehold("Newfam").then(({ familyId, member }) => {
            familyIds.push(familyId);
            savePersonEditor(member, { Family: -1, FamilyRole: HEAD }).its("status").should("eq", 302);
            familyOf(member).then((newFamilyId) => {
                expect(newFamilyId).to.not.eq(familyId);
                familyIds.push(newFamilyId);
            });
            shows(member).should("include", { familyHomePhone: false, familyAddress: false });
        });
    });

    it("hides a member's copy of the family's hidden mailing address when the person editor moves them out", () => {
        const name = `Mailmove${suffix}`;
        const head = `Mailmovehead${suffix}`;
        const member = `Mailmovemem${suffix}`;
        createHousehold({ name, address1: FAMILY_STREET, city: CITY, secondAddress: { address1: MAILING_STREET, city: CITY, isMailing: true } }, [
            { firstName: head, lastName: name, roleId: HEAD },
            { firstName: member, lastName: name, roleId: SPOUSE },
        ]).then(({ familyId, ids }) => {
            familyIds.push(familyId);
            savePersonEditor(ids[member], { Address1: "po box  77", City: "springfield" }).its("status").should("eq", 302);
            setDirectoryChoice(ids[head], { show: { familyAddress: false } });
            shows(ids[member]).should("include", { address: true });
            openHousehold("Mailkept").then((other) => {
                familyIds.push(other.familyId);
                savePersonEditor(ids[member], { Family: other.familyId, FamilyRole: SPOUSE }).its("status").should("eq", 302);
                shows(ids[member]).should("include", { address: false });
            });
        });
    });

    it("hides the copies of members left without a family when the family is deleted", () => {
        hiddenHousehold("Gone").then(({ familyId, head, member }) => {
            personIds.push(head, member);
            cy.makePrivateAdminAPICall("DELETE", `/api/family/${familyId}`, null, 200);
            familyOf(member).should("eq", 0);
            shows(member).should("include", { homePhone: false, address: false });
        });
    });

    it("hides the members' copies when the family editor changes the family's phone and address", () => {
        hiddenHousehold("Renum").then(({ familyId, member }) => {
            familyIds.push(familyId);
            saveFamilyEditor(familyId, { HomePhone: "(555) 010-7899", Address1: "70 Moved Lane" });
            shows(member).should("include", { homePhone: false, address: false });
        });
    });

    it("hides the copies of members a family merge moves into a family with another phone and address", () => {
        hiddenHousehold("Mergedup").then(({ familyId, member }) => {
            familyIds.push(familyId);
            openHousehold("Mergekept").then((kept) => {
                familyIds.push(kept.familyId);
                cy.makePrivateAdminAPICall("GET", `/admin/api/family-merge/preview?winner=${kept.familyId}&duplicate=${familyId}`, null, 200)
                    .its("body")
                    .then((plan) =>
                        cy.makePrivateAdminAPICall("POST", "/admin/api/family-merge", { winnerId: kept.familyId, duplicateId: familyId, planHash: plan.planHash }, 200),
                    );
                familyOf(member).should("eq", kept.familyId);
                shows(member).should("include", { homePhone: false, address: false });
            });
        });
    });

    it("hides the copies of the kept family's members when a family merge takes the other family's phone and address", () => {
        hiddenHousehold("Keeppick").then(({ familyId, member }) => {
            familyIds.push(familyId);
            openHousehold("Duppick").then((duplicate) => {
                familyIds.push(duplicate.familyId);
                cy.makePrivateAdminAPICall("GET", `/admin/api/family-merge/preview?winner=${familyId}&duplicate=${duplicate.familyId}`, null, 200)
                    .its("body")
                    .then((plan) =>
                        cy.makePrivateAdminAPICall(
                            "POST",
                            "/admin/api/family-merge",
                            { winnerId: familyId, duplicateId: duplicate.familyId, picks: { "family:HomePhone": "duplicate", "family:Address": "duplicate" }, planHash: plan.planHash },
                            200,
                        ),
                    );
                shows(member).should("include", { homePhone: false, address: false });
            });
        });
    });

    it("gives a family converted from a person the address and home phone the person hid", () => {
        createPersonInEditor({
            FirstName: `Convert${suffix}`, LastName: `Convert${suffix}`, Gender: 1, Classification: 1,
            Address1: "9 Loner Lane", City: CITY, HomePhone: "(555) 010-7803", NoFormat_HomePhone: true,
        }).then((personId) => {
            personIds.push(personId);
            setDirectoryChoice(personId, { show: { address: false, homePhone: false } });
            cy.makePrivateAdminAPICall("POST", `/admin/api/person/${personId}/convert-to-family`, {}, 200).its("body.family.id").then((newFamilyId) => {
                familyIds.push(Number(newFamilyId));
            });
            cy.makePrivateAdminAPICall("POST", `/api/person/${personId}/role/${HEAD}`, null, 200);
            shows(personId).should("include", { familyHomePhone: false, familyAddress: false });
        });
    });
});

describe("Member Portal directory: a person whose family row is gone", () => {
    const familyIds = [];
    const personIds = [];
    const NAME = `Strayed${suffix}`;

    const entry = () => portalEntry(NAME);

    before(() => {
        asAdmin("/admin/api/member-portal/directory", { listed: [1], viewers: [1], browse: true, fields: { address: true, homePhone: true } });
        asAdmin("/admin/api/system/config/bPortalShowDirectory", { value: "1" });
    });

    after(() => {
        cy.cleanupPeople(personIds);
        cy.cleanupFamilies(familyIds);
        asAdmin("/admin/api/system/config/bPortalShowDirectory", { value: "0" });
    });

    it("shows none of the address or home phone they hold", () => {
        createHousehold({ name: `Strayfam${suffix}`, address1: "3 Former Street", city: CITY, homePhone: "(555) 010-7804" }, [
            { firstName: NAME, lastName: `Strayfam${suffix}`, roleId: HEAD },
        ]).then(({ familyId, ids }) => {
            familyIds.push(familyId);
            personIds.push(ids[NAME]);
            savePersonEditor(ids[NAME], { HomePhone: "(555) 010-7805", Address1: "12 Own Street", City: CITY }).its("status").should("eq", 302);
            entry().then((found) => {
                expect(found.homePhone).to.eq("(555) 010-7805");
                expect(found.address.join(" ")).to.contain("12 Own Street");
            });
            pointAtMissingFamily(ids[NAME]);
            entry().then((found) => {
                expect(found.homePhone).to.eq("");
                expect(found.address).to.deep.eq([]);
            });
        });
    });
});

describe("Member Portal directory: a person whose address is the family's hidden mailing address", () => {
    const familyIds = [];
    const NAME = `Mailcopy${suffix}`;

    before(() => {
        asAdmin("/admin/api/member-portal/directory", { listed: [1], viewers: [1], browse: true, fields: { address: true, mailingAddress: true } });
        asAdmin("/admin/api/system/config/bPortalShowDirectory", { value: "1" });
    });

    after(() => {
        cy.cleanupFamilies(familyIds);
        asAdmin("/admin/api/system/config/bPortalShowDirectory", { value: "0" });
    });

    it("shows it only while both the family and the person show it", () => {
        const name = `Mailcopyfam${suffix}`;
        createHousehold({ name, address1: "5 Front Street", city: CITY, secondAddress: { address1: MAILING_STREET, city: CITY, isMailing: true } }, [
            { firstName: NAME, lastName: name, roleId: HEAD },
        ]).then(({ familyId, ids }) => {
            familyIds.push(familyId);
            savePersonEditor(ids[NAME], { Address1: "po box 77", City: CITY }).its("status").should("eq", 302);
            portalEntry(NAME).its("address").then((address) => expect(address.join(" ")).to.contain("po box 77"));
            setDirectoryChoice(ids[NAME], { show: { address: false } });
            portalEntry(NAME).its("address").should("deep.eq", []);
            setDirectoryChoice(ids[NAME], { show: { address: true, familyAddress: false } });
            portalEntry(NAME).then((found) => {
                expect(found.address).to.deep.eq([]);
                expect(found.mailingAddress).to.deep.eq([]);
            });
        });
    });
});

describe("Member Portal directory: a person whose home phone is the family's number", () => {
    const familyIds = [];
    const NAME = `Phonecopy${suffix}`;

    before(() => {
        asAdmin("/admin/api/member-portal/directory", { listed: [1], viewers: [1], browse: true, fields: { homePhone: true } });
        asAdmin("/admin/api/system/config/bPortalShowDirectory", { value: "1" });
    });

    after(() => {
        cy.cleanupFamilies(familyIds);
        asAdmin("/admin/api/system/config/bPortalShowDirectory", { value: "0" });
    });

    it("shows it only while both the family and the person show it", () => {
        const name = `Phonecopyfam${suffix}`;
        createHousehold({ name, address1: "6 Front Street", city: CITY, homePhone: "(555) 010-7806" }, [{ firstName: NAME, lastName: name, roleId: HEAD }]).then(
            ({ familyId, ids }) => {
                familyIds.push(familyId);
                savePersonEditor(ids[NAME], { HomePhone: "555.010.7806", NoFormat_HomePhone: true }).its("status").should("eq", 302);
                portalEntry(NAME).its("homePhone").should("not.be.empty");
                setDirectoryChoice(ids[NAME], { show: { homePhone: false } });
                portalEntry(NAME).its("homePhone").should("eq", "");
            },
        );
    });
});
