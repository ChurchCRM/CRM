/// <reference types="cypress" />

describe("Allergies visibility on check-in, kiosk, and class rosters", () => {
    const allergiesPropId = 6;
    let groupId;
    let eventId;
    let allergicStudentId;
    let safeStudentId;
    let kioskId;

    before(() => {
        cy.setupAdminSession();

        // Verify iAllergiesPropertyId is seeded and points to the Allergies property.
        cy.makePrivateAdminAPICall("GET", "/admin/api/system/config/iAllergiesPropertyId", null, 200).then((res) => {
            expect(String(res.body.value)).to.eq(String(allergiesPropId));
        });

        // Create a Sunday School class, two students, and assign Allergies to one of them.
        const suffix = Date.now();
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/groups",
            { groupName: `Allergy Roster ${suffix}`, groupType: 4 },
            200,
        ).then((groupRes) => {
            groupId = groupRes.body.Id;

            cy.makePrivateAdminAPICall(
                "POST",
                "/api/persons",
                { firstName: "Peanut", lastName: `Kid${suffix}`, FamId: 1, RoleId: 2 },
                200,
            ).then((p1) => {
                allergicStudentId = p1.body.Id;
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
                { firstName: "Safe", lastName: `Kid${suffix}`, FamId: 1, RoleId: 2 },
                200,
            ).then((p2) => {
                safeStudentId = p2.body.Id;
                cy.makePrivateAdminAPICall("POST", `/api/groups/${groupId}/addperson/${safeStudentId}`, { RoleID: 2 }, 200);
            });

            const day = Math.floor(Date.now() / 1000) % 3000;
            const date = new Date(Date.UTC(2095, 0, 1 + day)).toISOString().slice(0, 10);
            cy.makePrivateAdminAPICall(
                "POST",
                "/api/events/quick-create",
                { eventTypeId: 2, groupId, date },
                200,
            ).then((evtRes) => {
                eventId = evtRes.body.eventId;
            });
        });
    });

    after(() => {
        cy.setupAdminSession();
        if (kioskId) {
            cy.request({ method: "DELETE", url: `/kiosk/api/devices/${kioskId}`, failOnStatusCode: false });
        }
        if (eventId) {
            cy.cleanupEvents([eventId]);
        }
        if (groupId) {
            cy.request({ method: "DELETE", url: `/api/groups/${groupId}`, failOnStatusCode: false });
        }
        [allergicStudentId, safeStudentId].forEach((id) => {
            if (id) {
                cy.request({ method: "DELETE", url: `/api/persons/${id}`, failOnStatusCode: false });
            }
        });
    });

    it("protects the Allergies property from deletion", () => {
        cy.setupAdminSession();
        cy.visit("/people/properties/p");
        cy.contains("tr", "Allergies").within(() => {
            cy.contains(".badge", "Required").should("be.visible");
            cy.get(".delete-property-btn").should("not.exist");
        });

        cy.request({
            method: "DELETE",
            url: `/admin/api/properties/definition/${allergiesPropId}`,
            failOnStatusCode: false,
        }).then((res) => {
            expect(res.status).to.eq(409);
        });
    });

    it("shows the allergy flag and answer on the class roster and check-in page", () => {
        cy.setupAdminSession();

        // Class roster
        cy.visit(`/groups/sundayschool/class/${groupId}`);
        cy.get(`tr.ss-member[data-person-id="${allergicStudentId}"] .allergy-badge`)
            .should("be.visible")
            .and("contain.text", "Peanuts & Tree Nuts");
        cy.get(`tr.ss-member[data-person-id="${safeStudentId}"] .allergy-badge`).should("not.exist");

        // Check-in roster & checked-in table
        cy.visit(`/event/checkin/${eventId}`);
        cy.get(`#notCheckedInList .roster-member[data-person-id="${allergicStudentId}"] .allergy-badge`)
            .should("be.visible")
            .and("contain.text", "Peanuts & Tree Nuts");
        cy.get(`#notCheckedInList .roster-member[data-person-id="${safeStudentId}"] .allergy-badge`).should("not.exist");
    });

    it("shows the allergy flag and answer on the kiosk", () => {
        cy.setupAdminSession();
        cy.request({ method: "POST", url: "/kiosk/api/allowRegistration" });
        cy.clearCookies();
        cy.visit("/kiosk/");
        cy.setupAdminSession();
        cy.request({ method: "GET", url: "/kiosk/api/devices" }).then((res) => {
            const devices = res.body.KioskDevices || [];
            kioskId = devices[devices.length - 1]?.Id;
            expect(kioskId).to.be.a("number");
            cy.request({ method: "POST", url: `/kiosk/api/devices/${kioskId}/accept` });
            cy.request({
                method: "POST",
                url: `/kiosk/api/devices/${kioskId}/assignment`,
                body: { assignmentType: 1, eventId },
            });
            cy.visit("/kiosk/");
            cy.get(`#personId-${allergicStudentId} .kiosk-member-allergy .allergy-badge`, { timeout: 15000 })
                .should("be.visible")
                .and("contain.text", "Peanuts & Tree Nuts");
            cy.get(`#personId-${safeStudentId} .kiosk-member-allergy`).should("not.exist");
        });
    });
});
