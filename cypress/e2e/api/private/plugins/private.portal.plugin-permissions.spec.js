/// <reference types="cypress" />

/**
 * Member sign-in, row 3 (#10463): the portal plugin API
 * (docs/member-sign-in-design.md §8.5, §17 "Portal permissions").
 *
 * cypress/fixtures/plugins/portal-example is installed as a community plugin
 * through the fake registry. It declares two capabilities: a roster of each
 * group a person belongs to (from its own rule), and a notice board that only
 * an administrator gives. Grants are given through the admin API; one the API
 * refuses is a support fixture, and the plugin's grants are counted in SQL.
 *
 * The roster rule reads the signed-in person's own group memberships, so the
 * spec owns its member and both groups (#13104): seeded people pick up
 * memberships from other specs in the same shard (the volunteer setup spec
 * leaves seeded person 4 in a ministry pool group), and only a test-owned
 * member lets the spec assert the exact set of roster scopes.
 */

import { addStoredGrant, removeStoredGrant } from "../../../../support/member-sign-in-fixtures";
import { createPersonInEditor } from "../../../../support/person-editor";
import { stripBasePath } from "../../../../support/urls";

const ID = "portal-example";
const PLUGIN_URL = `/plugins/api/plugins/${ID}`;
const SUFFIX = `${Date.now()}`.slice(-6);
const MEMBER = { personId: null, familyId: null, firstName: `Roster${SUFFIX}`, lastName: "PortalPlugin", email: `roster.${SUFFIX}@example.test` };
const MEMBER_GROUP = { id: null, name: `Portal roster member ${SUFFIX}` };
const OTHER_GROUP = { id: null, name: `Portal roster other ${SUFFIX}` };
// A seeded person that other specs also put in groups; added only to the group the member is not in.
const OTHER_PERSON = 4;
const ROSTERS = `/portal/plugins/${ID}/rosters`;
const NOTICES = `/portal/plugins/${ID}/notices`;

const db = (sql, params = []) =>
    cy.dbQuery(sql, params).then((result) => {
        expect(result.error, sql).to.be.null;
        return result.rows;
    });

const LAST_DAY = new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10);

const giveGrant = (capability, scopeId = null) =>
    cy.makePrivateAdminAPICall("POST", `/admin/api/person/${MEMBER.personId}/sign-in/grants`, { capability, scopeId, endsOn: LAST_DAY, reason: "Cypress" }, 201);

const pluginGrantCount = () =>
    db("SELECT COUNT(*) AS n FROM portal_grant_pgr WHERE pgr_Capability LIKE ?", [`plugin.${ID}.%`]).then((rows) => Number(rows[0].n));

const signIn = () => {
    cy.signInAsMember(MEMBER.personId);
    cy.request("/portal/").its("status").should("eq", 200);
};

const status = (url) => cy.request({ url, failOnStatusCode: false, followRedirect: false }).its("status");

const navLinks = () =>
    cy.request("/portal/").then((response) => {
        const doc = new DOMParser().parseFromString(response.body, "text/html");
        return [...doc.querySelectorAll(".portal-nav-link")].map((link) => stripBasePath(link.getAttribute("href")));
    });

const install = () => {
    cy.task("pluginFixtures:write", { id: ID, version: "1.0.0", source: ID }).then(([entry]) => {
        cy.makePrivateAdminAPICall("POST", "/plugins/api/registry/refresh");
        cy.makePrivateAdminAPICall("POST", "/plugins/api/plugins/install", { downloadUrl: entry.downloadUrl });
    });
    cy.makePrivateAdminAPICall("POST", `${PLUGIN_URL}/enable`);
};

const createGroup = (group) =>
    cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName: group.name }, 200).then(({ body }) => {
        group.id = Number(body.Id);
        expect(group.id, group.name).to.be.greaterThan(0);
    });

const groupMemberIds = (group) =>
    cy
        .makePrivateAdminAPICall("GET", `/api/groups/${group.id}/members`, null, 200)
        .then(({ body }) => body.Person2group2roleP2g2rs.map((member) => Number(member.PersonId)));

