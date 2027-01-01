/// <reference types="cypress" />

describe("Allergies visibility on check-in, kiosk, and class rosters", () => {
    const allergiesPropId = 6;
    let groupId;
    let eventId;
    let allergicStudentId;
    let safeStudentId;
    let kioskId;
    let originalVisibility;

    before(() => {
        cy.getSystemConfig("sKioskVisibilityTimestamp").then((v) => {
            originalVisibility = v;
        });

        // Verify iAllergiesPropertyId is seeded and points to the Allergies property.
        cy.makePrivateAdminAPICall("GET", "/admin/api/system/config/iAllergiesPropertyId", null, 200).then((res) => {
            expect(String(res.body.value)).to.eq(String(allergiesPropId));
        });

        // Create a Sunday School class, two students, and assign Allergies to one of them.
        const suffix = Date.now();
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/groups/",
            { groupName: `Allergy Roster ${suffix}`, isSundaySchool: true },
            200,
        ).then((groupRes) => {
            groupId = groupRes.body.Id;

            cy.makePrivateAdminAPICall(
                "POST",
                "/api/persons",
                { person: { firstName: "Peanut", lastName: `Kid${suffix}`, familyId: 1, familyRoleId: 2 } },
                201,
            ).then((p1) => {
                allergicStudentId = p1.body.person.id;
                cy.makePrivateAdminAPICall("POST", `/api/groups/${groupId}/addperson/${allergicStudentId}`, { RoleID: 2 }, 200);
                cy.makePrivateAdminAPICall(
                    "POST",
                    `/api/people/properties/person/${allergicStudentId}/${allergiesPropId}`,
                    { value: "Peanuts & Tree Nuts" },
                    200,
                );
            });

            cy.makePrivateAdminAPICall(
                "POST",
                "/api/persons",
                { person: { firstName: "Safe", lastName: `Kid${suffix}`, familyId: 1, familyRoleId: 2 } },
                201,
            ).then((p2) => {
                safeStudentId = p2.body.person.id;
                cy.makePrivateAdminAPICall("POST", `/api/groups/${groupId}/addperson/${safeStudentId}`, { RoleID: 2 }, 200);
            });

            // Create today's event open all day in church timezone so the kiosk loads the roster immediately.
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/events/quick-create",
                { eventTypeId: 2, groupId },
                200,
            ).then((evtRes) => {
                eventId = evtRes.body.eventId;
                cy.makePrivateAdminAPICall("GET", `/api/events/${eventId}`, null, 200).then((event) => {
                    const day = String(event.body.Start).slice(0, 10);
                    cy.makePrivateAdminAPICall(
                        "POST",
                        `/api/events/${eventId}/time`,
                        { startTime: `${day} 00:00:00`, endTime: `${day} 23:59:59` },
                        200,
                    );
                });
            });
        });
    });

    after(() => {
        if (originalVisibility !== undefined) {
            cy.makePrivateAdminAPICall(
                "POST",
                "/admin/api/system/config/sKioskVisibilityTimestamp",
                { value: originalVisibility },
                200,
            );
        }
        if (kioskId) {
            cy.makePrivateAdminAPICall("DELETE", `/kiosk/api/devices/${kioskId}`, null, 200);
        }
        if (eventId) {
            cy.cleanupEvents([eventId]);
        }
        if (groupId) {
            cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, 200);
        }
        cy.cleanupPeople([allergicStudentId, safeStudentId]);
    });

    it("protects the Allergies property from deletion", () => {
        cy.setupAdminSession();
        cy.visit("/people/properties/p");
        cy.get(`a[href$="/admin/properties/${allergiesPropId}/edit"]`)
            .closest("tr")
            .within(() => {
                cy.contains(".badge", "Required").should("be.visible");
                cy.get(".delete-property-btn").should("not.exist");
            });

        cy.makePrivateAdminAPICall(
            "DELETE",
            `/admin/api/properties/definition/${allergiesPropId}`,
            null,
            409,
        );
    });

    it("shows the allergy flag and answer on the class roster and check-in page", () => {
        cy.setupAdminSession();

        // Class roster
        cy.visit(`/groups/sundayschool/class/${groupId}`);
        cy.get(`tr.ss-member[data-person-id="${allergicStudentId}"] .allergy-badge`)
            .should("be.visible")
            .and("contain.text", "Peanuts & Tree Nuts");
        cy.get(`tr.ss-member[data-person-id="${safeStudentId}"] .allergy-badge`).should("not.exist");

        // Check-in roster
        cy.visit(`/event/checkin/${eventId}`);
        cy.get(`#notCheckedInList .roster-member[data-person-id="${allergicStudentId}"] .allergy-badge`, { timeout: 15000 })
            .should("be.visible")
            .and("contain.text", "Peanuts & Tree Nuts");
        cy.get(`#notCheckedInList .roster-member[data-person-id="${safeStudentId}"] .allergy-badge`).should("not.exist");
    });

    it("shows the allergy flag and answer on the kiosk", () => {
        cy.setupAdminSession();
        cy.request({ method: "GET", url: "/kiosk/api/devices" }).then((beforeResponse) => {
            const existingIds = new Set((beforeResponse.body.KioskDevices || []).map((k) => k.Id));
            cy.request({ method: "POST", url: "/kiosk/api/allowRegistration" });
            cy.clearCookies();
            cy.visit("/kiosk/", { failOnStatusCode: false });
            cy.getCookie("kioskCookie").then((cookie) => {
                const kioskCookie = cookie.value;
                const kioskCookiePath = cookie.path;
                cy.clearCookies();
                cy.setupAdminSession({ forceLogin: true });
                cy.request({ method: "GET", url: "/kiosk/api/devices" }).then((afterResponse) => {
                    const device = (afterResponse.body.KioskDevices || []).find((k) => !existingIds.has(k.Id));
                    expect(device, "registered kiosk").to.not.be.undefined;
                    kioskId = device.Id;
                    cy.request({ method: "POST", url: `/kiosk/api/devices/${kioskId}/accept` });
                    cy.request({
                        method: "POST",
                        url: `/kiosk/api/devices/${kioskId}/assignment`,
                        body: { assignmentType: 1, eventId },
                    });
                    cy.clearCookies();
                    cy.setCookie("kioskCookie", kioskCookie, { path: kioskCookiePath });
                    cy.visit("/kiosk/");
                    cy.get(`#personId-${allergicStudentId} .kiosk-member-allergy .allergy-badge`, { timeout: 15000 })
                        .should("be.visible")
                        .and("contain.text", "Peanuts & Tree Nuts");
                    cy.get(`#personId-${safeStudentId} .kiosk-member-allergy`).should("not.exist");
                });
            });
        });
    });
});
