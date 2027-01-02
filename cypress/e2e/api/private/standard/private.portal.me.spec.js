/// <reference types="cypress" />
import { recordGuid } from "../../../../support/photo-guid-fixtures";
import { inOwnCookieJar } from "../../../../support/cookie-jar";
import { askForEmail, postCode, resetEmailSignIn, restoreSettings, signInEmail, useMemberSignIn } from "../../../../support/member-sign-in";
import { endPortalGrant, expireEmailChangeLinks } from "../../../../support/member-sign-in-fixtures";
import { auditRowsSince, newestAuditId } from "../../../../support/sign-in-audit";

// private.portal.me.spec.js
{
/**
 * Member Portal API (MP4, #9865) — `/api/portal/*`.
 *
 * The portal's API is session-only by design: `PortalApiMiddleware` refuses an
 * API key outright, so these tests establish a real browser session with the
 * emailed code and then use `cy.request()`, which shares that session's cookie.
 * No `x-api-key` is sent on those calls, so the PHP session survives them.
 *
 * What is under test (design §5.2, P11, P12):
 *   - the acting person is the session and nothing else: a `personId`,
 *     `familyId` or `admin` in the body is ignored, not obeyed and not 400
 *   - the family is the actor's own family; another family is untouched
 *   - only an adult of the family may write to it (403 otherwise)
 *   - an API-key caller is refused
 *   - every write leaves a timeline note
 *   - `<script>` in a field is stripped before it is stored
 *   - photos are served by the portal itself, because a member session may
 *     not read `/api/person/{id}/photo`, and a photo outside the member's
 *     own family is 404, never 403
 *
 * Personas, signed in with their email: Lena Black (person 100, family 20,
 * role 2 = Spouse, an adult of her family) and Darren Campbell (person 4,
 * family 1, role 4 = Other Relative, not an adult of his).
 */
describe("Member Portal API — /api/portal/me and /api/portal/family", () => {
    const adultUser = 100;
    const nonAdultUser = 4;

    const LENA_PERSON_ID = 100;
    const LENA_FAMILY_ID = 20;
    const OTHER_FAMILY_ID = 1;

    /** Sign in with the emailed code so cy.request() inherits a real session. */
    const portalLogin = (personId) => {
        cy.signInAsMember(personId);
        cy.request("/portal/");
    };

    /**
     * The session-wide CSRF token, read out of a rendered portal form the same
     * way a browser would.
     */
    const withCsrfToken = (callback) => {
        cy.request("/portal/profile/edit").then((response) => {
            const match = response.body.match(/name="csrf_token"\s+value="([a-f0-9]+)"/i);
            expect(match, "csrf_token hidden field present in the portal form").to.not.be.null;
            callback(match[1]);
        });
    };

    const portalPost = (url, body, token, expectedStatus) =>
        cy
            .request({
                method: "POST",
                url,
                body,
                failOnStatusCode: false,
                headers: { "content-type": "application/json", "X-CSRF-Token": token },
            })
            .then((response) => {
                expect(response.status).to.eq(expectedStatus);
                return response;
            });

    describe("Who may call it", () => {
        it("refuses an API-key caller, even an administrator's key", () => {
            cy.makePrivateAdminAPICall("GET", "/api/portal/me", null, 403);
        });

        it("answers a signed-in member with their own record", () => {
            portalLogin(adultUser);
            cy.request("/api/portal/me").then((response) => {
                expect(response.status).to.eq(200);
                expect(response.body.profile.id).to.eq(LENA_PERSON_ID);
                expect(response.body.profile.familyId).to.eq(LENA_FAMILY_ID);
                expect(response.body.profile.firstName).to.eq("Lena");
            });
        });

        it("rejects a write with no CSRF token", () => {
            portalLogin(adultUser);
            cy.request({
                method: "POST",
                url: "/api/portal/me",
                body: { cellPhone: "(206) 555-0000" },
                failOnStatusCode: false,
                headers: { "content-type": "application/json" },
            })
                .its("status")
                .should("eq", 403);
        });
    });

    describe("POST /api/portal/me — the allow-list", () => {
        it("saves an allow-listed field and reports what changed", () => {
            const phone = `(206) 555-${String(Date.now()).slice(-4)}`;
            portalLogin(adultUser);
            withCsrfToken((token) => {
                portalPost("/api/portal/me", { cellPhone: phone }, token, 200).then((response) => {
                    expect(response.body.success).to.eq(true);
                    expect(response.body.updated).to.deep.eq(["cellPhone"]);
                    expect(response.body.profile.cellPhone).to.eq(phone);
                });
            });
        });

        it("ignores personId, familyId and admin in the body instead of obeying or rejecting them", () => {
            const phone = `(206) 555-${String(Date.now()).slice(-4)}`;
            portalLogin(adultUser);
            withCsrfToken((token) => {
                portalPost(
                    "/api/portal/me",
                    {
                        personId: 1,
                        id: 1,
                        familyId: OTHER_FAMILY_ID,
                        famId: OTHER_FAMILY_ID,
                        admin: true,
                        EnteredBy: 1,
                        cellPhone: phone,
                    },
                    token,
                    200,
                ).then((response) => {
                    // The allow-listed field went through …
                    expect(response.body.updated).to.deep.eq(["cellPhone"]);
                    // … and nothing else moved: still Lena, still family 20.
                    expect(response.body.profile.id).to.eq(LENA_PERSON_ID);
                    expect(response.body.profile.familyId).to.eq(LENA_FAMILY_ID);
                });
            });

            // Person 1 (the seeded Church Admin) was not touched.
            cy.makePrivateAdminAPICall("GET", "/api/person/1", null, 200).then((response) => {
                expect(response.body.CellPhone || "").to.not.eq(phone);
            });
        });

        it("strips markup out of a submitted value", () => {
            const attack = '<script>alert("xss")</script>Portal';
            portalLogin(adultUser);
            withCsrfToken((token) => {
                portalPost("/api/portal/me", { workPhone: attack }, token, 200).then((response) => {
                    expect(response.body.profile.workPhone).to.not.contain("<script");
                    expect(response.body.profile.workPhone).to.not.contain("</script");
                });
            });
        });

        it("refuses a first name the person record cannot accept", () => {
            portalLogin(adultUser);
            withCsrfToken((token) => {
                portalPost("/api/portal/me", { firstName: "L" }, token, 400).then((response) => {
                    expect(response.body.success).to.eq(false);
                    expect(response.body.failures).to.be.an("array").and.not.be.empty;
                });
            });
            // The stored record is unchanged.
            cy.makePrivateAdminAPICall("GET", `/api/person/${LENA_PERSON_ID}`, null, 200).then((response) => {
                expect(response.body.FirstName).to.eq("Lena");
            });
        });

        it("writes a Member Portal note on the person", () => {
            const phone = `(206) 555-${String(Date.now()).slice(-4)}`;
            portalLogin(adultUser);
            withCsrfToken((token) => {
                portalPost("/api/portal/me", { cellPhone: phone }, token, 200);
            });

            // The portal note is a type='edit' audit entry, so it belongs to
            // the timeline rather than to /notes (which lists type='note' only).
            cy.makePrivateAdminAPICall("GET", `/api/timeline/person/${LENA_PERSON_ID}`, null, 200).then((response) => {
                expect(JSON.stringify(response.body.timeline)).to.contain("Edited via the Member Portal");
            });
        });
    });

    describe("POST /api/portal/me — language", () => {
        after(() => {
            portalLogin(adultUser);
            withCsrfToken((token) => portalPost("/api/portal/me", { language: "" }, token, 200));
        });

        it("saves a language the installation ships, and an empty one for the church's", () => {
            portalLogin(adultUser);
            withCsrfToken((token) => {
                portalPost("/api/portal/me", { language: "fr_FR" }, token, 200).then((response) => {
                    expect(response.body.updated).to.deep.eq(["language"]);
                    expect(response.body.profile.language).to.eq("fr_FR");
                });
                portalPost("/api/portal/me", { language: "fr_FR" }, token, 200).its("body.updated").should("deep.eq", []);
                portalPost("/api/portal/me", { language: "" }, token, 200).then((response) => {
                    expect(response.body.updated).to.deep.eq(["language"]);
                    expect(response.body.profile.language).to.eq("");
                });
            });
            cy.makePrivateAdminAPICall("GET", `/api/timeline/person/${LENA_PERSON_ID}`, null, 200).then((response) => {
                expect(JSON.stringify(response.body.timeline)).to.contain("Edited via the Member Portal: Language");
            });
        });

        it("refuses a language the installation does not ship, and saves nothing else", () => {
            const phone = `(206) 555-${String(Date.now()).slice(-4)}`;
            portalLogin(adultUser);
            withCsrfToken((token) => {
                portalPost("/api/portal/me", { language: "xx_XX", workPhone: phone }, token, 400)
                    .its("body.failures")
                    .should("include", "language: Please choose a language from the list.");
            });
            cy.request("/api/portal/me")
                .its("body.profile")
                .should((profile) => {
                    expect(profile.language).to.eq("");
                    expect(profile.workPhone).to.not.eq(phone);
                });
        });
    });

    describe("POST /api/portal/family — the adult-of-the-family rule", () => {
        it("lets an adult save the family address, ignoring a familyId in the body", () => {
            const address = `${String(Date.now()).slice(-5)} Avondale Ave`;
            portalLogin(adultUser);
            withCsrfToken((token) => {
                portalPost(
                    "/api/portal/family",
                    { familyId: OTHER_FAMILY_ID, id: OTHER_FAMILY_ID, address1: address },
                    token,
                    200,
                ).then((response) => {
                    expect(response.body.family.id).to.eq(LENA_FAMILY_ID);
                    expect(response.body.family.address1).to.eq(address);
                });
            });

            // The family named in the body is untouched — there was never a
            // parameter that could have reached it.
            cy.makePrivateAdminAPICall("GET", `/api/family/${OTHER_FAMILY_ID}`, null, 200).then((response) => {
                expect(response.body.Address1).to.not.eq(address);
            });
        });

        describe("a posted family email", () => {
            let familyBefore;

            beforeEach(() => {
                cy.makePrivateAdminAPICall("GET", `/api/family/${LENA_FAMILY_ID}`, null, 200).then((response) => {
                    familyBefore = response.body;
                    expect(response.body).to.not.have.property("Email");
                });
            });

            it("is absent from the family, including for a member who may not see contacts", () => {
                portalLogin(nonAdultUser);
                cy.request("/api/portal/family").then((response) => {
                    expect(response.headers).to.not.have.property("deprecation");
                    expect(response.body.canSeeContacts).to.eq(false);
                    expect(response.body.family).to.not.have.property("email");
                });
            });

            it("is ignored and stores nothing", () => {
                portalLogin(adultUser);
                withCsrfToken((token) => {
                    portalPost("/api/portal/family", { email: "household@example.com" }, token, 200).then((response) => {
                        expect(response.headers).to.not.have.property("deprecation");
                        expect(response.body.updated).to.deep.equal([]);
                        expect(response.body.family).to.not.have.property("email");
                    });
                });
                cy.makePrivateAdminAPICall("GET", `/api/family/${LENA_FAMILY_ID}`, null, 200).then((response) => {
                    expect(response.body).to.not.have.property("Email");
                    expect(response.body.DateLastEdited).to.eq(familyBefore.DateLastEdited);
                });
            });

            it("saves the rest of a write that also sends a family email", () => {
                const phone = `(206) 555-${String(Date.now()).slice(-4)}`;
                portalLogin(adultUser);
                withCsrfToken((token) => {
                    portalPost("/api/portal/family", { email: "household@example.com", homePhone: phone }, token, 200).then((response) => {
                        expect(response.body.updated).to.deep.equal(["homePhone"]);
                        expect(response.body.family.homePhone).to.eq(phone);
                        expect(response.body.family).to.not.have.property("email");
                    });
                    portalPost("/api/portal/family", { homePhone: familyBefore.HomePhone ?? "" }, token, 200);
                });
            });
        });

        it("refuses a member of the family who is not one of its adults", () => {
            portalLogin(nonAdultUser);
            cy.request("/api/portal/family").then((response) => {
                expect(response.status).to.eq(200);
                expect(response.body.canEdit).to.eq(false);
            });
            withCsrfToken((token) => {
                portalPost("/api/portal/family", { address1: "999 Nope St" }, token, 403).then((response) => {
                    expect(response.body.success).to.eq(false);
                });
            });

            cy.makePrivateAdminAPICall("GET", `/api/family/${OTHER_FAMILY_ID}`, null, 200).then((response) => {
                expect(response.body.Address1).to.not.eq("999 Nope St");
            });
        });

        it("writes a Member Portal note on the family", () => {
            const zip = String(Date.now()).slice(-5);
            portalLogin(adultUser);
            withCsrfToken((token) => {
                portalPost("/api/portal/family", { zip }, token, 200);
            });

            cy.makePrivateAdminAPICall("GET", `/api/timeline/family/${LENA_FAMILY_ID}`, null, 200).then((response) => {
                expect(JSON.stringify(response.body.timeline)).to.contain("Edited via the Member Portal");
            });
        });
    });

    describe("POST /api/portal/family/confirm", () => {
        it("refuses a change request with no comment", () => {
            portalLogin(adultUser);
            withCsrfToken((token) => {
                portalPost("/api/portal/family/confirm", { result: "change-needed" }, token, 400);
            });
        });

        it("records a no-change confirmation as the verify flow's own note", () => {
            portalLogin(adultUser);
            withCsrfToken((token) => {
                portalPost("/api/portal/family/confirm", { result: "no-change" }, token, 200).then((response) => {
                    expect(response.body.success).to.eq(true);
                });
            });

            cy.makePrivateAdminAPICall("GET", "/api/families/self-verify", null, 200).then((response) => {
                const notes = response.body.families || [];
                expect(notes.length, "the verify dashboard lists the portal confirmation").to.be.greaterThan(0);
                expect(notes.some((note) => note.FamId === LENA_FAMILY_ID)).to.eq(true);
            });
        });
    });

    describe("Photos — GET /api/portal/me/photo and /api/portal/family/members/{id}/photo", () => {
        // A member session is confined to /portal and /api/portal by
        // AuthMiddleware::isLimitedAccessAllowedPath(), so /api/person/{id}/photo
        // — where the portal used to point every <img src> — answers it with 403
        // and the avatar renders broken. The portal serves its own photo bytes
        // instead; these tests are the contract for that.
        //
        // Seeded photo files live in cypress/data/images/people, which the test
        // stack bind-mounts as Images/Person. The tests below upload Lena's
        // (person 100) through the portal, the same way the member does, and put
        // the tracked 100.png back afterwards. Samantha (person 102, the same
        // family) has one too and is only ever read.
        const LENA_PHOTO = "cypress/data/images/people/100.png";
        let lenaPhoto = null;
        // The seeded file starts as the legacy 100.png, but serving it once
        // adopts it under Lena's GUID and removes the legacy name (#10195) -
        // an earlier spec in this shard may already have done that, so capture
        // the bytes from the GUID name after a photo request has settled
        // where the file lives.
        before(() => {
            cy.makePrivateAdminAPICall("GET", "/api/person/100/photo", null, 200);
            recordGuid("Person", LENA_PERSON_ID).then((guid) => {
                cy.readFile(`cypress/data/images/people/${guid}.png`, null).then((bytes) => {
                    lenaPhoto = bytes;
                });
            });
        });
        // The upload is stored under Lena's GUID (#10195); remove it so the tracked
        // legacy 100.png is her photo again.
        after(() => {
            cy.makePrivateAdminAPICall("DELETE", "/api/person/100/photo", null, 200);
            cy.writeFile(LENA_PHOTO, lenaPhoto, null);
        });

        const PNG_1PX =
            "data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==";

        const FAMILY_MEMBER_WITH_PHOTO = 102; // Samantha Black, family 20
        const FAMILY_MEMBER_WITHOUT_PHOTO = 103; // Serenity Black, family 20
        const OUTSIDE_PERSON_WITH_PHOTO = 44; // Rhonda Diaz, family 9
        const MISSING_PERSON = 987654;

        /** GET an image URL on the current session, without failing on 404. */
        /**
         * A URL the API handed out already carries the install's root path, so it is
         * resolved against the base URL's origin; a subdirectory install would
         * otherwise get the prefix twice. A literal route in this spec stays relative
         * to the base URL, which includes that prefix.
         */
        const getPhoto = (url, fromApi = false) =>
            cy.request({
                url: fromApi ? new URL(url, Cypress.config("baseUrl")).href : url,
                encoding: "binary",
                failOnStatusCode: false,
            });

        const expectImage = (response) => {
            expect(response.status).to.eq(200);
            expect(response.headers["content-type"]).to.match(/^image\//);
            expect(response.body.length, "the response carries image bytes").to.be.greaterThan(0);
        };

        /** Give the acting member a photo through the portal's own upload route. */
        const uploadOwnPhoto = () => {
            withCsrfToken((token) => {
                portalPost("/api/portal/me/photo", { imgBase64: PNG_1PX }, token, 200);
            });
        };

        it("refuses an API-key caller, like every other portal route", () => {
            cy.makePrivateAdminAPICall("GET", "/api/portal/me/photo", null, 403);
            cy.makePrivateAdminAPICall(
                "GET",
                `/api/portal/family/members/${FAMILY_MEMBER_WITH_PHOTO}/photo`,
                null,
                403,
            );
        });

        it("serves the member their own photo, right after they upload it", () => {
            portalLogin(adultUser);
            uploadOwnPhoto();
            getPhoto("/api/portal/me/photo").then(expectImage);
        });

        it("hands out a photo URL the member's own session can actually fetch", () => {
            // The regression this block exists for: the profile used to carry
            // /api/person/{id}/photo, which the member's own session may not read.
            portalLogin(adultUser);
            uploadOwnPhoto();
            cy.request("/api/portal/me").then((profile) => {
                const photoUrl = profile.body.profile.photoUrl;
                expect(photoUrl, "the profile carries a photo URL").to.match(/\/api\/portal\/me\/photo/);
                getPhoto(photoUrl, true).then(expectImage);
            });
        });

        it("404s for a member who has never uploaded a photo", () => {
            portalLogin(nonAdultUser); // person 4 has no photo file
            getPhoto("/api/portal/me/photo").its("status").should("eq", 404);
        });

        it("serves the photo of somebody in the member's own family, never from the browser cache", () => {
            portalLogin(adultUser);
            getPhoto(`/api/portal/family/members/${FAMILY_MEMBER_WITH_PHOTO}/photo`).then((response) => {
                expectImage(response);
                expect(response.headers["cache-control"]).to.contain("no-store");
            });
        });

        it("hands out family photo URLs the member's own session can fetch", () => {
            portalLogin(adultUser);
            cy.request("/api/portal/family").then((family) => {
                const withPhotos = family.body.members.filter((member) => member.photoUrl);
                expect(withPhotos.length, "at least one seeded family member has a photo").to.be.greaterThan(0);
                for (const member of withPhotos) {
                    expect(member.photoUrl).to.match(/\/api\/portal\/(me|family\/members\/\d+)\/photo/);
                    getPhoto(member.photoUrl, true).then(expectImage);
                }
            });
        });

        it("404s for a member of the family who has no photo", () => {
            portalLogin(adultUser);
            getPhoto(`/api/portal/family/members/${FAMILY_MEMBER_WITHOUT_PHOTO}/photo`).its("status").should("eq", 404);
        });

        it("404s — not 403 — for a person outside the member's family", () => {
            // 404 rather than 403 on purpose: a 403 would confirm that the id
            // names a real person who has a photo, which is exactly what a
            // member outside that family must not learn.
            portalLogin(adultUser);
            getPhoto(`/api/portal/family/members/${OUTSIDE_PERSON_WITH_PHOTO}/photo`).its("status").should("eq", 404);
        });

        it("404s for a person id that does not exist, the same way", () => {
            portalLogin(adultUser);
            getPhoto(`/api/portal/family/members/${MISSING_PERSON}/photo`).its("status").should("eq", 404);
        });
    });

    describe("POST /api/portal/family/members", () => {
        const createdPersonIds = [];

        after(() => {
            cy.cleanupPeople(createdPersonIds);
        });

        it("creates a pending self-registration in the actor's own family", () => {
            const firstName = `Api${String(Date.now()).slice(-6)}`;
            portalLogin(adultUser);
            withCsrfToken((token) => {
                portalPost(
                    "/api/portal/family/members",
                    { firstName, lastName: "Black", role: 3, familyId: OTHER_FAMILY_ID },
                    token,
                    200,
                ).then((response) => {
                    expect(response.body.success).to.eq(true);
                    expect(response.body.personId).to.be.greaterThan(0);
                    createdPersonIds.push(response.body.personId);

                    cy.makePrivateAdminAPICall("GET", `/api/person/${response.body.personId}`, null, 200).then(
                        (person) => {
                            expect(person.body.FirstName).to.eq(firstName);
                            // The actor's family, not the one named in the body.
                            expect(person.body.FamId).to.eq(LENA_FAMILY_ID);
                            // Pending, never live: Person::SELF_REGISTER is -1.
                            expect(person.body.EnteredBy).to.eq(-1);
                        },
                    );
                });
            });
        });

        const proposeMember = (firstName, role) => {
            portalLogin(adultUser);
            withCsrfToken((token) => {
                portalPost("/api/portal/family/members", { firstName, lastName: "Black", role }, token, 200).then(
                    (response) => {
                        createdPersonIds.push(response.body.personId);
                        cy.wrap(response.body.personId).as("proposedId");
                    },
                );
            });
            return cy
                .get("@proposedId")
                .then((personId) => cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200));
        };

        [
            { role: 1, label: "Head of Household" },
            { role: 2, label: "Spouse" },
        ].forEach(({ role, label }) => {
            it(`keeps a proposed ${label} role and names it in the family timeline`, () => {
                const firstName = `Adl${role}${String(Date.now()).slice(-6)}`;
                proposeMember(firstName, role).then((person) => {
                    expect(person.body.FmrId).to.eq(role);
                    expect(person.body.NeedsReview).to.eq(true);
                });

                cy.makePrivateAdminAPICall("GET", `/api/timeline/family/${LENA_FAMILY_ID}`, null, 200).then(
                    (response) => {
                        expect(response.body.timeline.map((item) => item.text)).to.include(
                            `Added through the Member Portal and waiting for review: ${firstName} Black (${label})`,
                        );
                    },
                );
            });
        });

        it("escapes the proposed member's name in the family timeline note", () => {
            const stamp = String(Date.now()).slice(-6);
            proposeMember(`D'Ann & Bo${stamp}`, 2);

            cy.makePrivateAdminAPICall("GET", `/api/timeline/family/${LENA_FAMILY_ID}`, null, 200).then(
                (response) => {
                    expect(response.body.timeline.map((item) => item.text)).to.include(
                        `Added through the Member Portal and waiting for review: D&#039;Ann &amp; Bo${stamp} Black (Spouse)`,
                    );
                },
            );
        });

        it("files a role the installation does not offer under the child role", () => {
            proposeMember(`Unk${String(Date.now()).slice(-6)}`, 99).then((person) => {
                // sDirRoleChild defaults to 3.
                expect(person.body.FmrId).to.eq(3);
            });
        });

        it("refuses a member who is not an adult of the family", () => {
            portalLogin(nonAdultUser);
            withCsrfToken((token) => {
                portalPost("/api/portal/family/members", { firstName: "Nope", lastName: "Nope" }, token, 403);
            });
        });

        it("refuses a name the person record cannot accept", () => {
            portalLogin(adultUser);
            withCsrfToken((token) => {
                portalPost("/api/portal/family/members", { firstName: "A", lastName: "B" }, token, 400).then(
                    (response) => {
                        expect(response.body.failures).to.be.an("array").and.not.be.empty;
                    },
                );
            });
        });
    });
});
}

