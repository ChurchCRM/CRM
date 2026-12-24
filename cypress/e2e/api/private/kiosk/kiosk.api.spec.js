/// <reference types="cypress" />

/**
 * Kiosk API Tests
 * 
 * Tests for the kiosk management API endpoints at /kiosk/api/
 * These endpoints require ManageGroups role (or Admin) authentication.
 */

describe("Kiosk API - Admin Operations", () => {
    beforeEach(() => {
        cy.setupAdminApiSession();
    });

    describe("GET /kiosk/api/devices", () => {
        it("should return kiosk devices list with correct structure", () => {
            cy.request({
                method: "GET",
                url: "/kiosk/api/devices",
            }).then((response) => {
                expect(response.status).to.equal(200);
                expect(response.body).to.have.property("KioskDevices");
                expect(response.body.KioskDevices).to.be.an("array");
                
                // If there are kiosks, verify structure
                if (response.body.KioskDevices.length > 0) {
                    const kiosk = response.body.KioskDevices[0];
                    expect(kiosk).to.have.property("Id");
                    expect(kiosk).to.have.property("Name");
                    expect(kiosk).to.have.property("Accepted");
                }
            });
        });
    });

    describe("POST /kiosk/api/allowRegistration", () => {
        it("should enable kiosk registration and return visibility window", () => {
            cy.request({
                method: "POST",
                url: "/kiosk/api/allowRegistration",
            }).then((response) => {
                expect(response.status).to.equal(200);
                expect(response.body).to.have.property("visibleUntil");
                expect(response.body.visibleUntil).to.match(/T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/);
                expect(Date.parse(response.body.visibleUntil) - Date.now()).to.be.within(100000, 125000);
                cy.request("/admin/api/system/config/sKioskVisibilityTimestamp").then((stored) => {
                    expect(stored.body.value).to.equal(response.body.visibleUntil);
                });
            });
        });
    });

    describe("POST /kiosk/api/devices/{id}/reload", () => {
        it("should return 404 for non-existent kiosk", () => {
            cy.request({
                method: "POST",
                url: "/kiosk/api/devices/99999/reload",
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.equal(404);
                expect(response.body.success).to.equal(false);
            });
        });

        it("should successfully reload existing kiosk", () => {
            cy.request({
                method: "GET",
                url: "/kiosk/api/devices",
            }).then((response) => {
                if (response.body.KioskDevices && response.body.KioskDevices.length > 0) {
                    const kioskId = response.body.KioskDevices[0].Id;
                    
                    cy.request({
                        method: "POST",
                        url: `/kiosk/api/devices/${kioskId}/reload`,
                    }).then((reloadResponse) => {
                        expect(reloadResponse.status).to.equal(200);
                        expect(reloadResponse.body.success).to.equal(true);
                    });
                } else {
                    cy.log("No kiosks available for testing");
                }
            });
        });
    });

    describe("POST /kiosk/api/devices/{id}/identify", () => {
        it("should return 404 for non-existent kiosk", () => {
            cy.request({
                method: "POST",
                url: "/kiosk/api/devices/99999/identify",
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.equal(404);
                expect(response.body.success).to.equal(false);
            });
        });

        it("should successfully identify existing kiosk", () => {
            cy.request({
                method: "GET",
                url: "/kiosk/api/devices",
            }).then((response) => {
                if (response.body.KioskDevices && response.body.KioskDevices.length > 0) {
                    const kioskId = response.body.KioskDevices[0].Id;
                    
                    cy.request({
                        method: "POST",
                        url: `/kiosk/api/devices/${kioskId}/identify`,
                    }).then((identifyResponse) => {
                        expect(identifyResponse.status).to.equal(200);
                        expect(identifyResponse.body.success).to.equal(true);
                    });
                } else {
                    cy.log("No kiosks available for testing");
                }
            });
        });
    });

    describe("POST /kiosk/api/devices/{id}/accept", () => {
        it("should return 404 for non-existent kiosk", () => {
            cy.request({
                method: "POST",
                url: "/kiosk/api/devices/99999/accept",
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.equal(404);
                expect(response.body.success).to.equal(false);
            });
        });
    });

    describe("POST /kiosk/api/devices/{id}/assignment", () => {
        it("should return 404 for non-existent kiosk", () => {
            cy.request({
                method: "POST",
                url: "/kiosk/api/devices/99999/assignment",
                body: {
                    assignmentType: "1",
                    eventId: "1"
                },
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.equal(404);
                expect(response.body.success).to.equal(false);
            });
        });
    });

    describe("DELETE /kiosk/api/devices/{id}", () => {
        it("should return 404 for non-existent kiosk", () => {
            cy.request({
                method: "DELETE",
                url: "/kiosk/api/devices/99999",
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.equal(404);
                expect(response.body.success).to.equal(false);
            });
        });
    });
});

