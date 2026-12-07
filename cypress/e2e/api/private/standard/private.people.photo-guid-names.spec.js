/// <reference types="cypress" />

import { clearRecordGuid, recordGuid, storedGuid } from "../../../../support/photo-guid-fixtures";
import { stripBasePath } from "../../../../support/urls";

/**
 * Photo file names (#10195): an upload is stored as {guid}.png, never {id}.png. There is
 * no bulk migration to the GUID name: the first touch of a photo (a view that renders it,
 * an edit, an upload) heals its record, creating the GUID when the record has none and
 * copying the file from its legacy {id}.ext name (the legacy file stays, so a database from
 * before the heal still finds it). A record nobody touches keeps its legacy name, and its
 * photo still serves from it.
 *
 * The dev and test compose profiles bind-mount cypress/data/images/people and
 * cypress/data/images/family as Images/Person and Images/Family, so this spec reads and
 * writes those folders to see what the server stored. Person 29, person 31 and family 7
 * have no tracked file there, and after() removes whatever the spec leaves behind.
 */
describe("API Private Photo - GUID file names", () => {
    const PEOPLE_DIR = "cypress/data/images/people";
    const FAMILY_DIR = "cypress/data/images/family";
    const UPLOAD_PERSON = 29;
    const LEGACY_PERSON = 31;
    const UPLOAD_FAMILY = 7;
    const PNG_BASE64 = "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==";
    const PNG_DATA_URL = `data:image/png;base64,${PNG_BASE64}`;

    const upload = (type, id) =>
        cy.makePrivateAdminAPICall("POST", `/api/${type}/${id}/photo`, JSON.stringify({ imgBase64: PNG_DATA_URL }), 200);
    const remove = (type, id) => cy.makePrivateAdminAPICall("DELETE", `/api/${type}/${id}/photo`, null, 200);
    const writeLegacyPhoto = (dir, id) => cy.writeFile(`${dir}/${id}.png`, Cypress.Buffer.from(PNG_BASE64, "base64"), null);
    const expectPhoto = (type, id) =>
        cy.makePrivateAdminAPICall("GET", `/api/${type}/${id}/photo`, null, 200).then((response) => {
            expect(response.headers["content-type"]).to.match(/^image\//);
        });
    const cleanUp = () => {
        remove("person", UPLOAD_PERSON);
        remove("person", LEGACY_PERSON);
        remove("family", UPLOAD_FAMILY);
    };

    before(cleanUp);
    after(cleanUp);

    beforeEach(() => {
        cy.setupStandardSession();
    });

    it("stores an uploaded person photo under the person's GUID, not the record id", () => {
        upload("person", UPLOAD_PERSON);
        recordGuid("Person", UPLOAD_PERSON).then((guid) => {
            cy.readFile(`${PEOPLE_DIR}/${guid}.png`, null).should("exist");
        });
        cy.readFile(`${PEOPLE_DIR}/${UPLOAD_PERSON}.png`, null).should("not.exist");
        expectPhoto("person", UPLOAD_PERSON);
    });

    it("stores an uploaded family photo under the family's GUID, not the record id", () => {
        upload("family", UPLOAD_FAMILY);
        recordGuid("Family", UPLOAD_FAMILY).then((guid) => {
            cy.readFile(`${FAMILY_DIR}/${guid}.png`, null).should("exist");
        });
        cy.readFile(`${FAMILY_DIR}/${UPLOAD_FAMILY}.png`, null).should("not.exist");
        expectPhoto("family", UPLOAD_FAMILY);
    });

    it("copies a legacy photo to the record GUID the first time the photo is viewed, keeping the legacy file", () => {
        writeLegacyPhoto(PEOPLE_DIR, LEGACY_PERSON);
        // The avatar info every page render asks for is itself the first touch: it heals.
        cy.makePrivateAdminAPICall("GET", `/api/person/${LEGACY_PERSON}/avatar`, null, 200).then((response) => {
            expect(response.body.hasPhoto).to.eq(true);
        });
        // The legacy file stays, so a database or backup from before the heal still finds it.
        cy.readFile(`${PEOPLE_DIR}/${LEGACY_PERSON}.png`, null).should("exist");
        recordGuid("Person", LEGACY_PERSON).then((guid) => {
            cy.readFile(`${PEOPLE_DIR}/${guid}.png`, null).should("exist");
        });

        expectPhoto("person", LEGACY_PERSON);
        cy.visit(`/people/view/${LEGACY_PERSON}`);
        cy.get("#view-larger-image-btn").should("exist");
    });

    it("keeps the photo's modified time when it heals, so cached photo URLs stay valid", () => {
        writeLegacyPhoto(PEOPLE_DIR, LEGACY_PERSON);
        cy.exec(`touch -d '2020-01-02 03:04:05 UTC' ${PEOPLE_DIR}/${LEGACY_PERSON}.png && stat -c %Y ${PEOPLE_DIR}/${LEGACY_PERSON}.png`).then(({ stdout }) => {
            const legacyModified = Number(stdout.trim());
            cy.makePrivateAdminAPICall("GET", `/api/person/${LEGACY_PERSON}/avatar`, null, 200).then((response) => {
                expect(response.body.hasPhoto).to.eq(true);
                expect(response.body.photoVersion, "photoVersion after the heal").to.eq(legacyModified);
            });
        });
        recordGuid("Person", LEGACY_PERSON).then((guid) => {
            cy.readFile(`${PEOPLE_DIR}/${guid}.png`, null).should("exist");
        });
    });

    it("still serves the photo from its legacy name when the GUID is gone (database from before the heal)", () => {
        writeLegacyPhoto(PEOPLE_DIR, LEGACY_PERSON);
        cy.makePrivateAdminAPICall("GET", `/api/person/${LEGACY_PERSON}/avatar`, null, 200);
        recordGuid("Person", LEGACY_PERSON);
        clearRecordGuid("Person", LEGACY_PERSON);
        expectPhoto("person", LEGACY_PERSON);
    });

    it("removes the GUID copy and the legacy file together when a healed photo is deleted", () => {
        writeLegacyPhoto(PEOPLE_DIR, LEGACY_PERSON);
        cy.makePrivateAdminAPICall("GET", `/api/person/${LEGACY_PERSON}/avatar`, null, 200);
        recordGuid("Person", LEGACY_PERSON).then((guid) => {
            cy.readFile(`${PEOPLE_DIR}/${guid}.png`, null).should("exist");
            remove("person", LEGACY_PERSON);
            cy.readFile(`${PEOPLE_DIR}/${guid}.png`, null).should("not.exist");
        });
        cy.readFile(`${PEOPLE_DIR}/${LEGACY_PERSON}.png`, null).should("not.exist");
        cy.makePrivateAdminAPICall("GET", `/api/person/${LEGACY_PERSON}/photo`, null, 404);
    });

    it("replaces a legacy-named photo with a GUID-named one on upload", () => {
        writeLegacyPhoto(PEOPLE_DIR, LEGACY_PERSON);
        upload("person", LEGACY_PERSON);
        cy.readFile(`${PEOPLE_DIR}/${LEGACY_PERSON}.png`, null).should("not.exist");
        recordGuid("Person", LEGACY_PERSON).then((guid) => {
            cy.readFile(`${PEOPLE_DIR}/${guid}.png`, null).should("exist");
        });
        expectPhoto("person", LEGACY_PERSON);
    });

    it("creates a GUID on upload for a record that has none", () => {
        clearRecordGuid("Person", LEGACY_PERSON);
        storedGuid("Person", LEGACY_PERSON).should("eq", null);

        upload("person", LEGACY_PERSON);
        recordGuid("Person", LEGACY_PERSON).then((guid) => {
            cy.readFile(`${PEOPLE_DIR}/${guid}.png`, null).should("exist");
        });
        cy.readFile(`${PEOPLE_DIR}/${LEGACY_PERSON}.png`, null).should("not.exist");
        expectPhoto("person", LEGACY_PERSON);
    });

    it("heals a GUID-less record the first time its person page is viewed", () => {
        clearRecordGuid("Person", LEGACY_PERSON);
        writeLegacyPhoto(PEOPLE_DIR, LEGACY_PERSON);
        storedGuid("Person", LEGACY_PERSON).should("eq", null);

        cy.visit(`/people/view/${LEGACY_PERSON}`);
        cy.get("#view-larger-image-btn").should("exist");

        cy.readFile(`${PEOPLE_DIR}/${LEGACY_PERSON}.png`, null).should("exist");
        recordGuid("Person", LEGACY_PERSON).then((guid) => {
            cy.readFile(`${PEOPLE_DIR}/${guid}.png`, null).should("exist");
        });
        expectPhoto("person", LEGACY_PERSON);
    });

    it("heals a GUID-less record when the people list renders it", () => {
        clearRecordGuid("Person", LEGACY_PERSON);
        writeLegacyPhoto(PEOPLE_DIR, LEGACY_PERSON);
        storedGuid("Person", LEGACY_PERSON).should("eq", null);

        cy.visit("/people/list");
        cy.location("pathname").then((pathname) => expect(stripBasePath(pathname)).to.eq("/people/list"));

        cy.readFile(`${PEOPLE_DIR}/${LEGACY_PERSON}.png`, null).should("exist");
        recordGuid("Person", LEGACY_PERSON).then((guid) => {
            cy.readFile(`${PEOPLE_DIR}/${guid}.png`, null).should("exist");
        });
        expectPhoto("person", LEGACY_PERSON);
    });

    it("deletes the photo under both its GUID and legacy names", () => {
        upload("person", LEGACY_PERSON);
        writeLegacyPhoto(PEOPLE_DIR, LEGACY_PERSON);
        remove("person", LEGACY_PERSON);

        recordGuid("Person", LEGACY_PERSON).then((guid) => {
            cy.readFile(`${PEOPLE_DIR}/${guid}.png`, null).should("not.exist");
        });
        cy.readFile(`${PEOPLE_DIR}/${LEGACY_PERSON}.png`, null).should("not.exist");
        cy.makePrivateAdminAPICall("GET", `/api/person/${LEGACY_PERSON}/photo`, null, 404);
    });

    it("deletes mixed-case legacy record-number photo files along with the GUID photo", () => {
        upload("person", LEGACY_PERSON);
        cy.writeFile(`${PEOPLE_DIR}/${LEGACY_PERSON}.JPG`, Cypress.Buffer.from(PNG_BASE64, "base64"), null);
        cy.writeFile(`${PEOPLE_DIR}/${LEGACY_PERSON}.Png`, Cypress.Buffer.from(PNG_BASE64, "base64"), null);
        remove("person", LEGACY_PERSON);

        recordGuid("Person", LEGACY_PERSON).then((guid) => {
            cy.readFile(`${PEOPLE_DIR}/${guid}.png`, null).should("not.exist");
        });
        cy.readFile(`${PEOPLE_DIR}/${LEGACY_PERSON}.JPG`, null).should("not.exist");
        cy.readFile(`${PEOPLE_DIR}/${LEGACY_PERSON}.Png`, null).should("not.exist");
        cy.makePrivateAdminAPICall("GET", `/api/person/${LEGACY_PERSON}/photo`, null, 404);
    });
});