// private.portal.emails.spec.js
{
/**
 * Member Portal — Email History API (`/api/portal/me/emails`).
 *
 * The portal's read side of the email history #9877 writes. Like every other
 * `/api/portal/*` route it is session-only and takes no person id: the actor is
 * the session (design P11), so a member can only ever page through their own
 * history.
 *
 * What is under test:
 *   - the list returns only the acting member's rows, newest first, with the
 *     same `rows/total/page/limit/pages` envelope the staff endpoint uses
 *   - only mail that was sent, with no delivery status: queued, failed and
 *     skipped rows are left out and their ids are 404 (#10356)
 *   - `limit` paginates and is clamped; `page` is sanitized
 *   - list rows never carry the body; the detail route does
 *   - another person's row is 404, not 403 — even a person in the member's own
 *     family, because family membership is not permission to read their mail
 *   - an unknown id is the same 404
 *   - an API-key caller is refused, exactly as on `/api/portal/me`
 *
 * Fixtures are seeded by sending real email through `POST /api/email/send`
 * (#9876), which is what writes `email_log_eml` rows in the first place, so the
 * test exercises the whole chain rather than hand-written rows.
 *
 * Personas: Lena Black (person 100, family 20, signed in with her email) and
 * Samantha Black (person 102, the same family).
 */
const LENA_PERSON_ID = 100;
const SAMANTHA_PERSON_ID = 102;

const tag = `portal-email-${Date.now()}`;

/**
 * The address the seeded messages actually went to, captured from the send
 * API's own report rather than hard-coded: `private.portal.me.spec.js` changes
 * Lena's email as part of testing the profile write, so whichever spec runs
 * first decides what her address is by the time these rows are written.
 */
let sentToAddress;

/** Sign in with the emailed code so cy.request() inherits a real session. */
const portalLogin = () => {
    cy.signInAsMember(100);
    cy.request("/portal/");
};

const portalGet = (url, expectedStatus = 200) =>
    cy.request({ url, failOnStatusCode: false }).then((response) => {
        expect(response.status, url).to.eq(expectedStatus);
        return response;
    });

describe("Member Portal API — /api/portal/me/emails", () => {
    before(() => {
        // Three messages to Lena and one to another member of her family. The
        // subjects carry the run's tag so a re-run never reads the last run's
        // rows. Sent oldest first, so "newest first" is a real assertion.
        for (const n of [1, 2, 3]) {
            cy.sendComposerEmailNow({
                personIds: [LENA_PERSON_ID],
                subject: `${tag} message ${n}`,
                body: `Body of message ${n} for Lena`,
            }).then((result) => {
                expect(result.progress.sent).to.eq(1);
                sentToAddress = result.queued[0].email;
            });
        }
        cy.sendComposerEmailNow({
            personIds: [SAMANTHA_PERSON_ID],
            subject: `${tag} not for Lena`,
            body: "This one belongs to Samantha",
        }).then((result) => expect(result.progress.sent).to.eq(1));
    });

    describe("The list", () => {
        beforeEach(() => {
            portalLogin();
        });

        it("Returns the member's own rows, newest first, in the standard envelope", () => {
            portalGet("/api/portal/me/emails").then((resp) => {
                const { rows, total, page, limit, pages } = resp.body;
                expect(page).to.eq(1);
                expect(limit).to.eq(25);
                expect(total).to.be.at.least(3);
                expect(pages).to.be.at.least(1);

                const dates = rows.map((r) => r.dateSent);
                expect([...dates].sort().reverse(), "newest first").to.deep.equal(dates);

                for (const row of rows) {
                    expect(row.personId, "every row belongs to the acting member").to.eq(LENA_PERSON_ID);
                    expect(row, "the list never carries the body").to.not.have.property("body");
                }

                const mine = rows.filter((r) => r.subject.startsWith(tag));
                expect(mine.map((r) => r.subject)).to.deep.equal([
                    `${tag} message 3`,
                    `${tag} message 2`,
                    `${tag} message 1`,
                ]);
                expect(mine[0]).to.include({
                    kind: "composer",
                    kindLabel: "Message",
                    hasBody: true,
                });
                expect(mine[0]).to.not.have.any.keys("status", "statusLabel", "attempts", "error");
                expect(mine[0].address, "the row names the address it went to").to.eq(sentToAddress);
            });
        });

        it("Never lists another person's row, not even one in the same family", () => {
            portalGet("/api/portal/me/emails?limit=100").then((resp) => {
                expect(resp.body.rows.some((r) => r.subject === `${tag} not for Lena`)).to.eq(false);
                expect(resp.body.rows.some((r) => r.personId !== LENA_PERSON_ID)).to.eq(false);
            });
        });

        it("Paginates on limit and page", () => {
            portalGet("/api/portal/me/emails?limit=2").then((resp) => {
                expect(resp.body.limit).to.eq(2);
                expect(resp.body.rows).to.have.length(2);
                expect(resp.body.pages).to.be.at.least(2);

                portalGet("/api/portal/me/emails?limit=2&page=2").then((second) => {
                    expect(second.body.page).to.eq(2);
                    expect(second.body.rows.length).to.be.at.least(1);
                    const firstIds = resp.body.rows.map((r) => r.id);
                    for (const row of second.body.rows) {
                        expect(firstIds, "page 2 is a different slice").to.not.include(row.id);
                    }
                });
            });
        });

        it("Sanitizes page and limit rather than failing on them", () => {
            // Not a positive integer means "unset", not "as small as possible":
            // each falls back to its default rather than to the clamp's floor.
            portalGet("/api/portal/me/emails?page=0&limit=0").then((resp) => {
                expect(resp.body.page).to.eq(1);
                expect(resp.body.limit).to.eq(25);
            });
            portalGet("/api/portal/me/emails?page=-4&limit=nonsense").then((resp) => {
                expect(resp.body.page).to.eq(1);
                expect(resp.body.limit).to.eq(25);
            });
            portalGet("/api/portal/me/emails?limit=5000").then((resp) => {
                expect(resp.body.limit, "limit is capped at 100").to.eq(100);
            });
        });
    });

    describe("Only mail that went out", () => {
        it("Leaves out failed and skipped mail, and answers 404 for it", () => {
            portalLogin();
            portalGet("/api/portal/me/emails?limit=100").then((resp) => {
                const subjects = resp.body.rows.map((r) => r.subject);
                expect(subjects).to.include(`${tag} message 1`);
                expect(subjects).to.not.include("Seeded failed message for Lena");
                expect(subjects).to.not.include("Seeded skipped birthday greeting for Lena");
            });
            // Seeded rows 8 (failed) and 9 (skipped) are addressed to Lena.
            portalGet("/api/portal/me/emails/8", 404);
            portalGet("/api/portal/me/emails/9", 404);
        });

        it("Leaves out queued mail until it has been sent", () => {
            const subject = `${tag} queued`;
            cy.makePrivateAdminAPICall("POST", "/api/email/send", {
                personIds: [LENA_PERSON_ID],
                subject,
                body: "Waiting in the queue",
            }).then((sent) => {
                cy.makePrivateAdminAPICall("GET", `/api/email/log?personId=${LENA_PERSON_ID}&limit=100`).then((log) => {
                    const queued = log.body.rows.find((r) => r.subject === subject);
                    expect(queued.status).to.eq("queued");

                    portalLogin();
                    portalGet("/api/portal/me/emails?limit=100").then((resp) => {
                        expect(resp.body.rows.map((r) => r.subject)).to.not.include(subject);
                    });
                    portalGet(`/api/portal/me/emails/${queued.id}`, 404);

                    cy.makePrivateAdminAPICall("POST", `/api/email/batches/${sent.body.batch}/send`)
                        .its("body.sent")
                        .should("eq", 1);
                    portalLogin();
                    portalGet(`/api/portal/me/emails/${queued.id}`).its("body.subject").should("eq", subject);
                });
            });
        });
    });

    describe("One email", () => {
        beforeEach(() => {
            portalLogin();
        });

        it("Returns the member's own row with its stored body", () => {
            portalGet("/api/portal/me/emails?limit=100").then((list) => {
                const row = list.body.rows.find((r) => r.subject === `${tag} message 1`);
                expect(row, "the seeded message is in the history").to.not.be.undefined;

                portalGet(`/api/portal/me/emails/${row.id}`).then((resp) => {
                    expect(resp.body.id).to.eq(row.id);
                    expect(resp.body.subject).to.eq(`${tag} message 1`);
                    expect(resp.body.personId).to.eq(LENA_PERSON_ID);
                    expect(resp.body.body).to.include("Body of message 1 for Lena");
                });
            });
        });

        it("Answers 404 for a row addressed to somebody else", () => {
            // Read the other person's row id with an administrator's key, then
            // ask for it as Lena: the answer must be indistinguishable from an
            // id that does not exist.
            cy.makePrivateAdminAPICall("GET", `/api/email/log?personId=${SAMANTHA_PERSON_ID}&limit=100`).then((resp) => {
                const foreign = resp.body.rows.find((r) => r.subject === `${tag} not for Lena`);
                expect(foreign, "Samantha's row exists").to.not.be.undefined;

                portalLogin();
                portalGet(`/api/portal/me/emails/${foreign.id}`, 404);
            });
        });

        it("Answers 404 for an id that does not exist", () => {
            portalGet("/api/portal/me/emails/99999999", 404);
        });
    });

    describe("Who may call it", () => {
        it("Refuses an API-key caller, even an administrator's key", () => {
            cy.makePrivateAdminAPICall("GET", "/api/portal/me/emails", null, 403);
            cy.makePrivateAdminAPICall("GET", "/api/portal/me/emails/1", null, 403);
        });
    });
});
}