/**
 * Regression test for: KioskDeviceQuery missing `use` import caused
 * GET /kiosk/api/devices to silently return an empty array even when
 * kiosk devices existed in the database.
 *
 * This test registers a real kiosk device via the device registration flow
 * and then verifies it appears in the admin device list, which would have
 * been empty before the fix.
 */
describe("Kiosk Device Registration and Visibility (Regression)", () => {
    let createdKioskId = null;
    let assignedEventId = null;

    before(() => {
        // Snapshot existing device IDs so we can identify the newly created one
        cy.setupAdminApiSession();
        cy.request({ method: "GET", url: "/kiosk/api/devices" }).then((before) => {
            const existingIds = new Set((before.body.KioskDevices || []).map((k) => k.Id));

            // Open the registration window
            cy.request({ method: "POST", url: "/kiosk/api/allowRegistration" }).then((r) => {
                expect(r.status).to.equal(200);
            });

            // Simulate a new kiosk device connecting: clear admin session cookies
            // so the kiosk app treats this as an unauthenticated device request.
            // With the registration window open and no kioskCookie, index.php
            // creates a new KioskDevice record and sets the cookie.
            cy.clearCookies();
            cy.request({ method: "GET", url: "/kiosk/device/heartbeat", failOnStatusCode: false });

            // Re-establish admin session and identify the newly created device
            cy.setupAdminApiSession({ forceLogin: true });
            cy.request({ method: "GET", url: "/kiosk/api/devices" }).then((after) => {
                const newDevice = (after.body.KioskDevices || []).find((k) => !existingIds.has(k.Id));
                expect(newDevice, "A new kiosk device should have been created during the registration window").to.not.be.undefined;
                createdKioskId = newDevice.Id;
            });
        });
    });

    after(() => {
        if (createdKioskId) {
            cy.setupAdminApiSession({ forceLogin: true });
            cy.request({
                method: "DELETE",
                url: `/kiosk/api/devices/${createdKioskId}`,
                failOnStatusCode: false,
            });
        }
        if (assignedEventId) cy.cleanupEvents([assignedEventId]);
    });

    it("GET /kiosk/api/devices returns the registered kiosk device (not an empty list)", () => {
        expect(createdKioskId, "createdKioskId must be set by before() hook").to.not.be.null;
        cy.setupAdminApiSession();
        cy.request({
            method: "GET",
            url: "/kiosk/api/devices",
        }).then((response) => {
            expect(response.status).to.equal(200);
            expect(response.body).to.have.property("KioskDevices");
            expect(response.body.KioskDevices).to.be.an("array");

            // The specific device created in before() must be present
            const ids = (response.body.KioskDevices || []).map((k) => k.Id);
            expect(ids).to.include(createdKioskId);
        });
    });

    it("refuses an unknown event and accepts the legacy zero unassignment", () => {
        cy.setupAdminApiSession();
        const url = `/kiosk/api/devices/${createdKioskId}/assignment`;
        cy.request({ method: "POST", url, body: { assignmentType: 1, eventId: 2147483647 }, failOnStatusCode: false }).its("status").should("eq", 400);
        cy.makePrivateAdminAPICall("POST", "/api/events", {
            Title: "Assigned kiosk FK13867", Type: 1, Start: "2030-02-03T09:00:00", End: "2030-02-03T10:00:00", PinnedCalendars: [],
        }, 200).then(({ body }) => {
            assignedEventId = body.eventId;
            cy.setupAdminApiSession();
            cy.request({ method: "POST", url, body: { assignmentType: 1, eventId: assignedEventId } }).its("status").should("eq", 200);
            cy.makePrivateAdminAPICall("DELETE", `/api/events/${assignedEventId}`, null, 409);
            cy.setupAdminApiSession();
            cy.request({ method: "POST", url, body: { assignmentType: 1, eventId: 0 } }).its("status").should("eq", 200);
            cy.makePrivateAdminAPICall("DELETE", `/api/events/${assignedEventId}`, null, 200);
            cy.then(() => { assignedEventId = null; });
        });
    });

    it("registered kiosk has the expected properties in the device list", () => {
        expect(createdKioskId, "createdKioskId must be set by before() hook").to.not.be.null;
        cy.setupAdminApiSession();
        cy.request({
            method: "GET",
            url: "/kiosk/api/devices",
        }).then((response) => {
            const kiosk = (response.body.KioskDevices || []).find((k) => k.Id === createdKioskId);
            expect(kiosk).to.not.be.undefined;
            expect(kiosk).to.have.property("Id", createdKioskId);
            expect(kiosk).to.have.property("Name").and.to.be.a("string");
            expect(kiosk).to.have.property("Accepted");
            expect(kiosk).to.have.property("LastHeartbeat");
        });
    });
});

