import {
    clearPlaceEventReferences,
    LAST_PLACE_EVENT_START,
    linkPlaceToEvents,
    linkPlaceToEventType,
    PLACE_PREFIX,
    setPlacesTestEventPermission,
} from "../../../../support/places-fixtures";

const BASE = "/api/locations";

function placeApi(method, path = "", body = null, status = 200) {
    const response = cy.makePrivateAdminAPICall(method, BASE + path, body, status);
    return status === 204 ? response : response.its("body");
}

function createPlace(name, fields = {}) {
    return placeApi("POST", "", { Name: PLACE_PREFIX + name, ...fields }, 201);
}

function clearFixtures() {
    setPlacesTestEventPermission(false);
    clearPlaceEventReferences();
    placeApi("GET").then(({ Locations }) => {
        for (const { Id } of Locations.filter(({ Name }) => Name.startsWith(PLACE_PREFIX))) {
            placeApi("DELETE", `/${Id}`, null, 204);
        }
    });
}

describe("Places API", () => {
    before(clearFixtures);
    afterEach(clearFixtures);

    it("creates, reads, updates, and deletes an unused place", () => {
        createPlace("Office").then((place) => {
            const path = `/${place.Id}`;
            expect(place.Id).to.be.greaterThan(0);
            expect(place).to.include({
                Address: "",
                Phone: null,
                Email: null,
                Timezone: null,
                IsActive: true,
                ShowAddress: true,
                UseCount: 0,
                LastUsedAt: null,
            });
            const fields = {
                Address: "100 Rue de l’Église & Main",
                City: "É".repeat(120),
                Phone: "202-555-0100",
                Email: `${"a".repeat(60)}@example.test`,
                Timezone: "America/Los_Angeles",
                IsActive: false,
                ShowAddress: false,
            };
            placeApi("PUT", path, fields).should("include", fields);
            placeApi("GET", path).should("include", { Id: place.Id, Name: place.Name, ...fields });
            placeApi("PUT", path, { Phone: null, Email: null, Timezone: null })
                .should("include", { Phone: null, Email: null, Timezone: null });
            placeApi("DELETE", path, null, 204);
            placeApi("GET", path, null, 404);
            placeApi("PUT", path, { Name: place.Name }, 404);
            placeApi("DELETE", path, null, 404);
        });
    });

    it("counts all stored references, sorts the list, and refuses to delete an in-use place", () => {
        createPlace("Zulu").then(({ Id }) => {
            createPlace("Bravo");
            createPlace("Alpha");
            linkPlaceToEventType(Id);
            linkPlaceToEvents(Id).then((eventId) => {
                const path = `/${Id}`;
                const usage = { Id, UseCount: 3, LastUsedAt: LAST_PLACE_EVENT_START };
                placeApi("GET").then(({ Locations }) => {
                    const fixtures = Locations.filter(({ Name }) => Name.startsWith(PLACE_PREFIX));
                    expect(fixtures.map(({ Name }) => Name)).to.deep.eq(
                        ["Zulu", "Alpha", "Bravo"].map((name) => PLACE_PREFIX + name),
                    );
                    expect(fixtures[0]).to.include(usage);
                });
                placeApi("DELETE", `${path}?force=1`, null, 409)
                    .its("message").should("eq", "Used by 3 records. Deactivate it instead, or reassign them first.");
                placeApi("GET", path).should("include", { ...usage, IsActive: true });
                placeApi("PUT", path, { IsActive: false, ShowAddress: false }).should("include", usage);
                placeApi("GET", "?active=1").then(({ Locations }) => {
                    expect(Locations.some((place) => place.Id === Id)).to.be.false;
                });
                placeApi("DELETE", path, null, 409);
                cy.makePrivateAdminAPICall("GET", `/api/events/${eventId}/location`, null, 200)
                    .its("body").then((location) => {
                        expect(location).to.include({ LocationId: Id, LocationName: `${PLACE_PREFIX}Zulu` });
                        expect(location).not.to.have.any.keys("IsActive", "ShowAddress");
                    });
            });
        });
    });

    it("rejects invalid place fields", () => {
        for (const fields of [
            { Name: " " },
            { Email: "invalid" },
            { Phone: "1".repeat(46) },
            { Timezone: "Unknown/Timezone" },
            { ShowAddress: "false" },
        ]) {
            placeApi("POST", "", { Name: `${PLACE_PREFIX}Invalid`, ...fields }, 400);
        }
        createPlace("Validate update").then(({ Id }) => {
            const path = `/${Id}`;
            placeApi("PUT", path, { IsActive: false, ShowAddress: "false" }, 400);
            placeApi("GET", path).should("include", { IsActive: true, ShowAddress: true });
        });
    });

    it("requires places.manage even for staff who can add events", () => {
        setPlacesTestEventPermission(true);
        cy.makePrivateNoFinanceAPICall("POST", "/api/events/quick-create", { eventTypeId: 2147483647 }, 400);
        createPlace("Restricted").then(({ Id }) => {
            const path = `${BASE}/${Id}`;
            cy.makePrivateNoFinanceAPICall("GET", BASE, null, 403);
            cy.makePrivateNoFinanceAPICall("GET", path, null, 403);
            cy.makePrivateNoFinanceAPICall("POST", BASE, { Name: `${PLACE_PREFIX}Forbidden` }, 403);
            cy.makePrivateNoFinanceAPICall("PUT", path, { IsActive: false }, 403);
            cy.makePrivateNoFinanceAPICall("DELETE", path, null, 403);
        });
    });
});