describe("Member Portal plugin API (portal capabilities, rules, pages and nav)", () => {
    before(() => {
        createPersonInEditor({
            FirstName: MEMBER.firstName,
            LastName: MEMBER.lastName,
            Gender: 1,
            Classification: 1,
            Family: -1,
            FamilyRole: 1,
            Email: MEMBER.email,
        }).then((personId) => {
            MEMBER.personId = personId;
            return cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 200);
        }).then(({ body }) => {
            MEMBER.familyId = Number(body.FamId);
            expect(MEMBER.familyId, "member's new family").to.be.greaterThan(0);
        });
        createGroup(MEMBER_GROUP);
        createGroup(OTHER_GROUP);
        cy.then(() => {
            cy.makePrivateAdminAPICall("POST", `/api/groups/${MEMBER_GROUP.id}/addperson/${MEMBER.personId}`, { RoleID: 1 }, 200);
            cy.makePrivateAdminAPICall("POST", `/api/groups/${OTHER_GROUP.id}/addperson/${OTHER_PERSON}`, { RoleID: 1 }, 200);
        });

        cy.makePrivateAdminAPICall("DELETE", PLUGIN_URL, null, [200, 400]);
        db("DELETE FROM portal_grant_pgr WHERE pgr_Reason = 'Cypress'");
        install();
    });

    afterEach(() => {
        db("DELETE FROM portal_grant_pgr WHERE pgr_Reason = 'Cypress' AND pgr_Capability NOT LIKE ?", [`plugin.${ID}.%`]);
        cy.clearCookies();
    });

    after(() => {
        cy.makePrivateAdminAPICall("DELETE", PLUGIN_URL, null, [200, 400]);
        db("DELETE FROM portal_grant_pgr WHERE pgr_Reason = 'Cypress'");
        cy.task("pluginFixtures:clear");
        cy.makePrivateAdminAPICall("POST", "/plugins/api/registry/refresh");
        [MEMBER_GROUP, OTHER_GROUP].forEach((group) => {
            cy.then(() => group.id && cy.makePrivateAdminAPICall("DELETE", `/api/groups/${group.id}`, null, [200, 404]));
        });
        cy.then(() => MEMBER.familyId && cy.cleanupFamilies([MEMBER.familyId]));
    });

    it("grants its capability by its own rule, on its own pages, API and nav item", () => {
        // The rule's input: the new member is in one group; the other group holds a seeded person only.
        groupMemberIds(MEMBER_GROUP).should("deep.equal", [MEMBER.personId]);
        groupMemberIds(OTHER_GROUP).should("deep.equal", [OTHER_PERSON]);

        signIn();
        navLinks().then((links) => {
            expect(links).to.include(ROSTERS);
            expect(links).to.not.include(NOTICES);
            expect(links.indexOf(ROSTERS)).to.be.lessThan(links.indexOf("/portal/family"));
        });

        cy.request(ROSTERS).then((response) => {
            expect(response.body).to.contain("portal-example-rosters");
            expect(response.body).to.contain(MEMBER_GROUP.name);
            expect(response.body).to.not.contain(OTHER_GROUP.name);
            expect(response.body).to.contain("portal-nav");
        });
        cy.request(`${ROSTERS}/${MEMBER_GROUP.id}`).its("body").should("contain", MEMBER.firstName);
        status(`${ROSTERS}/${OTHER_GROUP.id}`).should("eq", 404);
        status(`${ROSTERS}/987654`).should("eq", 404);
        cy.request(`/api/portal/plugins/${ID}/groups`).its("body.groupIds").should("deep.equal", [MEMBER_GROUP.id]);

        status(NOTICES).should("eq", 403);
        status(`/api/portal/plugins/${ID}/notices`).should("eq", 403);
    });

    it("denies a capability the plugin did not declare, even one given to the person", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            `/admin/api/person/${MEMBER.personId}/sign-in/grants`,
            { capability: `plugin.${ID}.undeclared`, endsOn: LAST_DAY, reason: "Cypress" },
            400,
        );
        addStoredGrant(MEMBER.personId, `plugin.${ID}.undeclared`).then((grantId) => {
            signIn();
            status(`/portal/plugins/${ID}/undeclared`).should("eq", 404);
            removeStoredGrant(grantId);
        });
    });

    it("opens a page and its nav item for a given grant", () => {
        giveGrant(`plugin.${ID}.notices`);
        signIn();
        navLinks().should("include", NOTICES);
        cy.request(NOTICES).its("body").should("contain", "portal-example-notices-text");
        cy.request(`/api/portal/plugins/${ID}/notices`).its("body.notices").should("deep.equal", []);
    });

    it("takes away the capabilities, rules, pages and nav with the plugin, and keeps given grants", () => {
        signIn();
        cy.then(() => cy.makePrivateAdminAPICall("POST", `${PLUGIN_URL}/disable`));

        navLinks().then((links) => {
            expect(links).to.not.include(ROSTERS);
            expect(links).to.not.include(NOTICES);
        });
        status(ROSTERS).should("eq", 404);
        status(NOTICES).should("eq", 404);
        status(`/api/portal/plugins/${ID}/groups`).should("eq", 404);
        pluginGrantCount().should("eq", 1);

        cy.then(() => cy.makePrivateAdminAPICall("POST", `${PLUGIN_URL}/enable`));
        status(NOTICES).should("eq", 200);
        status(ROSTERS).should("eq", 200);
        cy.request(`/api/portal/plugins/${ID}/groups`).its("body.groupIds").should("deep.equal", [MEMBER_GROUP.id]);
    });

    it("deletes the plugin's given grants on uninstall, and no others", () => {
        giveGrant("portal.family.contacts.view", 1);
        cy.makePrivateAdminAPICall("DELETE", PLUGIN_URL, null, 200);

        pluginGrantCount().should("eq", 0);
        db("SELECT COUNT(*) AS n FROM portal_grant_pgr WHERE pgr_Reason = 'Cypress' AND pgr_Capability = ?", [
            "portal.family.contacts.view",
        ]).then((rows) => expect(Number(rows[0].n)).to.eq(1));

        signIn();
        status(NOTICES).should("eq", 404);
    });
});