describe("Kiosk Registration Window - Disabled State", () => {
    beforeEach(() => {
        // Explicitly close the registration window so the test doesn't depend
        // on ambient DB state from a previous spec.
        cy.setupAdminApiSession();
        cy.request({
            method: "POST",
            url: "/admin/api/system/config/sKioskVisibilityTimestamp",
            body: { value: "2000-01-01 00:00:00" },
        });
    });

    it("GET /kiosk/ returns 401 + 'Kiosk Registration Disabled' when window is closed and no cookie is set", () => {
        // Clear any existing kiosk/admin cookies so we hit the
        // no-cookie + window-closed path
        cy.clearCookies();
        cy.request({
            method: "GET",
            url: "/kiosk/",
            failOnStatusCode: false,
        }).then((response) => {
            expect(response.status).to.equal(401);
            expect(response.body).to.contain("Kiosk Registration Disabled");
        });
    });

    it("GET /kiosk/ stays a device request when the query string names an admin path", () => {
        cy.clearCookies();
        ["/kiosk/?next=/kiosk/admin", "/kiosk/device/heartbeat?next=/kiosk/api"].forEach((url) => {
            cy.request({ method: "GET", url, failOnStatusCode: false }).then((response) => {
                expect(response.status, url).to.equal(401);
                expect(response.body).to.contain("Kiosk Registration Disabled");
            });
        });
    });

    it("GET /kiosk/api/devices with a query string is still an admin request", () => {
        cy.request({ method: "GET", url: "/kiosk/api/devices?refresh=1" }).then((response) => {
            expect(response.status).to.equal(200);
            expect(response.body).to.have.property("KioskDevices");
        });
    });
});

