// Households for the directory listing specs, made through the API and removed with
// cy.cleanupFamilies(), and a person's directory choice, set the way staff set it.

import { inOwnCookieJar } from "./cookie-jar";
import { savePersonEditor } from "./person-editor";

export const MEMBER_CLASSIFICATION = 1;
export const HEAD = 1;
export const SPOUSE = 2;
export const CHILD = 3;

/**
 * Creates a family of Members and yields `{ familyId, ids }`, where `ids` maps each first name to
 * its person id. First names must be unique in the database: the ids are found by name.
 */
export const createHousehold = (family, members) =>
    cy
        .makePrivateAdminAPICall(
            "POST",
            "/api/families",
            { family, members: members.map((member) => ({ classificationId: MEMBER_CLASSIFICATION, ...member })) },
            201,
        )
        .then(({ body }) => {
            const ids = {};
            members.forEach(({ firstName }) => {
                cy.makePrivateAdminAPICall("GET", `/api/persons/search/${firstName}`, null, 200).then(({ body: found }) => {
                    expect(found, firstName).to.have.length(1);
                    ids[firstName] = found[0].objid;
                });
            });
            return cy.wrap(null).then(() => ({ familyId: body.family.id, ids }));
        });

/** The household's details: a choice of them names the family, as the person page's dialog does. */
const HOUSEHOLD_DETAILS = ["familyAddress", "familyHomePhone", "wedding"];

/**
 * Sets a person's directory choice as staff do; the browser keeps its own session. A choice of the
 * family's details or wedding date is sent with the person's current family unless it names one itself.
 */
export const setDirectoryChoice = (personId, choice) =>
    inOwnCookieJar(() => {
        const namesFamily = "familyId" in choice || !HOUSEHOLD_DETAILS.some((field) => field in (choice.show ?? {}));
        const body = namesFamily
            ? cy.wrap(choice)
            : cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200).then(({ body: person }) => ({ ...choice, familyId: Number(person.FamId) }));
        return body.then((request) => cy.makePrivateAdminAPICall("POST", `/api/person/${personId}/directory`, request, 200));
    });

/** Opens the Directory Listing dialog from the person page's Actions menu and waits until it is open. */
export const openDirectoryListing = () => {
    cy.get("#person-actions-dropdown").click();
    cy.get("#person-directory-edit").should("be.visible").and("contain.text", "Directory Listing").click();
    cy.get("#person-directory-modal").should("be.visible");
    // Bootstrap moves focus into the dialog once it has finished opening; until then it ignores Cancel.
    cy.focused().closest("#person-directory-modal").should("exist");
};

/**
 * Saves a member's own details (e.g. `{ workPhone, homePhone }`) the way they do on Profile → Edit,
 * in their own Member Portal session; the browser keeps its own session.
 */
export const setOwnDetails = (personId, details) =>
    inOwnCookieJar(() => {
        cy.useMemberSession(personId);
        return cy.request("/portal/profile/edit").then(({ body: page }) =>
            cy
                .request({
                    method: "POST",
                    url: "/api/portal/me",
                    body: details,
                    headers: { "content-type": "application/json", "X-CSRF-Token": page.match(/name="csrf_token"\s+value="([a-f0-9]+)"/i)[1] },
                })
                .its("status")
                .should("eq", 200),
        );
    });

/**
 * Gives a person an address of their own (e.g. `{ Address1, City }`) in the person editor, as
 * staff do; the browser keeps its own session.
 */
export const setOwnAddress = (personId, address) =>
    inOwnCookieJar(() => savePersonEditor(personId, address).its("status").should("eq", 302));