// private.portal.email-change.spec.js
{
/**
 * Member sign-in row 10 (#10463): a member changes their own email in the
 * portal (docs/member-sign-in-design.md §9). The new address gets a link and
 * the change happens when it is used; the old address gets a notice.
 *
 * Persona: Lena Black (person 100, family 20, spouse), signed in by email at
 * /portal/login. Amanda Black (99) is in her family.
 * The proven email has no HTTP surface, so it is read with cy.dbQuery(); the
 * hooks put the people, their links and the email history back.
 */

const LENA = { id: 100, email: "lena.walker@example.com" };
const AMANDA = { id: 99, email: "amanda.black@example.com" };

const db = (sql, params = []) =>
    cy.dbQuery(sql, params).then((result) => {
        expect(result.error, sql).to.be.null;
        return result.rows;
    });

const signInToPortal = () => {
    cy.clearCookies();
    resetEmailSignIn([LENA.id]);
    askForEmail(LENA.email);
    signInEmail(LENA.email).then(({ code }) => postCode(code));
    cy.request("/api/portal/me").its("body.profile.id").should("eq", LENA.id);
    cy.task("mail:clear");
};

const csrfToken = () =>
    cy.request("/portal/profile/edit").then((response) => response.body.match(/name="csrf_token"\s+value="([^"]+)"/i)[1]);

const saveProfile = (body) =>
    csrfToken().then((token) =>
        cy.request({
            method: "POST",
            url: "/api/portal/me",
            body,
            failOnStatusCode: false,
            headers: { "content-type": "application/json", "X-CSRF-Token": token },
        }),
    );

const profile = () => cy.request("/api/portal/me").its("body.profile");

const mailTo = (address) =>
    cy.task("mail:list", { limit: 100 }).then((result) =>
        (result.body?.messages || []).filter((message) =>
            (message.To || []).some((to) => (to.Address || "").toLowerCase() === address.toLowerCase()),
        ),
    );

const confirmLinkIn = (message) =>
    cy.task("mail:get", { id: message.ID }).then((result) => {
        const match = (result.body?.HTML || "").match(/\/portal\/email\/confirm\/[0-9a-f]{64}/);
        expect(match, "confirm link in the email").to.not.be.null;
        return match[0];
    });

/** Opens a link in a fresh browser, as a mail client would, keeping the member's session. */
const inFreshBrowser = (call) =>
    cy.getCookies().then((cookies) => {
        cy.clearCookies();
        call();
        cy.clearCookies();
        cookies.forEach(({ name, value, path, domain, httpOnly, secure, sameSite }) => {
            cy.setCookie(name, value, { path, domain, httpOnly, secure, sameSite });
        });
    });

const stateOf = (body) => body.match(/data-state="([a-z]+)"/)[1];

const openLink = (path) => cy.request(path).then((page) => ({ state: stateOf(page.body), body: page.body }));

const pressConfirm = (path, body) => {
    const token = body.match(/name="csrf_token"\s+value="([^"]+)"/i)[1];
    return cy.request({ method: "POST", url: path, form: true, body: { csrf_token: token } }).then((page) => stateOf(page.body));
};

