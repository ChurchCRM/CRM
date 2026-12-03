/// <reference types="cypress" />

describe("API response headers (#10211)", () => {
    // GET /api/person/1/photo and /api/family/42/photo copy the tracked {id} fixtures to
    // GUID names. Put the original bytes back so the working tree keeps 1.jpg and 42.jpg.
    const PERSON_PHOTO = "cypress/data/images/people/1.jpg";
    const FAMILY_PHOTO = "cypress/data/images/family/42.jpg";
    let personPhoto = null;
    let familyPhoto = null;

    before(() => {
        cy.readFile(PERSON_PHOTO, null).then((bytes) => {
            personPhoto = bytes;
        });
        cy.readFile(FAMILY_PHOTO, null).then((bytes) => {
            familyPhoto = bytes;
        });
    });

    after(() => {
        cy.makePrivateAdminAPICall("DELETE", "/api/person/1/photo", null, 200);
        cy.writeFile(PERSON_PHOTO, personPhoto, null);
        cy.makePrivateAdminAPICall("DELETE", "/api/family/42/photo", null, 200);
        cy.writeFile(FAMILY_PHOTO, familyPhoto, null);
    });

    it("authenticated API responses are nosniff, uncached and carry the version", () => {
        ["/api/persons/latest", "/admin/api/system/config/sTimeZone"].forEach((url) => {
            cy.makePrivateAdminAPICall("GET", url, null, 200).then((response) => {
                expect(response.headers["x-content-type-options"]).to.eq("nosniff");
                expect(response.headers["cache-control"]).to.include("no-store");
                expect(response.headers["x-crm-version"]).to.be.a("string").and.not.be.empty;
            });
        });
    });

    it("signed-in pages are nosniff and uncached", () => {
        cy.setupAdminSession();
        ["/people/dashboard", "/people/list"].forEach((url) => {
            cy.request(url).then((response) => {
                expect(response.headers["x-content-type-options"]).to.eq("nosniff");
                expect(response.headers["cache-control"]).to.include("no-store");
            });
        });
    });

    it("person and family photos are cached privately", () => {
        ["/api/person/1/photo", "/api/family/42/photo"].forEach((url) => {
            cy.makePrivateAdminAPICall("GET", url, null, 200).then((response) => {
                expect(response.headers["cache-control"]).to.include("private");
                expect(response.headers["cache-control"]).to.not.include("public");
            });
        });
    });

    it("unauthenticated API responses do not disclose the version", () => {
        cy.request({ method: "GET", url: "/api/public/data/countries", failOnStatusCode: false }).then((response) => {
            expect(response.headers["x-content-type-options"]).to.eq("nosniff");
            expect(response.headers).to.not.have.property("x-crm-version");
        });
    });
});
