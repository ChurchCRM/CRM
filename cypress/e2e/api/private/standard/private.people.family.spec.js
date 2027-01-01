/// <reference types="cypress" />

import { saveFamilyEditor } from "../../../../support/family-editor";

import { createPersonInEditor, savePersonEditor } from "../../../../support/person-editor";

/**
 * API tests for Family endpoints
 * Tests validate that family phone field removal (fam_CellPhone, fam_WorkPhone)
 * does not break API functionality
 */
describe("API Private Family", () => {
    describe("GET /api/families/latest - Latest Families", () => {
        it("Returns 200 with families data", () => {
            cy.makePrivateAdminAPICall("GET", "/api/families/latest", null, 200).then(
                (response) => {
                    // Response should contain families data
                    expect(response.body).to.exist;
                },
            );
        });
    });

    describe("GET /api/families/updated - Updated Families", () => {
        it("Returns 200 with families data", () => {
            cy.makePrivateAdminAPICall("GET", "/api/families/updated", null, 200).then(
                (response) => {
                    expect(response.body).to.exist;
                },
            );
        });
    });

    describe("GET /api/families/search/{query} - Search Families", () => {
        it("Returns 200 with matching families", () => {
            cy.makePrivateAdminAPICall("GET", "/api/families/search/Smith", null, 200).then(
                (response) => {
                    expect(response.body).to.have.property("Families");
                    expect(response.body.Families).to.be.an("array");
                },
            );
        });

        it("Finds a family by its exact ID", () => {
            cy.makePrivateAdminAPICall("GET", "/api/families/search/1", null, 200).then(
                (response) => {
                    expect(response.body.Families.map((family) => family.Id)).to.include(1);
                },
            );
        });

        it("Returns empty array for no matches", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/families/search/ZZZZNONEXISTENT",
                null,
                200,
            ).then((response) => {
                expect(response.body).to.have.property("Families");
                expect(response.body.Families).to.be.an("array");
                expect(response.body.Families).to.have.lengthOf(0);
            });
        });
    });

    describe("GET /api/families/email/without - Families Without Email", () => {
        it("Returns 200 with count and families array", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/families/email/without",
                null,
                200,
            ).then((response) => {
                expect(response.body).to.have.property("count");
                expect(response.body).to.have.property("families");
                expect(response.body.families).to.be.an("array");
                expect(response.body.count).to.be.a("number");
            });
        });
    });

    describe("GET /api/family/{id} - Get Family by ID", () => {
        it("Returns 200 with family data for valid ID", () => {
            cy.makePrivateAdminAPICall("GET", "/api/family/1", null, 200).then(
                (response) => {
                    expect(response.body).to.have.property("Id");
                    expect(response.body).to.have.property("Name");
                    expect(response.body).to.have.property("Address1");
                    expect(response.body).to.have.property("HomePhone");
                    expect(response.body).to.not.have.property("Email");
                    // Verify removed fields are NOT present
                    expect(response.body).to.not.have.property("CellPhone");
                    expect(response.body).to.not.have.property("WorkPhone");
                },
            );
        });

        it("Returns error for non-existent family", () => {
            // AbstractEntityMiddleware returns 404 Not Found for missing entity
            cy.makePrivateAdminAPICall("GET", "/api/family/99999", null, 404);
        });

        // Optional second family address + mailing flag (#9743). Additive keys only —
        // `Address` must keep meaning the primary/physical address.
        it("Exposes the second-address keys, resolving MailingAddress to the primary when unflagged", () => {
            cy.makePrivateAdminAPICall("GET", "/api/family/1", null, 200).then((response) => {
                expect(response.body).to.have.property("SecondAddress1");
                expect(response.body).to.have.property("SecondAddress2");
                expect(response.body).to.have.property("SecondCity");
                expect(response.body).to.have.property("SecondState");
                expect(response.body).to.have.property("SecondZip");
                expect(response.body).to.have.property("SecondCountry");
                expect(response.body).to.have.property("SecondIsMailing");
                expect(response.body).to.have.property("HasSecondAddress");
                expect(response.body).to.have.property("SecondAddressIsMailing");
                expect(response.body).to.have.property("MailingAddress");

                // Seeded families have no second address, so mailing resolves to the primary.
                expect(response.body.HasSecondAddress).to.be.false;
                expect(response.body.SecondAddressIsMailing).to.be.false;
                expect(response.body.MailingAddress.Address1).to.equal(response.body.Address1);
                expect(response.body.MailingAddress.City).to.equal(response.body.City);
            });
        });
    });

    describe("GET /api/family/{id}/nav - Family Navigation", () => {
        it("Returns 200 with prev/next family IDs", () => {
            cy.makePrivateAdminAPICall("GET", "/api/family/2/nav", null, 200).then(
                (response) => {
                    // Response should have navigation info
                    expect(response.body).to.exist;
                },
            );
        });
    });

    describe("GET /api/families/anniversaries - Family Anniversaries", () => {
        it("Returns 200 with anniversary data", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/families/anniversaries",
                null,
                200,
            ).then((response) => {
                expect(response.body).to.exist;
            });
        });
    });

    describe("GET /api/families/self-register - Self-Registered Families", () => {
        it("Returns 200 with the seeded self-registered families", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/families/self-register",
                null,
                200,
            ).then((response) => {
                expect(response.body).to.have.property("families");
                expect(response.body.families).to.be.an("array");
                // seed.sql seeds self-registered (fam_EnteredBy = -1) families
                expect(response.body.families.length).to.be.greaterThan(0);

                const family = response.body.families[0];
                expect(family).to.have.property("Id");
                expect(family).to.have.property("FamilyString");
                expect(family).to.have.property("DateEntered");
            });
        });
    });

    describe("POST /api/family/{familyId}/approve-review - Approve Self-Registered Family", () => {
        it("Rejects a user without EditRecords", () => {
            cy.makePrivateNoPermAPICall(
                "POST",
                "/api/family/23/approve-review",
                null,
                403,
            );
        });

        it("Clears the family's needs-review flag and cascades to its members", () => {
            // seed.sql family 23 (Turner) is self-registered (fam_EnteredBy = -1)
            // with members 115 and 116, all still pending review.

            // First: assert family 23 IS in the pending list
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/families/self-register",
                null,
                200,
            ).then((response) => {
                const ids = response.body.families.map((f) => f.Id);
                expect(ids).to.include(23);
            });

            // Then approve and verify removal
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/family/23/approve-review",
                null,
                200,
            ).then((response) => {
                expect(response.body).to.have.property("success", true);
            });

            cy.makePrivateAdminAPICall(
                "GET",
                "/api/families/self-register",
                null,
                200,
            ).then((response) => {
                const ids = response.body.families.map((f) => f.Id);
                expect(ids).to.not.include(23);
            });

            cy.makePrivateAdminAPICall("GET", "/api/person/116", null, 200).then((response) => {
                expect(response.body.NeedsReview).to.equal(false);
            });
        });

        it("Rejects approving a family that is not a pending self-registration", () => {
            // family 1 (Campbell) is staff-created
            cy.makePrivateAdminAPICall("POST", "/api/family/1/approve-review", null, 400);
        });
    });

    describe("GET /api/families/self-verify - Self-Verified Families", () => {
        it("Returns 200 with families array", () => {
            cy.makePrivateAdminAPICall(
                "GET",
                "/api/families/self-verify",
                null,
                200,
            ).then((response) => {
                expect(response.body).to.have.property("families");
                expect(response.body.families).to.be.an("array");
            });
        });
    });

    describe("POST /api/family/{id}/activate/{status} - Activate/Deactivate Family", () => {
        it("Activate endpoint responds without error", () => {
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/family/1/activate/true",
                null,
                200,
            ).then((response) => {
                expect(response.body).to.have.property("success");
                expect(response.body.success).to.be.true;
            });
        });
    });
});