describe("Kiosk API - Access Control", () => {
    describe("Standard User Access", () => {
        beforeEach(() => {
            // tony.wade (standard session) has usr_ManageGroups=1 and now passes
            // the ManageGroupsRoleAuthMiddleware added in #9476 — use the
            // nofinance session (judith.matthews: ManageGroups=0, Finance=0, Admin=0)
            // to correctly exercise the non-ManageGroups denial path.
            cy.setupNoFinanceApiSession();
        });

        it("should deny GET /kiosk/api/devices for non-ManageGroups user", () => {
            cy.request({
                method: "GET",
                url: "/kiosk/api/devices",
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.be.oneOf([401, 403, 302]);
            });
        });

        it("should deny POST /kiosk/api/allowRegistration for non-ManageGroups user", () => {
            cy.request({
                method: "POST",
                url: "/kiosk/api/allowRegistration",
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.be.oneOf([401, 403, 302]);
            });
        });

        it("should deny POST /kiosk/api/devices/1/reload for non-ManageGroups user", () => {
            cy.request({
                method: "POST",
                url: "/kiosk/api/devices/1/reload",
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.be.oneOf([401, 403, 302, 404]);
            });
        });

        it("should deny DELETE /kiosk/api/devices/1 for non-ManageGroups user", () => {
            cy.request({
                method: "DELETE",
                url: "/kiosk/api/devices/1",
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.be.oneOf([401, 403, 302, 404]);
            });
        });
    });

    describe("Unauthenticated Access", () => {
        it("should deny GET /kiosk/api/devices for unauthenticated users", () => {
            cy.clearCookies();
            cy.request({
                method: "GET",
                url: "/kiosk/api/devices",
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.be.oneOf([401, 302]);
            });
        });

        it("should deny POST /kiosk/api/allowRegistration for unauthenticated users", () => {
            cy.clearCookies();
            cy.request({
                method: "POST",
                url: "/kiosk/api/allowRegistration",
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.be.oneOf([401, 302]);
            });
        });
    });
});


describe("Kiosk API - ManageGroups role access (non-admin)", () => {
    // Verifies that a user with ManageGroups=1 but Admin=0 can access
    // the kiosk API endpoints (issue #9476: Kiosk Manager should not require Admin).
    it("ManageGroups-only user can GET /kiosk/api/devices", () => {
        cy.makePrivateManageGroupsOnlyAPICall("GET", "/kiosk/api/devices", null, 200).then(
            (response) => {
                expect(response.body).to.have.property("KioskDevices");
                expect(response.body.KioskDevices).to.be.an("array");
            },
        );
    });

    it("ManageGroups-only user can POST /kiosk/api/allowRegistration", () => {
        cy.makePrivateManageGroupsOnlyAPICall("POST", "/kiosk/api/allowRegistration", null, 200).then(
            (response) => {
                expect(response.body).to.have.property("visibleUntil");
            },
        );
    });
});

