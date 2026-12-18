/// <reference types="cypress" />

describe("A plugin the approved registry no longer matches is quarantined at load", () => {
    const ID = "deposit-hook-recorder";
    const FAILING = "boot-failure";
    const pluginUrl = (id) => `/plugins/api/plugins/${id}`;

    const approve = (id, version = "1.0.0", source = id) =>
        cy
            .task("pluginFixtures:write", { id, version, source })
            .then(([entry]) => cy.makePrivateAdminAPICall("POST", "/plugins/api/registry/refresh").then(() => entry));
    const install = (entry) => cy.makePrivateAdminAPICall("POST", "/plugins/api/plugins/install", { downloadUrl: entry.downloadUrl });
    const remove = (id) => cy.makePrivateAdminAPICall("DELETE", pluginUrl(id), null, [200, 400]);
    const plugin = (id) =>
        cy.makePrivateAdminAPICall("GET", "/plugins/api/plugins").then((r) => r.body.data.find((p) => p.id === id));
    // The plugin answers with its JSON list only while it is loaded; an unregistered route redirects to the app.
    const pluginAnswers = () =>
        cy.makePrivateAdminAPICall("GET", `/plugins/${ID}/calls`, null, 200).then((r) => Array.isArray(r.body));

    beforeEach(() => {
        remove(ID);
        remove(FAILING);
        approve(ID).then(install);
        cy.makePrivateAdminAPICall("POST", `${pluginUrl(ID)}/enable`);
    });

    after(() => {
        remove(ID);
        remove(FAILING);
        cy.task("pluginFixtures:clear");
        cy.makePrivateAdminAPICall("POST", "/plugins/api/registry/refresh");
    });

    it("keeps loading a plugin the registry still lists", () => {
        pluginAnswers().should("eq", true);
        plugin(ID).then((p) => {
            expect(p.isActive).to.be.true;
            expect(p.quarantined).to.be.false;
            expect(p.verificationSource).to.eq("registry");
        });
    });

    it("stops booting a plugin removed from the registry and shows why", () => {
        pluginAnswers().should("eq", true);
        // The fixture registry holds one plugin, so approving another delists this one.
        approve("delisted-placeholder", "1.0.0", null);

        pluginAnswers().should("eq", false);
        plugin(ID).then((p) => {
            expect(p.isActive).to.be.false;
            expect(p.quarantined).to.be.true;
            expect(p.verificationSource).to.eq("revoked");
            expect(p.quarantineReason).to.contain("no longer on the approved list");
        });
    });

    it("stops booting a plugin whose installed copy no longer matches its registry entry", () => {
        approve(ID, "1.1.0");

        pluginAnswers().should("eq", false);
        plugin(ID).then((p) => {
            expect(p.quarantined).to.be.true;
            expect(p.verificationSource).to.eq("registry-drift");
        });
    });

    it("keeps running a listed plugin while the registry cannot be read", () => {
        cy.writeFile("cypress/fixtures/plugin-registry/registry.json", "not json");
        cy.makePrivateAdminAPICall("POST", "/plugins/api/registry/refresh", null, [200, 400, 500, 502, 503]);

        pluginAnswers().should("eq", true);
        plugin(ID).then((p) => {
            expect(p.isActive).to.be.true;
            expect(p.quarantined).to.be.false;
        });
    });

    it("still quarantines a listed plugin that throws while booting", () => {
        approve(FAILING).then(install);
        cy.makePrivateAdminAPICall("POST", `${pluginUrl(FAILING)}/enable`);
        approve(FAILING, "2.0.0").then(install);

        plugin(FAILING).then((p) => {
            expect(p.quarantined).to.be.true;
            expect(p.verificationSource).to.eq("registry");
            expect(p.quarantineReason).to.contain("failed to load");
        });
    });
});
