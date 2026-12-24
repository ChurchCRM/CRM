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
 * writes those folders to see what the server stored. Person 29, person 31, family 7 and family 9
 * have no tracked file there, and after() removes whatever the spec leaves behind.
 */
describe("API Private Photo - GUID file names", () => {
    const PEOPLE_DIR = "cypress/data/images/people";
    const FAMILY_DIR = "cypress/data/images/family";
    const UPLOAD_PERSON = 29;
    const LEGACY_PERSON = 31;
    const UPLOAD_FAMILY = 7;
    const LEGACY_FAMILY = 9;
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
        remove("family", LEGACY_FAMILY);
    };

    before(cleanUp);
    after(cleanUp);

    beforeEach(() => {
        cy.setupStandardApiSession();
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

    [
        { type: "Person", api: "person", dir: PEOPLE_DIR, id: LEGACY_PERSON, page: `/people/view/${LEGACY_PERSON}`, list: "/people/list" },
        { type: "Family", api: "family", dir: FAMILY_DIR, id: LEGACY_FAMILY, page: `/people/family/${LEGACY_FAMILY}`, list: "/people/family" },
    ].forEach(({ type, api, dir, id, page, list }) => {
        describe(`${type} legacy photos`, () => {
            const legacyFile = `${dir}/${id}.png`;
            const guidFile = (guid, ext = "png") => `${dir}/${guid}.${ext}`;
            const avatar = () => cy.makePrivateAdminAPICall("GET", `/api/${api}/${id}/avatar`, null, 200);
            const expectHealed = () => {
                cy.readFile(legacyFile, null).should("exist");
                recordGuid(type, id).then((guid) => cy.readFile(guidFile(guid), null).should("exist"));
                expectPhoto(api, id);
            };

            beforeEach(() => remove(api, id));

            it("copies a legacy photo to the record GUID the first time the photo is viewed, keeping the legacy file", () => {
                writeLegacyPhoto(dir, id);
                // The avatar info every page render asks for is itself the first touch: it heals.
                avatar().its("body.hasPhoto").should("eq", true);
                expectHealed();
                cy.visit(page);
                cy.get("#view-larger-image-btn").should("exist");
            });

            it("keeps the photo's modified time when it heals, so cached photo URLs stay valid", () => {
                const legacyModified = 1577934245;
                writeLegacyPhoto(dir, id);
                cy.shell(`node -e "require('fs').utimesSync(process.argv[1], ${legacyModified}, ${legacyModified})" ${legacyFile}`);
                avatar().then((response) => {
                    expect(response.body.hasPhoto).to.eq(true);
                    expect(response.body.photoVersion, "photoVersion after the heal").to.eq(legacyModified);
                });
                recordGuid(type, id).then((guid) => cy.readFile(guidFile(guid), null).should("exist"));
            });

            it("still serves the photo from its legacy name when the GUID is gone (database from before the heal)", () => {
                writeLegacyPhoto(dir, id);
                avatar();
                recordGuid(type, id);
                clearRecordGuid(type, id);
                expectPhoto(api, id);
            });

            it("removes the GUID copy and the legacy file together when a healed photo is deleted", () => {
                writeLegacyPhoto(dir, id);
                avatar();
                recordGuid(type, id).then((guid) => {
                    cy.readFile(guidFile(guid), null).should("exist");
                    remove(api, id);
                    cy.readFile(guidFile(guid), null).should("not.exist");
                });
                cy.readFile(legacyFile, null).should("not.exist");
                cy.makePrivateAdminAPICall("GET", `/api/${api}/${id}/photo`, null, 404);
            });

            it("replaces a legacy-named photo with a GUID-named one on upload", () => {
                writeLegacyPhoto(dir, id);
                upload(api, id);
                cy.readFile(legacyFile, null).should("not.exist");
                recordGuid(type, id).then((guid) => cy.readFile(guidFile(guid), null).should("exist"));
                expectPhoto(api, id);
            });

            it("creates a GUID on upload for a record that has none", () => {
                clearRecordGuid(type, id);
                storedGuid(type, id).should("eq", null);
                upload(api, id);
                recordGuid(type, id).then((guid) => cy.readFile(guidFile(guid), null).should("exist"));
                cy.readFile(legacyFile, null).should("not.exist");
                expectPhoto(api, id);
            });

            it("heals a GUID-less record the first time its page is viewed", () => {
                clearRecordGuid(type, id);
                writeLegacyPhoto(dir, id);
                storedGuid(type, id).should("eq", null);
                cy.visit(page);
                cy.get("#view-larger-image-btn").should("exist");
                expectHealed();
            });

            it("heals a GUID-less record when the list renders it", () => {
                clearRecordGuid(type, id);
                writeLegacyPhoto(dir, id);
                storedGuid(type, id).should("eq", null);
                cy.visit(list);
                cy.location("pathname").then((pathname) => expect(stripBasePath(pathname)).to.eq(list));
                expectHealed();
            });

            it("deletes the photo under both its GUID and legacy names, in any letter case", () => {
                upload(api, id);
                writeLegacyPhoto(dir, id);
                cy.writeFile(`${dir}/${id}.JPG`, Cypress.Buffer.from(PNG_BASE64, "base64"), null);
                cy.writeFile(`${dir}/${id}.Png`, Cypress.Buffer.from(PNG_BASE64, "base64"), null);
                remove(api, id);
                recordGuid(type, id).then((guid) => cy.readFile(guidFile(guid), null).should("not.exist"));
                [legacyFile, `${dir}/${id}.JPG`, `${dir}/${id}.Png`].forEach((file) => cy.readFile(file, null).should("not.exist"));
                cy.makePrivateAdminAPICall("GET", `/api/${api}/${id}/photo`, null, 404);
            });
        });
    });
});