describe("Kiosk Device Endpoint - Acceptance Enforcement", () => {
    let createdKioskId = null;
    const extraKioskIds = [];

    const registerExtraKiosk = () => {
        cy.setupAdminApiSession();
        cy.request({ method: "GET", url: "/kiosk/api/devices" }).then((before) => {
            const existingIds = new Set((before.body.KioskDevices || []).map((k) => k.Id));
            cy.request({ method: "POST", url: "/kiosk/api/allowRegistration" });
            cy.clearCookies();
            cy.request({ url: "/kiosk/", failOnStatusCode: false });
            cy.getCookie("kioskCookie").then((cookie) => {
                cy.clearCookies();
                cy.setupAdminApiSession({ forceLogin: true });
                cy.request({ method: "GET", url: "/kiosk/api/devices" }).then((after) => {
                    (after.body.KioskDevices || []).filter((k) => !existingIds.has(k.Id)).forEach((k) => extraKioskIds.push(k.Id));
                });
                cy.clearCookies();
                cy.setCookie("kioskCookie", cookie.value, { path: cookie.path });
            });
        });
    };

    before(() => {
        // Register a new unaccepted kiosk device via the proper flow
        cy.setupAdminApiSession();

        // Snapshot existing IDs
        cy.request({ method: "GET", url: "/kiosk/api/devices" }).then((before) => {
            const existingIds = new Set((before.body.KioskDevices || []).map((k) => k.Id));

            // Open registration window
            cy.request({ method: "POST", url: "/kiosk/api/allowRegistration" });

            // Register as a new device — the response sets the cookie
            cy.clearCookies();
            cy.request({ url: "/kiosk/", failOnStatusCode: false });

            // Re-login as admin to find the new device
            cy.clearCookies();
            cy.setupAdminApiSession({ forceLogin: true });
            cy.request({ method: "GET", url: "/kiosk/api/devices" }).then((after) => {
                const newDevice = (after.body.KioskDevices || []).find((k) => !existingIds.has(k.Id));
                if (newDevice) {
                    createdKioskId = newDevice.Id;
                }
            });
        });
    });

    after(() => {
        cy.setupAdminApiSession({ forceLogin: true });
        [createdKioskId, ...extraKioskIds].filter(Boolean).forEach((id) => {
            cy.request({ method: "DELETE", url: `/kiosk/api/devices/${id}`, failOnStatusCode: false });
        });
    });

    it("newly registered kiosk should not be accepted", () => {
        expect(createdKioskId, "kiosk was created").to.not.be.null;
        cy.setupAdminApiSession();
        cy.request({ method: "GET", url: "/kiosk/api/devices" }).then((response) => {
            const kiosk = (response.body.KioskDevices || []).find((k) => k.Id === createdKioskId);
            expect(kiosk).to.not.be.undefined;
            expect(kiosk.Accepted).to.equal(false);
        });
    });

    it("unaccepted kiosk device endpoints should deny access", () => {
        // Use the kiosk cookie by requesting the kiosk page first, then
        // verify device endpoints return 401/403 (not 200/500)
        cy.setupAdminApiSession();
        cy.request({ method: "POST", url: "/kiosk/api/allowRegistration" });
        cy.clearCookies();
        cy.request({ url: "/kiosk/", failOnStatusCode: false });

        // Now we have a kioskCookie — try to hit checkin endpoint
        cy.request({
            method: "POST",
            url: "/kiosk/device/checkin",
            body: { PersonId: 1 },
            failOnStatusCode: false,
        }).then((response) => {
            // Should be 403 (not accepted) rather than 200 (allowed) or 500 (crash)
            expect(response.status).to.not.equal(200);
            expect(response.status).to.not.equal(500);
        });
    });

    it("unaccepted kiosk is denied the guardian photo endpoint", () => {
        registerExtraKiosk();

        cy.request({
            method: "GET",
            url: "/kiosk/device/activeClassMember/1/family/2/photo",
            failOnStatusCode: false,
        }).then((response) => {
            expect(response.status).to.equal(403);
        });
    });

    it("request without a kiosk cookie is denied the guardian photo endpoint", () => {
        cy.clearCookies();
        cy.request({
            method: "GET",
            url: "/kiosk/device/activeClassMember/1/family/2/photo",
            failOnStatusCode: false,
        }).then((response) => {
            expect(response.status).to.be.oneOf([401, 403]);
        });
    });
});

