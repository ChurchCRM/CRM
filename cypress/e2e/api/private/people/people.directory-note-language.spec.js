/// <reference types="cypress" />

import { createHousehold, HEAD } from "../../../../support/directory-listing";
import { storedDirectoryNotes } from "../../../../support/directory-listing-fixtures";

// A directory note is stored in English, whatever language the staff member who saved the choice
// uses, and the timeline shows it in each reader's language.
describe("Directory notes: stored in English, shown in the reader's language", () => {
    const suffix = Cypress._.random(1e5, 1e6);
    const NAME = `Notelang${suffix}`;
    const familyIds = [];
    let personId;

    const setAdminLanguage = (value) => cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value }, 200);
    const directoryNotes = () =>
        cy
            .makePrivateAdminAPICall("GET", `/api/timeline/person/${personId}`, null, 200)
            .its("body.timeline")
            .then((timeline) => timeline.filter((item) => item.type === "directory").map(({ text }) => text));

    before(() => {
        createHousehold({ name: NAME }, [{ firstName: NAME, lastName: NAME, roleId: HEAD, email: `notelang${suffix}@example.com` }]).then(({ familyId, ids }) => {
            familyIds.push(familyId);
            personId = ids[NAME];
        });
    });

    after(() => {
        setAdminLanguage("");
        cy.cleanupFamilies(familyIds);
    });

    it("stores the English sentence and words when a French administrator saves the choice", () => {
        setAdminLanguage("fr_FR");
        cy.then(() => cy.makePrivateAdminAPICall("POST", `/api/person/${personId}/directory`, { listed: false, show: { email: false, birthday: false } }, 200));
        cy.then(() => cy.makePrivateAdminAPICall("POST", `/api/person/${personId}/directory`, { listed: true, show: { email: true, birthday: true } }, 200));

        cy.then(() => storedDirectoryNotes(personId)).should("deep.eq", [
            { sentence: "Directory: Not listed; hides %s", values: [["email", "birthday"]] },
            { sentence: "Directory: Listed", values: [] },
        ]);

        // The seed has no French for these sentences yet, so French readers see the English one.
        directoryNotes().should("have.members", ["Directory: Not listed; hides email, birthday", "Directory: Listed"]);
        setAdminLanguage("");
        directoryNotes().should("have.members", ["Directory: Not listed; hides email, birthday", "Directory: Listed"]);
    });
});
