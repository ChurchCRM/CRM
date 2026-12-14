/// <reference types="cypress" />

/**
 * The Member Portal calendar feed token is stored as "sha256:" plus its SHA-256. A stored
 * value read from the database opens no feed, and the 7.9.0 upgrade block
 * (src/mysql/upgrade/7.9.0-portal-calendar-token-hash.sql, task
 * db:upgradeBlock) hashes the tokens already stored, so the addresses members
 * use keep working, and clears the plain copies the 7.8.3 cutover left in
 * user_usr. Running the block again leaves stored hashes as they are.
 */
const BLOCK = { script: "7.9.0-portal-calendar-token-hash.sql", block: "portal calendar feed tokens stored as hashes" };
const MEMBER_PERSON_ID = 100;
const SUBSCRIPTION_URL = "/api/portal/calendar/subscription";
const feedPath = (token) => `/api/public/portal-calendar/${token}/calendar.ics`;

const db = (sql, params = []) =>
    cy.dbQuery(sql, params).then((result) => {
        expect(result.error, sql).to.be.null;
        return result.rows;
    });

const storedToken = () =>
    db("SELECT psi_CalendarToken AS token FROM person_signin_psi WHERE psi_per_ID = ?", [MEMBER_PERSON_ID]).its("0.token");

const storedHash = (value) => db("SELECT CONCAT('sha256:', SHA2(?, 256)) AS hash", [value]).its("0.hash");

const feedStatus = (path) => {
    cy.clearCookies();
    return cy.request({ url: path, failOnStatusCode: false }).its("status");
};

/** Sign Lena in and save a selection; yields the feed address the save or a reset hands out. */
const subscribe = () => {
    cy.signInAsMember(MEMBER_PERSON_ID);
    return cy.request("/portal/profile/edit").then((page) => {
        const csrf = page.body.match(/name="csrf_token"\s+value="([a-f0-9]+)"/i)[1];
        const headers = { "content-type": "application/json", "X-CSRF-Token": csrf };
        return cy
            .request({ method: "PUT", url: SUBSCRIPTION_URL, headers, body: { calendars: ["calendar:1"] } })
            .then(({ body }) => body.url ?? cy.request({ method: "POST", url: `${SUBSCRIPTION_URL}/reset`, headers }).its("body.url"));
    });
};

const runBlock = () => cy.task("db:upgradeBlock", BLOCK).its("error").should("be.null");

describe("Portal calendar feed tokens are stored as hashes", () => {
    let memberFeed = [];

    before(() => {
        db("SELECT psi_CalendarToken AS token FROM person_signin_psi WHERE psi_per_ID = ?", [MEMBER_PERSON_ID]).then((rows) => {
            memberFeed = rows;
        });
        cy.makePrivateAdminAPICall("POST", "/admin/api/member-portal/calendars", { visible: [{ type: "calendar", id: 1 }] }, 200);
    });

    after(() => {
        cy.makePrivateAdminAPICall("POST", "/admin/api/member-portal/calendars", { visible: [] }, 200);
        // Later specs subscribe this member and expect the first save to issue the address.
        cy.then(() => memberFeed.forEach(({ token }) => db("UPDATE person_signin_psi SET psi_CalendarToken = ? WHERE psi_per_ID = ?", [token, MEMBER_PERSON_ID])));
    });

    it("keeps only the hash, which does not open the feed", () => {
        subscribe().then((url) => {
            const token = url.match(/portal-calendar\/([0-9a-f]{64})\/calendar\.ics$/)[1];
            storedToken().then((stored) => {
                expect(stored).to.not.eq(token);
                storedHash(token).should("eq", stored);
                feedStatus(feedPath(stored)).should("eq", 404);
            });
            feedStatus(feedPath(token)).should("eq", 200);
        });
    });

    it("upgrades a feed stored before 7.9.0 so its address keeps working, and clears the old user_usr copy", () => {
        const plain = `${Date.now().toString(16)}`.padEnd(64, "a");
        subscribe();
        db("UPDATE person_signin_psi SET psi_CalendarToken = ? WHERE psi_per_ID = ?", [plain, MEMBER_PERSON_ID]);
        db("UPDATE user_usr SET usr_PortalCalendarToken = ? WHERE usr_per_ID = 1", [plain]);

        runBlock();

        storedHash(plain).then((hash) => storedToken().should("eq", hash));
        db("SELECT usr_PortalCalendarToken AS token FROM user_usr WHERE usr_per_ID = 1").its("0.token").should("be.null");
        feedStatus(feedPath(plain)).should("eq", 200);

        runBlock();

        storedHash(plain).then((hash) => storedToken().should("eq", hash));
        feedStatus(feedPath(plain)).should("eq", 200);
    });

    it("leaves a feed saved by this version working when the upgrade block runs again", () => {
        subscribe().then((url) => {
            const token = url.match(/portal-calendar\/([0-9a-f]{64})\/calendar\.ics$/)[1];
            storedToken().then((stored) => {
                runBlock();
                storedToken().should("eq", stored);
            });
            feedStatus(feedPath(token)).should("eq", 200);
        });
    });
});
