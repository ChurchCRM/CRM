// A family address that still holds markup: data from older releases, written directly because every
// address writer now strips tags. Each spec removes the family it changes.

const FILE = "cypress/support/address-fixtures.js";

/** Stores `address` as the family's Address1 exactly as given. */
export const storeFamilyAddress = (familyId, address) =>
    cy.dbQuery("UPDATE family_fam SET fam_Address1 = ? WHERE fam_ID = ?", [address, familyId], { fixture: FILE }).then((result) => {
        expect(result.error).to.be.null;
    });