describe("A member changes their own email in the portal (§9)", () => {
    const saved = {};

    let lastEmailLogId;
    let savedSmtpHost;

    before(() => {
        useMemberSignIn(saved);
        db("SELECT COALESCE(MAX(eml_ID), 0) AS id FROM email_log_eml").then((rows) => {
            lastEmailLogId = Number(rows[0].id);
        });
    });

    after(() => {
        restoreSettings(saved);
        // Other specs read the seeded email history of these people.
        db("DELETE FROM email_log_eml WHERE eml_ID > ?", [lastEmailLogId]);
    });

    beforeEach(() => {
        cy.task("mail:clear");
        cy.expireSignInThrottle("email-change.person");
    });

    afterEach(() => {
        cy.restoreSystemConfig("sSMTPHost", savedSmtpHost);
        savedSmtpHost = undefined;
        cy.clearCookies();
        db("UPDATE person_per SET per_Email = ? WHERE per_ID = ?", [LENA.email, LENA.id]);
        db("UPDATE person_per SET per_Email = ? WHERE per_ID = ?", [AMANDA.email, AMANDA.id]);
        db("DELETE FROM person_signin_psi WHERE psi_per_ID = ?", [LENA.id]);
        db("DELETE FROM person_email_change_pec WHERE pec_per_ID = ?", [LENA.id]);
        db("DELETE FROM person_signin_request_psr WHERE psr_per_ID = ?", [LENA.id]);
        cy.expireSignInThrottle("email-change.person");
    });

    it("sends a link to the new address and a notice to the old one, and changes the email only when the link is used", () => {
        const newEmail = `lena.own.${Date.now()}@example.com`;
        signInToPortal();
        newestAuditId().then((startId) => {
            saveProfile({ email: newEmail }).then((response) => {
                expect(response.status).to.eq(200);
                expect(response.body.pendingEmail).to.eq(newEmail);
                expect(response.body.updated).to.deep.eq([]);
                expect(response.body.profile.email).to.eq(LENA.email);
                expect(response.body.profile.pendingEmail).to.eq(newEmail);
            });

            mailTo(LENA.email).then((messages) => {
                expect(messages).to.have.length(1);
                expect(messages[0].Subject).to.contain("A change of your email address was requested");
                cy.task("mail:get", { id: messages[0].ID }).its("body.Text").should("contain", newEmail);
            });
            mailTo(newEmail).then((messages) => {
                expect(messages).to.have.length(1);
                expect(messages[0].Subject).to.contain("Confirm your email address");
                confirmLinkIn(messages[0]).then((path) => {
                    inFreshBrowser(() => {
                        openLink(path).then(({ state, body }) => {
                            expect(state).to.eq("confirm");
                            expect(body).to.contain(newEmail);
                            inOwnCookieJar(() =>
                                cy.makePrivateAdminAPICall("GET", `/api/person/${LENA.id}`, null, 200).its("body.Email").should("eq", LENA.email),
                            );
                            pressConfirm(path, body).should("eq", "done");
                            pressConfirm(path, body).should("eq", "invalid");
                        });
                    });
                });
            });

            profile().then((body) => {
                expect(body.email).to.eq(newEmail);
                expect(body.pendingEmail).to.eq("");
            });
            db("SELECT psi_ProvenEmail FROM person_signin_psi WHERE psi_per_ID = ?", [LENA.id]).its("0.psi_ProvenEmail").should("eq", newEmail);
            inOwnCookieJar(() =>
                cy
                    .makePrivateAdminAPICall("GET", `/api/timeline/person/${LENA.id}`, null, 200)
                    .its("body.timeline")
                    .then((timeline) => {
                        expect(timeline.filter((item) => item.type === "edit").map((item) => item.text)).to.include(
                            `Email changed via the Member Portal from ${LENA.email} to ${newEmail}`,
                        );
                    }),
            );
            auditRowsSince(LENA.id, startId).then((all) => {
                const rows = all.filter((row) => row.event.startsWith("email_"));
                expect(rows).to.have.length(1);
                expect(rows[0].event).to.eq("email_changed");
                expect(rows[0].email).to.eq(newEmail);
                expect(rows[0].detail).to.eq(`from=${LENA.email}; via=portal`);
            });
        });
    });

    it("a sign-in code already emailed to the old address stops working once the member's change is confirmed", () => {
        const newEmail = `lena.moved.${Date.now()}@example.com`;
        const useCookies = (cookies) => {
            cy.clearCookies();
            cookies.forEach(({ name, value, path, domain, httpOnly, secure, sameSite }) => {
                cy.setCookie(name, value, { path, domain, httpOnly, secure, sameSite });
            });
        };
        signInToPortal();
        newestAuditId().as("startId");
        cy.getCookies().then((memberBrowser) => {
            cy.clearCookies();
            askForEmail(LENA.email);
            signInEmail(LENA.email).then(({ code }) => {
                cy.getCookies().then((otherBrowser) => {
                    useCookies(memberBrowser);
                    saveProfile({ email: newEmail }).its("status").should("eq", 200);
                    mailTo(newEmail).then((messages) => confirmLinkIn(messages[0])).then((path) => {
                        inFreshBrowser(() => openLink(path).then(({ body }) => pressConfirm(path, body).should("eq", "done")));
                    });
                    profile().its("email").should("eq", newEmail);

                    useCookies(otherBrowser);
                    postCode(code).its("body").should("include", "That code did not work");
                    cy.get("@startId").then((startId) =>
                        auditRowsSince(LENA.id, startId).then((rows) => {
                            expect(rows.filter((row) => row.event === "request_cancelled").map((row) => row.reason)).to.deep.eq(["email_changed"]);
                        }),
                    );
                });
            });
        });
    });

    it("a new request cancels the open one, and an expired link can't be used", () => {
        const first = `lena.first.${Date.now()}@example.com`;
        const second = `lena.second.${Date.now()}@example.com`;
        signInToPortal();
        saveProfile({ email: first }).its("status").should("eq", 200);
        saveProfile({ email: second }).its("body.pendingEmail").should("eq", second);

        mailTo(first).then((messages) => confirmLinkIn(messages[0])).then((path) => {
            inFreshBrowser(() => openLink(path).its("state").should("eq", "invalid"));
        });
        mailTo(second).then((messages) => confirmLinkIn(messages[0])).then((path) => {
            expireEmailChangeLinks(LENA.id);
            inFreshBrowser(() => openLink(path).its("state").should("eq", "invalid"));
        });
        profile().then((body) => {
            expect(body.email).to.eq(LENA.email);
            expect(body.pendingEmail).to.eq("");
        });
    });

    it("saving the address on record again sends nothing and changes nothing", () => {
        signInToPortal();
        saveProfile({ email: ` ${LENA.email.toUpperCase()} ` }).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.body.pendingEmail).to.eq("");
            expect(response.body.profile.email).to.eq(LENA.email);
        });
        cy.task("mail:list", { limit: 10 }).its("body.messages").should("have.length", 0);
    });

    it("refuses an empty or invalid address, and saves the other fields only when the email is accepted", () => {
        signInToPortal();
        saveProfile({ email: "" }).its("status").should("eq", 400);
        saveProfile({ email: "not-an-address", middleName: "Refused" }).then((response) => {
            expect(response.status).to.eq(400);
            expect(response.body.failures[0]).to.match(/^email: /);
        });
        profile().its("middleName").should("not.eq", "Refused");
    });

    describe("with a given portal grant", () => {
        let grantId = 0;

        beforeEach(() => {
            cy.makePrivateAdminAPICall(
                "POST",
                `/admin/api/person/${LENA.id}/sign-in/grants`,
                { capability: "portal.family.contacts.view", scopeId: 3, endsOn: new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10), reason: "Email change spec" },
                201,
            ).then(({ body }) => {
                grantId = body.grantId;
            });
        });

        afterEach(() => {
            cy.makePrivateAdminAPICall("POST", `/admin/api/person/${LENA.id}/sign-in/grants/${grantId}/remove`, null, [200, 404]);
        });

        it("a person with a given portal grant can't change their own email while the grant lasts", () => {
            signInToPortal();
            profile().its("emailLocked").should("eq", true);
            cy.request("/portal/profile/edit").its("body").should("match", /id="portal-email"[^>]*readonly/);
            saveProfile({ email: `lena.granted.${Date.now()}@example.com` }).its("status").should("eq", 403);
            cy.task("mail:list", { limit: 10 }).its("body.messages").should("have.length", 0);

            endPortalGrant(grantId);
            profile().its("emailLocked").should("eq", false);
        });
    });

    it("keeps the open link when the next one can't be sent", () => {
        const firstEmail = `lena.first.${Date.now()}@example.com`;
        signInToPortal();
        saveProfile({ email: firstEmail }).its("status").should("eq", 200);
        cy.getSystemConfig("sSMTPHost").then((smtpHost) => {
            savedSmtpHost = smtpHost;
            cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/sSMTPHost", { value: "127.0.0.1:9" }, 200);
        });
        saveProfile({ email: `lena.second.${Date.now()}@example.com` }).its("status").should("eq", 503);
        cy.then(() => {
            cy.restoreSystemConfig("sSMTPHost", savedSmtpHost);
            savedSmtpHost = undefined;
        });
        mailTo(firstEmail).then((messages) =>
            confirmLinkIn(messages[0]).then((path) => {
                inFreshBrowser(() => {
                    openLink(path).then(({ body }) => pressConfirm(path, body).should("eq", "done"));
                });
            }),
        );
        profile().its("email").should("eq", firstEmail);
    });

    it("a link stops working once the person is given a portal grant", () => {
        const newEmail = `lena.late.${Date.now()}@example.com`;
        signInToPortal();
        saveProfile({ email: newEmail }).its("status").should("eq", 200);
        cy.makePrivateAdminAPICall(
            "POST",
            `/admin/api/person/${LENA.id}/sign-in/grants`,
            { capability: "portal.family.contacts.view", scopeId: 3, endsOn: new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10), reason: "Email change spec" },
            201,
        ).then(({ body: grant }) => {
            mailTo(newEmail).then((messages) =>
                confirmLinkIn(messages[0]).then((path) => {
                    inFreshBrowser(() => {
                        openLink(path).then(({ body }) => {
                            pressConfirm(path, body).should("eq", "invalid");
                            pressConfirm(path, body).should("eq", "invalid");
                        });
                    });
                }),
            );
            profile().its("email").should("eq", LENA.email);
            cy.makePrivateAdminAPICall("POST", `/admin/api/person/${LENA.id}/sign-in/grants/${grant.grantId}/remove`, null, [200, 404]);
        });
    });

    it("a family adult can't change another member's email", () => {
        signInToPortal();
        saveProfile({ personId: AMANDA.id, id: AMANDA.id, email: "household.change@example.com" }).its("status").should("eq", 200);
        csrfToken().then((token) =>
            cy.request({
                method: "POST",
                url: "/api/portal/family",
                body: { email: "household.change@example.com" },
                headers: { "content-type": "application/json", "X-CSRF-Token": token },
            }),
        );
        profile().its("pendingEmail").should("eq", "household.change@example.com");
        mailTo(AMANDA.email).should("have.length", 0);
        cy.makePrivateAdminAPICall("GET", `/api/person/${AMANDA.id}`, null, 200).its("body.Email").should("eq", AMANDA.email);
    });

    it("limits how often a member may ask in an hour", () => {
        signInToPortal();
        Cypress._.times(5, (n) => {
            saveProfile({ email: `lena.many.${n}.${Date.now()}@example.com` }).its("status").should("eq", 200);
        });
        saveProfile({ email: `lena.many.last.${Date.now()}@example.com` }).its("status").should("eq", 429);
    });
});
}

