/// <reference types="cypress" />

import { CHILD, createHousehold, HEAD, SPOUSE } from "../../../../support/directory-listing";

const suffix = Cypress._.random(1e5, 1e6);
const FAMILY = `Quillon${suffix}`;
const AVERY = `Avery${suffix}`;
const BLAIR = `Blair${suffix}`;
const CASEY = `Casey${suffix}`;
const HOME_PHONE = "(555) 010-5500";
const OWN_DETAILS = { address: true, homePhone: true, cellPhone: true, workPhone: true, email: true, workEmail: true, birthday: true };
const EVERYTHING_SHOWN = { familyAddress: true, familyHomePhone: true, ...OWN_DETAILS, wedding: true };
// Staff made every choice here, so none carries the warning that the person took themselves out.
const listing = (listed, show, summary) => ({ listed, show, summary, selfOptOutDate: "", selfOptOutDateText: "" });
const withoutValues = (directory) => Cypress._.omit(directory, "values");

describe("POST /api/person/{id}/directory", () => {
    const familyIds = [];
    const ids = {};

    const choose = (body, status = 200, id = ids[AVERY]) => cy.makePrivateAdminAPICall("POST", `/api/person/${id}/directory`, body, status);
    // The family's details come with the family the form showed.
    const family = (body) => ({ ...body, familyId: familyIds[0] });

    before(() => {
        createHousehold({ name: FAMILY, address1: "12 Larch Row", city: "Springfield", homePhone: HOME_PHONE }, [
            { firstName: AVERY, lastName: FAMILY, roleId: HEAD, cellPhone: "(555) 010-5501", email: `avery${suffix}@example.com` },
            { firstName: BLAIR, lastName: FAMILY, roleId: SPOUSE, birthDate: "1980-02-03" },
            { firstName: CASEY, lastName: FAMILY, roleId: CHILD, birthDate: "2012-05-06" },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
        });
    });

    after(() => {
        cy.cleanupFamilies(familyIds);
    });

    it("saves the choice, describes it and says whether it changed", () => {
        choose({ listed: false }).then(({ body }) => {
            expect(body.success).to.eq(true);
            expect(body.changed).to.eq(true);
            expect(withoutValues(body.directory)).to.deep.eq(listing(false, EVERYTHING_SHOWN, "Not listed"));
        });
        choose({ listed: false }).its("body.changed").should("eq", false);
        choose({ listed: true }).its("body.directory").then((directory) => expect(withoutValues(directory)).to.deep.eq(listing(true, EVERYTHING_SHOWN, "Listed")));
    });

    it("names the value each detail holds now, and leaves out the empty ones", () => {
        choose({ listed: true })
            .its("body.directory.values")
            .should("deep.eq", {
                familyAddress: "12 Larch Row, Springfield",
                familyHomePhone: HOME_PHONE,
                cellPhone: "(555) 010-5501",
                email: `avery${suffix}@example.com`,
            });
    });

    it("hides each detail on its own and keeps the ones a request leaves out", () => {
        choose(family({ listed: true, show: { workPhone: false, familyHomePhone: false } })).then(({ body }) => {
            expect(withoutValues(body.directory)).to.deep.eq(
                listing(true, { ...EVERYTHING_SHOWN, familyHomePhone: false, workPhone: false }, "Listed; hides family home phone, work phone"),
            );
        });
        choose({ listed: true, show: { workEmail: false } })
            .its("body.directory.summary")
            .should("eq", "Listed; hides family home phone, work phone, work email");
        choose(family({ listed: true, show: EVERYTHING_SHOWN })).its("body.directory.show").should("deep.eq", EVERYTHING_SHOWN);
    });

    it("keeps a hidden detail with no value hidden, so a value added later starts hidden", () => {
        choose({ listed: true, show: { workPhone: false } }).its("body.directory.values").should("not.have.property", "workPhone");
        choose({ listed: true }).its("body.directory.show.workPhone").should("eq", false);
        choose(family({ listed: true, show: EVERYTHING_SHOWN })).its("body.directory.summary").should("eq", "Listed");
    });

    it("hides the birthday and the wedding date of a head of household", () => {
        choose(family({ listed: true, show: { birthday: false, wedding: false } })).then(({ body }) => {
            expect(withoutValues(body.directory)).to.deep.eq(
                listing(true, { ...EVERYTHING_SHOWN, birthday: false, wedding: false }, "Listed; hides birthday, wedding date"),
            );
        });
        choose(family({ listed: true, show: EVERYTHING_SHOWN })).its("body.directory.summary").should("eq", "Listed");
    });

    it("answers a request with nothing in it with the current choice", () => {
        choose({ show: { cellPhone: false } }).its("body.changed").should("eq", true);
        choose({}).then(({ body }) => {
            expect(body.changed).to.eq(false);
            expect(withoutValues(body.directory)).to.deep.eq(listing(true, { ...EVERYTHING_SHOWN, cellPhone: false }, "Listed; hides cell phone"));
        });
        choose({ show: { cellPhone: true } }).its("body.directory.summary").should("eq", "Listed");
    });

    it("keeps whatever a request leaves out, the listing included, so an older form undoes nothing", () => {
        choose({ listed: false, show: { email: false } }).its("body.changed").should("eq", true);
        // A form opened before that change sends only the birthday its editor changed.
        choose({ show: { birthday: false } }).then(({ body }) => {
            expect(body.changed).to.eq(true);
            expect(withoutValues(body.directory)).to.deep.eq(listing(false, { ...EVERYTHING_SHOWN, email: false, birthday: false }, "Not listed; hides email, birthday"));
        });
        choose({ listed: true, show: { email: true, birthday: true } }).its("body.directory.summary").should("eq", "Listed");
    });

    it("refuses the family's details sent for a family the person is not in, and saves nothing", () => {
        choose({ show: { familyHomePhone: false }, familyId: familyIds[0] + 1 }, 409)
            .its("body.message")
            .should("eq", "This person is no longer in the family the form showed. Reload the page and choose again.");
        choose({}).its("body.directory.show.familyHomePhone").should("eq", true);
    });

    it("refuses the family's details and the wedding date for another family even when nothing would change", () => {
        // The stored values: sending them changes nothing, but the form showed another family.
        choose({ show: { familyHomePhone: true }, familyId: familyIds[0] + 1 }, 409).its("body.message").should("contain", "no longer in the family the form showed");
        choose({ show: { wedding: true }, familyId: familyIds[0] + 1 }, 409, ids[BLAIR]).its("body.message").should("contain", "no longer in the family the form showed");
        choose({ show: { wedding: true } }, 400, ids[BLAIR]).its("body.message").should("contain", "Send familyId");
    });

    it("refuses the family's details once the person is no longer its head, even when nothing would change", () => {
        cy.makePrivateAdminAPICall("POST", `/api/person/${ids[AVERY]}/role/${SPOUSE}`, null, 200);
        choose(family({ show: { familyAddress: true } }), 409).its("body.message").should("contain", "Only the head of household");
        // A spouse still decides about the wedding date.
        choose(family({ show: { wedding: true } })).its("body.changed").should("eq", false);
        cy.makePrivateAdminAPICall("POST", `/api/person/${ids[AVERY]}/role/${HEAD}`, null, 200);
        choose(family({ show: { familyAddress: true } })).its("body.changed").should("eq", false);
    });

    it("lets a spouse hide the wedding date but not the family's home phone or addresses", () => {
        choose(family({ listed: true, show: { wedding: false } }), 200, ids[BLAIR]).then(({ body }) => {
            expect(withoutValues(body.directory)).to.deep.eq(listing(true, { ...OWN_DETAILS, wedding: false }, "Listed; hides wedding date"));
        });
        choose(family({ listed: true, show: { familyHomePhone: false } }), 409, ids[BLAIR]).its("body.message").should("contain", "Only the head of household");
        choose(family({ listed: true, show: { familyAddress: false } }), 409, ids[BLAIR]).its("body.message").should("contain", "Only the head of household");
        choose({ show: { familyAddress: false } }, 400, ids[BLAIR]).its("body.message").should("contain", "Send familyId");
        choose(family({ listed: true, show: { wedding: true } }), 200, ids[BLAIR]).its("body.directory.summary").should("eq", "Listed");
    });

    it("lets a child hide their birthday but not the family's wedding date", () => {
        choose({ listed: true, show: { birthday: false } }, 200, ids[CASEY]).then(({ body }) => {
            expect(withoutValues(body.directory)).to.deep.eq(listing(true, { ...OWN_DETAILS, birthday: false }, "Listed; hides birthday"));
            expect(body.directory.values).to.deep.eq({ birthday: "05/06/2012" });
        });
        choose(family({ listed: true, show: { wedding: false } }), 409, ids[CASEY]).its("body.message").should("contain", "head of household or spouse");
        choose({ listed: true, show: { wedding: false } }, 400, ids[CASEY]).its("body.message").should("contain", "Send familyId");
        choose({ listed: true, show: OWN_DETAILS }, 200, ids[CASEY]).its("body.directory.summary").should("eq", "Listed");
    });

    [
        ["listed that is not true or false", { listed: "no" }],
        ["a familyId that is not a number", { show: { familyAddress: false }, familyId: "1" }],
        ["the family's details without the family", { show: { familyHomePhone: false } }],
        ["an unknown setting", { listed: true, everyone: true }],
        ["the old hide object", { listed: true, hide: { email: true } }],
        ["show that is not an object", { listed: true, show: ["address"] }],
        ["an unknown detail to show", { listed: true, show: { photo: false } }],
        ["the old phone setting", { listed: true, show: { phone: false } }],
        ["a show value that is not true or false", { listed: true, show: { email: "no" } }],
    ].forEach(([what, body]) => {
        it(`refuses ${what} and keeps the person listed`, () => {
            choose(body, 400).its("body.success").should("eq", false);
            choose(family({ listed: true, show: EVERYTHING_SHOWN })).its("body.changed").should("eq", false);
        });
    });

    it("answers 404 for a person who does not exist", () => {
        choose({ listed: false }, 404, 999999);
    });
});