describe("Family membership lifecycle (#13866)", () => {
    const people = [];
    const families = [];
    const readPerson = (id) => cy.makePrivateAdminAPICall("GET", `/api/person/${id}`, null, 200).its("body");
    const createPerson = (firstName, family) => createPersonInEditor({ FirstName: firstName, LastName: "FKLifecycle", Gender: 1, Classification: 1, Family: family, FamilyRole: 1 }).then((id) => {
        people.push(id);
        return id;
    });

    after(() => {
        families.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/family/${id}?deleteMembers=true`, null, [200, 404]));
        people.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/person/${id}`, null, [200, 404]));
    });

    it("assigns and unassigns a person, then deletes their family while keeping the person", () => {
        createPerson("Keep", -1).then((id) => {
            readPerson(id).then(({ FamId }) => {
                families.push(FamId);
                expect(FamId).to.be.greaterThan(0);
                savePersonEditor(id, { Family: 0 }).its("status").should("eq", 302);
                readPerson(id).its("FamId").should("be.null");
                savePersonEditor(id, { Family: FamId, FamilyRole: 1 }).its("status").should("eq", 302);
                readPerson(id).its("FamId").should("eq", FamId);
                cy.makePrivateAdminAPICall("DELETE", `/api/family/${FamId}?deleteMembers=false`, null, 200);
                readPerson(id).its("FamId").should("be.null");
            });
        });
    });

    it("deletes the person and family when requested", () => {
        createPerson("Delete", -1).then((id) => {
            readPerson(id).then(({ FamId }) => {
                families.push(FamId);
                cy.makePrivateAdminAPICall("DELETE", `/api/family/${FamId}?deleteMembers=true`, null, 200);
                cy.makePrivateAdminAPICall("GET", `/api/person/${id}`, null, 404);
                cy.makePrivateAdminAPICall("GET", `/api/family/${FamId}`, null, 404);
            });
        });
    });
});