// private.portal.giving.spec.js
{
// Personas, signed in as members by emailed code: in the Campbell family (1) Alice (901)
// is head of household and Darren (4) is another relative; Lena Black (100) is in family 20.
// Every active fund is offered. The pledges here use two funds the spec creates, so no seeded gift counts toward them.
describe("Member Portal pledges API — /api/portal/giving/pledges", () => {
    const HOH = 901;
    const MEMBER = 4;
    const OTHER_FAMILY = 100;
    const API = "/api/portal/giving/pledges";
    const createdKeys = [];
    const stamp = Date.now();
    const fundA = { name: `Pledge Spec A ${stamp}` };
    const fundB = { name: `Pledge Spec B ${stamp}` };
    const fundC = { name: `Pledge Spec C ${stamp}` };
    const givenGrants = [];
    let savedShowGiving;
    let today;

    const portalLogin = (personId) => {
        cy.clearCookies();
        cy.signInAsMember(personId);
    };
    const csrf = () =>
        cy.request("/portal/profile/edit").then((response) => response.body.match(/name="csrf_token"\s+value="([^"]+)"/i)[1]);
    const send = (method, url, body, status) =>
        csrf().then((token) =>
            cy
                .request({ method, url, body, failOnStatusCode: false, headers: { "X-CSRF-Token": token } })
                .then((response) => {
                    expect(response.status, `${method} ${url}`).to.eq(status);
                    return response.body;
                }),
        );
    const cards = () => cy.request(API).its("body.pledges");
    const line = (fund, amount) => ({ fund, amount });
    const pledge = (extra = {}) => ({ funds: [line(fundA.id, 50)], owner: "me", schedule: "Monthly", start: today, ...extra });
    const recordPayment = (giver, amount) =>
        cy
            .makePrivateAdminAPICall(
                "POST",
                "/api/payments/pledges",
                {
                    type: "Payment",
                    iMethod: "CASH",
                    Date: today,
                    FundSplit: JSON.stringify([{ FundID: String(fundA.id), Amount: amount, NonDeductible: 0, Comment: "" }]),
                    ...giver,
                },
                200,
            )
            .then(({ body }) => createdKeys.push(body.groupKey));

    before(() => {
        [fundA, fundB, fundC].forEach((fund) =>
            cy.makePrivateAdminAPICall("POST", "/finance/api/funds", { name: fund.name }, 201).then(({ body }) => {
                fund.id = body.fund.id;
            }),
        );
        cy.getSystemConfig("bPortalShowGiving").then((value) => {
            savedShowGiving = value;
        });
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bPortalShowGiving", { value: "1" }, 200);
        cy.getSystemConfig("sTimeZone").then((timeZone) => {
            today = new Intl.DateTimeFormat("en-CA", { timeZone: timeZone || "America/Detroit" }).format(new Date());
        });
    });

    const removeGrants = (status) =>
        inOwnCookieJar(() =>
            givenGrants
                .splice(0)
                .forEach((grantId) => cy.makePrivateAdminAPICall("POST", `/admin/api/person/${MEMBER}/sign-in/grants/${grantId}/remove`, null, status)),
        );

    afterEach(() => removeGrants([200, 404]));

    after(() => {
        cy.restoreSystemConfig("bPortalShowGiving", savedShowGiving);
        [1, 20].forEach((familyId) =>
            cy.makePrivateAdminAPICall("GET", `/api/payments/family/${familyId}/list?fyid=0`, null, 200).then(({ body }) => {
                body.data
                    .filter((row) => [fundA.name, fundB.name, fundC.name].includes(row.Fund))
                    .forEach((row) => createdKeys.push(row.GroupKey));
            }),
        );
        cy.then(() =>
            [...new Set(createdKeys)].forEach((key) =>
                cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]),
            ),
        );
        cy.then(() => [fundA, fundB, fundC].forEach((fund) => cy.makePrivateAdminAPICall("DELETE", `/finance/api/funds/${fund.id}`, null, [200, 404])));
    });

    it("is closed to API keys, and to everyone while Giving is off", () => {
        cy.makePrivateAdminAPICall("GET", API, null, 403);
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bPortalShowGiving", { value: "0" }, 200);
        portalLogin(HOH);
        cy.request({ url: API, failOnStatusCode: false }).its("status").should("eq", 404);
        cy.request("/portal/giving").its("body").should("not.contain", "portal-pledge-add");
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bPortalShowGiving", { value: "1" }, 200);
    });

    it("lets the head of household pledge for the household to several funds, once per fund and year", () => {
        let fyLabel;
        portalLogin(HOH);
        cy.request(API).its("body").should("deep.include", { canPledgeForHousehold: true });
        send("POST", API, pledge({ owner: "household", funds: [line(fundA.id, 50), line(fundB.id, 10)] }), 201).then(({ pledge: card }) => {
            fyLabel = card.fyLabel;
            expect(card).to.include({ owner: "household", schedule: "Monthly", start: today, given: 0, canEdit: true });
            expect(card.lines.map((l) => [l.fundName, l.amountPerGift])).to.deep.equal([
                [fundA.name, 50],
                [fundB.name, 10],
            ]);
            expect(card.lines[0].pledged % 50).to.eq(0);
            expect(card.pledged).to.eq(card.lines[0].pledged + card.lines[1].pledged);
        });
        send("POST", API, pledge({ owner: "household", funds: [line(fundB.id, 20)] }), 409)
            .its("message")
            .then((message) => {
                expect(message).to.eq(`You already have a pledge for ${fundB.name} in the fiscal year ${fyLabel}. Edit that pledge instead.`);
            });
        send("POST", API, pledge({ funds: [line(fundA.id, 5), line(fundA.id, 6)] }), 400).its("message").should("eq", "Choose each fund once.");
    });

    it("keeps other members to their own pledges and shows them read-only to the head of household", () => {
        portalLogin(MEMBER);
        cards().should("have.length", 0);
        send("POST", API, pledge({ owner: "household" }), 403);
        send("POST", API, pledge({ funds: [line(fundA.id, 25)], schedule: "Once" }), 201).then(({ pledge: card }) => {
            expect(card).to.include({ owner: "me", pledged: 25 });

            portalLogin(HOH);
            cards().then((list) => {
                const memberCard = list.find((item) => item.id === card.id);
                expect(memberCard).to.include({ owner: "person", ownerName: "Darren Campbell", canEdit: false });
            });
            send("PUT", `${API}/${card.id}`, pledge({ funds: [line(fundA.id, 1)] }), 403);

            portalLogin(OTHER_FAMILY);
            send("PUT", `${API}/${card.id}`, pledge({ funds: [line(fundA.id, 1)] }), 404);
            send("DELETE", `${API}/${card.id}`, {}, 404);
            cy.request({ url: `${API}/${card.id}/gifts`, failOnStatusCode: false }).its("status").should("eq", 404);
        });
    });

    it("lets a member pledge for the household while an administrator's grant lasts", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            `/admin/api/person/${MEMBER}/sign-in/grants`,
            { capability: "portal.giving.household", scopeId: 1, endsOn: new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10), reason: "Cypress" },
            201,
        ).then(({ body }) => givenGrants.push(body.grantId));
        portalLogin(MEMBER);
        cy.request(API).its("body").should("deep.include", { canPledgeForHousehold: true });
        send("POST", API, pledge({ owner: "household", funds: [line(fundC.id, 15)] }), 201).then(({ pledge: card }) => {
            expect(card).to.include({ owner: "household", canEdit: true });
            send("PUT", `${API}/${card.id}`, pledge({ funds: [line(fundC.id, 20)] }), 200).its("pledge.lines.0.amountPerGift").should("eq", 20);
            removeGrants(200);
            send("PUT", `${API}/${card.id}`, pledge({ funds: [line(fundC.id, 25)] }), 404);
            send("POST", API, pledge({ owner: "household", funds: [line(fundC.id, 5)] }), 403);
        });
    });

    it("counts each gift toward one pledge: a member's toward their own, the family's toward the household's", () => {
        recordPayment({ PersonID: 4 }, 25);
        recordPayment({ FamilyID: 1 }, 30);

        portalLogin(MEMBER);
        cards().then(([own]) => {
            expect(own).to.include({ given: 25, remaining: 0 });
            cy.request(`${API}/${own.id}/gifts`).its("body.gifts").should("deep.equal", [{ fundId: fundA.id, date: today, amount: 25, method: "CASH" }]);
            send("DELETE", `${API}/${own.id}`, {}, 409);
        });

        portalLogin(HOH);
        cards().then((list) => {
            const household = list.find((item) => item.owner === "household");
            expect(household.lines[0]).to.include({ fundId: fundA.id, given: 30 });
            expect(household.remaining).to.eq(household.pledged - 30);
        });
    });

    it("edits a pledge in place and ends it, shrinking the total to the gifts scheduled so far", () => {
        portalLogin(HOH);
        cards().then((list) => {
            const household = list.find((item) => item.owner === "household");
            send("PUT", `${API}/${household.id}`, { funds: [line(fundA.id, 40)], schedule: "Monthly", start: today }, 200).then(({ pledge: edited }) => {
                expect(edited.id).to.eq(household.id);
                expect(edited.lines.map((l) => [l.fundId, l.amountPerGift])).to.deep.equal([[fundA.id, 40]]);
            });
            send("POST", `${API}/${household.id}/end`, { date: today }, 200).then(({ pledge: ended }) => {
                expect(ended).to.include({ end: today, pledged: 40, given: 30, remaining: 10 });
            });
        });
    });

    it("refuses what the form cannot save", () => {
        portalLogin(MEMBER);
        const later = `${Number(today.slice(0, 4)) + 3}${today.slice(4)}`;
        send("POST", API, pledge({ funds: [line(999, 5)] }), 400).its("message").should("eq", "Choose a fund the church offers.");
        send("POST", API, pledge({ start: later }), 400).its("message").should("eq", "The start date must be in this fiscal year or the next.");
        send("POST", API, pledge({ funds: [line(fundA.id, 0)] }), 400);
        send("POST", API, pledge({ schedule: "Other" }), 400);
        send("POST", API, pledge({ start: "2026-02-31" }), 400).its("message").should("eq", "Enter the start date as YYYY-MM-DD.");
        csrf().then(() =>
            cy.request({ method: "POST", url: API, body: pledge(), failOnStatusCode: false }).its("status").should("eq", 403),
        );
    });
});
}