// Uses seeded data (cypress/data/seed.sql):
//   group 1 "Angels class" roster includes children 8 (Herminia Hart) and 9 (Jean Hart)
//   Hart family: adults 6 (Constance) and 7 (Marion); minors 8-13
//   person 2 (Mathew Campbell) is an adult in an unrelated family
//   person 10 (Tom Hart) is a child in group 2, not on the Angels class roster
describe("Kiosk Device - Guardian Photo and checkedInBy", () => {
    const CHILD_ID = 8;
    const OTHER_CHILD_ID = 9;
    const GUARDIAN_ID = 6;
    const SECOND_GUARDIAN_ID = 7;
    const MINOR_SIBLING_ID = 13;
    const UNRELATED_ADULT_ID = 2;
    const NON_ROSTER_CHILD_ID = 10;
    const ONE_PIXEL_PNG =
        "data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==";

    let kioskCookie = null;
    let kioskCookiePath = null;
    let kioskId = null;
    let eventId = null;

    const photoUrl = (childId, memberId) =>
        `/kiosk/device/activeClassMember/${childId}/family/${memberId}/photo`;

    const asKiosk = () => {
        cy.clearCookies();
        cy.setCookie("kioskCookie", kioskCookie, { path: kioskCookiePath });
    };

    before(() => {
        cy.setupAdminApiSession();
        cy.request({ method: "GET", url: "/kiosk/api/devices" }).then((before) => {
            const existingIds = new Set((before.body.KioskDevices || []).map((k) => k.Id));

            cy.request({ method: "POST", url: "/kiosk/api/allowRegistration" });
            cy.clearCookies();
            cy.request({ url: "/kiosk/", failOnStatusCode: false });
            cy.getCookie("kioskCookie").then((cookie) => {
                expect(cookie, "kiosk cookie set on registration").to.not.be.null;
                kioskCookie = cookie.value;
                kioskCookiePath = cookie.path;
            });

            cy.clearCookies();
            cy.setupAdminApiSession({ forceLogin: true });
            cy.request({ method: "GET", url: "/kiosk/api/devices" }).then((after) => {
                const device = (after.body.KioskDevices || []).find((k) => !existingIds.has(k.Id));
                expect(device, "registered kiosk").to.not.be.undefined;
                kioskId = device.Id;
            });
        });

        // Far-future date no other spec or run uses, so quick-create makes a fresh event.
        const runDayOffset = Math.floor(Date.now() / 1000) % 3000;
        const date = new Date(Date.UTC(2090, 0, 1 + runDayOffset * 3 + 2)).toISOString().slice(0, 10);
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/events/quick-create",
            { eventTypeId: 2, groupId: 1, date },
            200,
        ).then((response) => {
            eventId = response.body.eventId;
            expect(eventId).to.be.a("number");
        });

        cy.then(() => {
            cy.request({ method: "POST", url: `/kiosk/api/devices/${kioskId}/accept` });
            cy.request({
                method: "POST",
                url: `/kiosk/api/devices/${kioskId}/assignment`,
                body: { assignmentType: "1", eventId },
            });
            cy.makePrivateAdminAPICall(
                "POST",
                `/api/events/${eventId}/checkin-people`,
                { personIds: [CHILD_ID], checkedInById: GUARDIAN_ID },
                200,
            );
            cy.makePrivateAdminAPICall("POST", `/api/person/${GUARDIAN_ID}/photo`, { imgBase64: ONE_PIXEL_PNG }, 200);
        });
    });

    after(() => {
        cy.setupAdminApiSession({ forceLogin: true });
        if (kioskId) {
            cy.request({ method: "DELETE", url: `/kiosk/api/devices/${kioskId}`, failOnStatusCode: false });
        }
        if (eventId) {
            cy.cleanupEvents([eventId]);
        }
        cy.makePrivateAdminAPICall("DELETE", `/api/person/${GUARDIAN_ID}/photo`, null, 200);
    });

    describe("POST /kiosk/device/checkin and /checkout guardian authorization", () => {
        ["checkin", "checkout"].forEach((action) => {
            const field = action === "checkin" ? "CheckedInById" : "CheckedOutById";

            it(`${action} denies a person who is not an adult in the child's family`, () => {
                asKiosk();
                cy.request({
                    method: "POST",
                    url: `/kiosk/device/${action}`,
                    body: { PersonId: CHILD_ID, [field]: UNRELATED_ADULT_ID },
                    failOnStatusCode: false,
                })
                    .its("status")
                    .should("equal", 403);
            });
        });

        it("checkin accepts an adult in the child's family", () => {
            asKiosk();
            cy.request({
                method: "POST",
                url: "/kiosk/device/checkin",
                body: { PersonId: CHILD_ID, CheckedInById: GUARDIAN_ID },
            })
                .its("status")
                .should("equal", 200);
        });
    });

    describe("POST /kiosk/device/checkin, /checkout and /triggerNotification roster enforcement", () => {
        ["checkin", "checkout", "triggerNotification"].forEach((action) => {
            it(`${action} denies a person who is not on the active roster`, () => {
                asKiosk();
                cy.request({
                    method: "POST",
                    url: `/kiosk/device/${action}`,
                    body: { PersonId: NON_ROSTER_CHILD_ID },
                    failOnStatusCode: false,
                }).then((response) => {
                    expect(response.status).to.equal(403);
                    expect(response.body.message).to.equal("Person not in active class roster");
                });
            });
        });

        it("triggerNotification gives an unknown person id the same answer as a non-roster one", () => {
            asKiosk();
            cy.request({
                method: "POST",
                url: "/kiosk/device/triggerNotification",
                body: { PersonId: 999999 },
                failOnStatusCode: false,
            })
                .its("status")
                .should("equal", 403);
        });
    });

    describe("GET /kiosk/device/activeClassMember/{PersonId}/family/{MemberId}/photo", () => {
        it("serves the photo of an adult family member of a roster child", () => {
            asKiosk();
            cy.request({ method: "GET", url: photoUrl(CHILD_ID, GUARDIAN_ID) }).then((response) => {
                expect(response.status).to.equal(200);
                expect(response.headers["content-type"]).to.match(/^image\//);
            });
        });

        it("returns 404 for an adult family member with no uploaded photo", () => {
            asKiosk();
            cy.request({ method: "GET", url: photoUrl(CHILD_ID, SECOND_GUARDIAN_ID), failOnStatusCode: false })
                .its("status")
                .should("equal", 404);
        });

        it("denies a minor family member", () => {
            asKiosk();
            cy.request({ method: "GET", url: photoUrl(CHILD_ID, MINOR_SIBLING_ID), failOnStatusCode: false })
                .its("status")
                .should("equal", 403);
        });

        it("denies the child's own photo", () => {
            asKiosk();
            cy.request({ method: "GET", url: photoUrl(CHILD_ID, CHILD_ID), failOnStatusCode: false })
                .its("status")
                .should("equal", 403);
        });

        it("denies an adult from an unrelated family", () => {
            asKiosk();
            cy.request({ method: "GET", url: photoUrl(CHILD_ID, UNRELATED_ADULT_ID), failOnStatusCode: false })
                .its("status")
                .should("equal", 403);
        });

        it("denies a child who is not on the active roster", () => {
            asKiosk();
            cy.request({ method: "GET", url: photoUrl(NON_ROSTER_CHILD_ID, GUARDIAN_ID), failOnStatusCode: false })
                .its("status")
                .should("equal", 403);
        });

        it("rejects invalid ids", () => {
            asKiosk();
            cy.request({ method: "GET", url: photoUrl(0, GUARDIAN_ID), failOnStatusCode: false })
                .its("status")
                .should("equal", 400);
            cy.request({ method: "GET", url: photoUrl(CHILD_ID, 0), failOnStatusCode: false })
                .its("status")
                .should("equal", 400);
        });
    });

    describe("GET /kiosk/device/activeClassMembers checkedInBy", () => {
        it("reports who checked in a checked-in child and null for others", () => {
            asKiosk();
            cy.request({ method: "GET", url: "/kiosk/device/activeClassMembers" }).then((response) => {
                expect(response.status).to.equal(200);
                const byId = Object.fromEntries(response.body.People.map((p) => [p.Id, p]));

                expect(byId[CHILD_ID].checkedInBy).to.include({
                    Id: GUARDIAN_ID,
                    FirstName: "Constance",
                    LastName: "Hart",
                });
                expect(byId[CHILD_ID].checkedInBy.hasPhoto).to.be.a("boolean");
                expect(byId[OTHER_CHILD_ID].checkedInBy).to.equal(null);
            });
        });

        const reCheckIn = (checkedInById) => {
            const body = checkedInById ? { personIds: [CHILD_ID], checkedInById } : { personIds: [CHILD_ID] };
            cy.makePrivateAdminAPICall("POST", `/api/events/${eventId}/checkin-people`, body, 200);
        };

        const childCheckedInBy = () => {
            asKiosk();
            return cy
                .request({ method: "GET", url: "/kiosk/device/activeClassMembers" })
                .then((response) => response.body.People.find((p) => p.Id === CHILD_ID).checkedInBy);
        };

        it("clears the previous checker when a later check-in names no guardian", () => {
            reCheckIn(null);
            childCheckedInBy().should("equal", null);
            reCheckIn(GUARDIAN_ID);
        });

        it("hides a checker who is not an adult in the child's family", () => {
            reCheckIn(UNRELATED_ADULT_ID);
            childCheckedInBy().should("equal", null);
            reCheckIn(GUARDIAN_ID);
        });

        it("clears checkedInBy after checkout", () => {
            cy.makePrivateAdminAPICall("POST", `/api/events/${eventId}/checkout`, { personId: CHILD_ID }, 200);
            asKiosk();
            cy.request({ method: "GET", url: "/kiosk/device/activeClassMembers" }).then((response) => {
                const child = response.body.People.find((p) => p.Id === CHILD_ID);
                expect(child.checkedInBy).to.equal(null);
            });
        });
    });
});

