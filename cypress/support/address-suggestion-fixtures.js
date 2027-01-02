// Only a live geocoding service writes an address suggestion, so specs add the row it would write.

const FILE = "cypress/support/address-suggestion-fixtures.js";

/** A pending ZIP correction for the family's current address. Plain ASCII addresses only. */
export const addZipSuggestion = (familyId, zip, provider = "US Census") =>
    cy
        .dbQuery(
            `INSERT INTO address_suggestion_asg (asg_fam_ID, asg_Provider, asg_Zip, asg_Status, asg_AddressHash, asg_DateCreated)
             SELECT fam_ID, ?, ?, 'pending',
                    SHA1(CONCAT('["', COALESCE(fam_Address1, ''), '","', COALESCE(fam_City, ''), '","', COALESCE(fam_State, ''), '","',
                                COALESCE(fam_Zip, ''), '","', COALESCE(fam_Country, ''), '"]')),
                    NOW()
             FROM family_fam WHERE fam_ID = ?`,
            [provider, zip, familyId],
            { fixture: FILE },
        )
        .then((result) => {
            expect(result.error).to.be.null;
        });

/** Registers a family with a US address and a wrong ZIP; yields its id. */
export const createFamilyWithWrongZip = (name) =>
    cy
        .request("POST", "/api/public/register/family", {
            Name: name,
            Address1: "350 5th Avenue",
            City: "New York",
            State: "NY",
            Country: "US",
            Zip: "10001",
            people: [{ firstName: "Ada", lastName: name, gender: 2, role: 1, email: "" }],
        })
        .then((response) => response.body.Id);
