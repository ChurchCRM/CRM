/// <reference types="cypress" />

describe("Admin opens a plugin's settings before saving any: the form shows the plugin.json defaults", () => {
    const ID = "setting-defaults";
    const PLUGIN_URL = `/plugins/api/plugins/${ID}`;
    const card = () => cy.get(`.card[data-plugin-id="${ID}"]`);
    const field = (key) => cy.get(`#${ID}-${key}`);
    const stored = () => cy.request(`/plugins/${ID}/stored`).its("body");

    const openSettings = () => {
        cy.visit("/plugins/management");
        card().find(".btn-expand-plugin").click();
        card().find(".plugin-settings-form").should("be.visible");
    };

    const save = () => {
        card().find(".btn-save-settings").click();
        cy.waitForNotification("Settings saved");
    };

    before(() => {
        cy.setupAdminSession();
        cy.request({ method: "DELETE", url: PLUGIN_URL, failOnStatusCode: false });
        cy.task("pluginFixtures:write", { id: ID, version: "1.0.0", source: ID }).then(([entry]) => {
            cy.request("POST", "/plugins/api/registry/refresh");
            cy.request("POST", "/plugins/api/plugins/install", { downloadUrl: entry.downloadUrl });
        });
        cy.request("POST", `${PLUGIN_URL}/enable`);
    });

    beforeEach(() => {
        cy.setupAdminSession();
        cy.request("POST", `${PLUGIN_URL}/reset`);
    });

    after(() => {
        cy.setupAdminSession();
        cy.request({ method: "DELETE", url: PLUGIN_URL, failOnStatusCode: false });
        cy.task("pluginFixtures:clear");
        cy.request("POST", "/plugins/api/registry/refresh");
    });

    it("shows each declared default and never puts a password default in the page", () => {
        openSettings();

        field("greeting").should("have.value", "Welcome home");
        field("speed").should("have.value", "Medium");
        field("acceptGifts").should("be.checked");
        field("apiKey").should("have.value", "");
        card().find(".plugin-settings-form").invoke("html").should("not.contain", "not-a-real-key");
    });

    it("saving the form unchanged stores the defaults", () => {
        openSettings();
        save();

        stored().should("deep.equal", { greeting: "Welcome home", speed: "Medium", acceptGifts: "1", apiKey: "" });
    });

    it("a saved value replaces the default, including a switch turned off", () => {
        openSettings();
        field("greeting").clear().type("Hello, friends");
        field("speed").select("Low");
        field("acceptGifts").uncheck();
        save();

        openSettings();
        field("greeting").should("have.value", "Hello, friends");
        field("speed").should("have.value", "Low");
        field("acceptGifts").should("not.be.checked");
        stored().should("include", { greeting: "Hello, friends", speed: "Low", acceptGifts: "0" });
    });
});