describe("Kiosk Device Registration - cookie handling and pending cap", () => {
    const MAX_PENDING = 20;
    let existingKioskIds = null;
    let originalVisibility;

    const admin = (method, url, body) => cy.makePrivateAdminAPICall(method, url, body, 200);
    const kioskDevices = () => admin("GET", "/kiosk/api/devices").then((response) => response.body.KioskDevices || []);
    const pendingKioskIds = () => kioskDevices().then((devices) => devices.filter((k) => k.Accepted === false).map((k) => k.Id));
    const registerAsNewDevice = () => {
        cy.clearCookies();
        return cy.request({ method: "GET", url: "/kiosk/device/heartbeat", failOnStatusCode: false });
    };

    before(() => {
        cy.getSystemConfig("sKioskVisibilityTimestamp").then((value) => {
            originalVisibility = value;
        });
        kioskDevices().then((devices) => {
            existingKioskIds = devices.map((k) => k.Id);
        });
    });

    after(() => {
        cy.restoreSystemConfig("sKioskVisibilityTimestamp", originalVisibility);
        if (existingKioskIds !== null) {
            kioskDevices().then((devices) => {
                devices
                    .filter((k) => !existingKioskIds.includes(k.Id))
                    .forEach((k) => admin("DELETE", `/kiosk/api/devices/${k.Id}`));
            });
        }
    });

    it("answers a non-string kiosk cookie with the registration page instead of a 500", () => {
        cy.setSystemConfig("sKioskVisibilityTimestamp", "2000-01-01 00:00:00");
        cy.clearCookies();
        cy.request({
            method: "GET",
            url: "/kiosk/",
            headers: { Cookie: "kioskCookie[]=x" },
            failOnStatusCode: false,
        })
            .its("status")
            .should("equal", 401);
    });

    it("does not mark the kiosk cookie secure over plain HTTP, even with a spoofed X-Forwarded-Proto", () => {
        admin("POST", "/kiosk/api/allowRegistration");
        cy.clearCookies();
        cy.request({
            method: "GET",
            url: "/kiosk/device/heartbeat",
            headers: { "X-Forwarded-Proto": "https" },
            failOnStatusCode: false,
        }).then((response) => {
            const kioskCookie = [].concat(response.headers["set-cookie"] || []).find((header) => header.startsWith("kioskCookie="));
            expect(kioskCookie, "kiosk cookie issued").to.be.a("string");
            expect(kioskCookie).to.not.match(/;\s*secure/i);
        });
    });

    it(`stops creating pending kiosks once ${MAX_PENDING} are waiting for acceptance`, () => {
        admin("POST", "/kiosk/api/allowRegistration");
        pendingKioskIds().then((before) => {
            Cypress._.times(Math.max(0, MAX_PENDING - before.length), () => {
                registerAsNewDevice().its("status").should("equal", 200);
            });
            pendingKioskIds().then((filled) => {
                expect(filled.length).to.be.at.least(MAX_PENDING);

                registerAsNewDevice().its("status").should("equal", 401);
                pendingKioskIds().its("length").should("equal", filled.length);
            });
        });
    });
});
