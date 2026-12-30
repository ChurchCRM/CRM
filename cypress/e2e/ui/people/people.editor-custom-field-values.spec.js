/// <reference types="cypress" />

/**
 * Custom field values reach the database exactly as typed, whatever characters they hold.
 *
 * Values are bound as statement parameters, so quotes, backslashes and SQL text are stored
 * as plain text. HTML tags are stripped. "Highest Degree Received" (c3) is a type-4
 * field the editor renders as a textarea and the seed leaves empty for person 2.
 */
describe("Person editor custom field values", () => {
    const personId = 2;
    const field = "c3";
    const selector = `textarea[name="${field}"]`;

    const save = (value) => {
        cy.visit(`/people/person/${personId}/edit`);
        cy.get(selector).clear();
        if (value !== "") {
            cy.get(selector).type(value, { parseSpecialCharSequences: false });
        }
        cy.get('button[name="PersonSubmit"]').click();
        cy.url().should("include", `/people/view/${personId}`);
    };

    const stored = () =>
        cy.request(`/api/person/${personId}`).then((response) => {
            const item = response.body.singlePersonCustom.find((entry) => entry.id === field);
            return item ? item.value : "";
        });

    beforeEach(() => cy.setupPersonaSession("church-admin"));

    after(() => {
        cy.setupPersonaSession("church-admin");
        save("");
    });

    [
        { name: "quotes and a backslash", typed: `O'Brien "quoted" back\\slash`, expected: `O'Brien "quoted" back\\slash` },
        { name: "SQL text", typed: `x'; DROP TABLE person_custom; --`, expected: `x'; DROP TABLE person_custom; --` },
        { name: "HTML tags", typed: "<b>bold</b> text", expected: "bold text" },
        { name: "four-byte characters", typed: "Café 日本 🌍", expected: "Café 日本 🌍" },
    ].forEach(({ name, typed, expected }) => {
        it(`stores ${name} as typed`, () => {
            save(typed);
            stored().should("eq", expected);
        });
    });

    it("clears the field when the value is emptied", () => {
        save("something");
        save("");
        stored().should("eq", "");
    });
});

/**
 * A Number custom field stores what was typed or shows an error (#12867).
 * "Household Size" (c11) is the seeded Number field; the admin locale groups thousands with a comma.
 */
describe("Person editor Number custom field", () => {
    const personId = 2;
    const field = "c11";
    const selector = `input[name="${field}"]`;
    let seeded;

    const submit = (value) => {
        cy.visit(`/people/person/${personId}/edit`);
        cy.get(selector).clear().type(value);
        cy.get('button[name="PersonSubmit"]').click();
    };

    const stored = () =>
        cy.request(`/api/person/${personId}`).then((response) => {
            const item = response.body.singlePersonCustom.find((entry) => entry.id === field);
            return item ? String(item.value) : "";
        });

    before(() => {
        cy.setupPersonaSession("church-admin");
        stored().then((value) => {
            seeded = value;
        });
    });

    beforeEach(() => cy.setupPersonaSession("church-admin"));

    after(() => {
        cy.setupPersonaSession("church-admin");
        cy.visit(`/people/person/${personId}/edit`);
        cy.get(selector).clear();
        if (seeded !== "") {
            cy.get(selector).type(seeded);
        }
        cy.get('button[name="PersonSubmit"]').click();
    });

    it("stores zero", () => {
        submit("0");
        cy.url().should("include", `/people/view/${personId}`);
        stored().should("eq", "0");
    });

    it("stores a grouped 10-digit number in full", () => {
        submit("1,234,567,890");
        cy.url().should("include", `/people/view/${personId}`);
        stored().should("eq", "1234567890");
    });

    it("refuses a decimal and keeps the stored value", () => {
        submit("7");
        submit("1.5");
        cy.contains("Invalid Number").should("be.visible");
        stored().should("eq", "7");
    });
});

describe("Person editor partial save", () => {
    const personIds = [];

    after(() => cy.cleanupPeople(personIds));

    it("tells staff which custom field changes still need attention after saving the person", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/persons",
            {
                person: { firstName: "Riley", lastName: "PartialSave" },
                customFields: { c3: "Bachelor", c7: "Previous note" },
            },
            201,
        ).then(({ body }) => {
            const personId = body.person.id;
            personIds.push(personId);
            const editorPath = `/people/person/${personId}/edit`;

            cy.setupPersonaSession("church-admin");
            cy.visit(editorPath);
            cy.get("#FirstName").clear().type("Jordan");
            cy.get("#c3").clear().type("Master");
            // Four-byte characters fit the control's character limit but exceed the TEXT column's byte limit.
            cy.get("#c7").invoke("val", "🌍".repeat(16_384));
            cy.get('button[name="PersonSubmit"]').click();

            cy.contains(".toast", "The person record was saved. Your changes to these custom fields still need to be saved (Highest Degree Received, Pastoral Care Notes).")
                .should("be.visible");
            cy.location("pathname").should("include", editorPath);
            cy.get("#FirstName").should("have.value", "Jordan");
            cy.get("#c3").should("have.value", "Bachelor");
            cy.get("#c7").should("have.value", "Previous note");
            cy.request(`/api/person/${personId}`).then(({ body: person }) => {
                expect(person.FirstName).to.eq("Jordan");
                const values = Cypress._.keyBy(person.singlePersonCustom, "id");
                expect(values.c3.value).to.eq("Bachelor");
                expect(values.c7.value).to.eq("Previous note");
            });
        });
    });
});
