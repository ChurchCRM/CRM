/// <reference types="cypress" />

/**
 * POST /api/geocoder/address runs the outbound provider chain, so it is
 * rate-limited per user (#12768). Who may call it is the geocoder-address-api
 * persona gate row in cypress/support/gates/people.js.
 *
 * The throttle test uses judith.matthews (EditRecords, not admin) so the administrator's lookups in other specs keep
 * their own budget. Its requests carry no body: they are counted, then refused as
 * 400 before any lookup, so the test sends nothing to a provider.
 */
describe("API Private Geocoder — rate limit (#12768)", () => {
    const URL = "/api/geocoder/address";
    const LIMIT = 30;

    it("throttles repeated lookups from one user", () => {
        // Counts the answers until the first 429. A rerun within the window starts
        // already throttled, so the test asks only that the 429 comes within the limit.
        const untilThrottled = (sent) =>
            cy.makePrivateEditRecordsAPICall("POST", URL, null, [400, 429]).then((resp) => {
                if (resp.status === 429) {
                    expect(Number(resp.headers["retry-after"])).to.be.greaterThan(0);
                    return sent;
                }
                expect(sent, "a 429 within the limit").to.be.lessThan(LIMIT);
                return untilThrottled(sent + 1);
            });

        untilThrottled(0).then((allowed) => {
            expect(allowed).to.be.at.most(LIMIT);
        });
        // Still throttled: the window has not ended.
        cy.makePrivateEditRecordsAPICall("POST", URL, null, 429);
    });

    it("still looks up an address for a user with EditRecords", () => {
        // The test seed turns geocoding off (#14031), so "not_found" is the
        // expected answer here; on a stack with live providers picked,
        // "unavailable" is the right answer when the services time out.
        cy.makePrivateAdminAPICall("POST", URL, { address: "350 5th Avenue, New York, NY 10118" }, 200, 40000).then((resp) => {
            expect(resp.body.Status).to.be.oneOf(["found", "unavailable", "not_found"]);
            expect(resp.body.Latitude).to.be.a("number");
            expect(resp.body.Longitude).to.be.a("number");
        });
    });
});
