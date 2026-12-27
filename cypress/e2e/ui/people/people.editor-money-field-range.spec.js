/// <reference types="cypress" />

import { savePersonEditor } from "../../../support/person-editor";

// Seeded Money custom fields: person c12 (Annual Pledge Amount), family c6 (Pledge Campaign Amount).
const RANGE = /Each amount must be between \$\s-99,999,999\.99 and \$\s99,999,999\.99\./;
const PERSON_ID = 1;
const FAMILY_ID = 1;

const saveFamilyEditorExpectingError = (changes) =>
    cy.request(`/people/family/${FAMILY_ID}/edit`).then(({ body: page }) => {
        const form = Cypress.$(new DOMParser().parseFromString(page, "text/html")).find("#familyEditor");
        const body = {};
        form.serializeArray().forEach(({ name, value }) => {
            body[name] = value;
        });
        return cy.request({
            method: "POST",
            url: `/people/family/${FAMILY_ID}/edit`,
            form: true,
            body: { ...body, ...changes, FamilySubmit: "" },
            followRedirect: false,
        });
    });

describe("Money custom fields state the range they accept", () => {
    beforeEach(() => cy.setupAdminSession());

    ["100000000", "-100000000"].forEach((amount) => {
        it(`rejects ${amount} on a person and names the real range`, () => {
            savePersonEditor(PERSON_ID, { c12: amount }).then((response) => {
                expect(response.status).to.eq(200);
                expect(response.body).to.match(RANGE);
                expect(response.body).not.to.contain("999999999.99");
            });
        });

        it(`rejects ${amount} on a family and names the real range`, () => {
            saveFamilyEditorExpectingError({ c6: amount }).then((response) => {
                expect(response.status).to.eq(200);
                expect(response.body).to.match(RANGE);
                expect(response.body).not.to.contain("999999999.99");
            });
        });
    });
});