describe("GET /api/family/{id}/geolocation", () => {
    const registered = [];
    after(() => cy.cleanupFamilies(registered));

    it("Returns the straight-line distance to a read-only caller", () => {
        cy.makePrivateNoPermAPICall("GET", "/api/family/1/geolocation", null, 200).then(({ body }) => {
            expect(body.Latitude).to.not.eq(0);
            expect(body.Longitude).to.not.eq(0);
            expect(Number(body.distance)).to.be.greaterThan(0);
            expect(body.duration).to.be.null;
        });
    });

    describe("Matching church and family coordinates", () => {
        let savedLatitude;
        let savedLongitude;

        before(() => {
            cy.getSystemConfig("iChurchLatitude").then((value) => {
                savedLatitude = value;
            });
            cy.getSystemConfig("iChurchLongitude").then((value) => {
                savedLongitude = value;
            });
        });

        after(() => {
            cy.restoreSystemConfig("iChurchLatitude", savedLatitude);
            cy.restoreSystemConfig("iChurchLongitude", savedLongitude);
        });

        it("Returns zero distance for matching coordinates", () => {
            const latitude = "30.618755";
            const longitude = "-65.929271";

            cy.request("POST", "/api/public/register/family", {
                Name: "ZeroDistance",
                people: [{ firstName: "Ada", lastName: "ZeroDistance", gender: 2, role: 1, email: "" }],
            }).then(({ body }) => {
                const familyId = body.Id;
                registered.push(familyId);

                saveFamilyEditor(familyId, {
                    Latitude: latitude,
                    Longitude: longitude,
                });

                cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/iChurchLatitude", { value: latitude }, 200);
                cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/iChurchLongitude", { value: longitude }, 200);

                cy.makePrivateNoPermAPICall("GET", `/api/family/${familyId}/geolocation`, null, 200)
                    .then(({ body }) => {
                        expect(Number(body.Latitude)).to.eq(Number(latitude));
                        expect(Number(body.Longitude)).to.eq(Number(longitude));
                        expect(body.distance).to.eq("0.00");
                    });
            });
        });
    });

    it("Requires authentication to read family coordinates", () => {
        cy.request({
            url: "/api/family/1/geolocation",
            headers: { Accept: "application/json" },
            failOnStatusCode: false,
        }).its("status").should("eq", 401);
    });

    it("Returns a null distance for a family without an address", () => {
        cy.request("POST", "/api/public/register/family", {
            Name: "NoAddress",
            people: [{ firstName: "Ada", lastName: "NoAddress", gender: 2, role: 1, email: "" }],
        }).then(({ body }) => {
            registered.push(body.Id);
            cy.makePrivateAdminAPICall("GET", `/api/family/${body.Id}/geolocation`, null, 200)
                .its("body.distance")
                .should("be.null");
        });
    });
});
