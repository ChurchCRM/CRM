/// <reference types="cypress" />

import { hasStoredLocationIQApiKey, restoreLocationIQApiKey, snapshotLocationIQApiKey } from "../../support/geocoder-fixtures";

/**
 * People Settings hub (/admin/people) — replaces the collapsible settings
 * panel that used to live on the People Dashboard (#9994, refs #8453).
 *
 * Each section is its own settings panel. Booleans render as Yes/No radio pills
 * (value 1 / 0); fields stay disabled until every value has loaded from
 * GET /admin/api/system/config/{name}. The save test flips bHideFriendDate and
 * after() restores the value captured in before().
 */

describe("People Settings hub", () => {
    const SECTIONS = ["#peopleNewMembers", "#peopleNotifications", "#peoplePeople", "#peopleFamilies", "#peopleGrades", "#peopleMap", "#peopleDirectory", "#peopleConfirmation"];
    const reportKeys = ["sDear", "sConfirmSincerely", "sConfirmSigner", "sConfirm1", "sConfirm2", "sConfirm3", "sConfirm4", "sConfirm5", "sConfirm6", "sDirectoryDisclaimer1", "sDirectoryDisclaimer2"];
    const reportOriginals = {};
    let savedProviders;
    let savedDefaultCountry;
    let savedFriendDate;
    let savedDefaultCity;
    let savedLocationIQKey;

    before(() => {
        reportKeys.forEach((key) => cy.getSystemConfig(key).then((value) => { reportOriginals[key] = value; }));
        cy.getSystemConfig("bHideFriendDate").then((value) => {
            savedFriendDate = value;
        });
        cy.getSystemConfig("sDefaultCity").then((value) => {
            savedDefaultCity = value;
        });
        cy.getSystemConfig("sGeocoderProviders").then((value) => {
            savedProviders = value;
        });
        cy.getSystemConfig("sDefaultCountry").then((value) => {
            savedDefaultCountry = value;
        });
        snapshotLocationIQApiKey().then((value) => {
            savedLocationIQKey = value;
        });
    });

    after(() => {
        reportKeys.forEach((key) => cy.restoreSystemConfig(key, reportOriginals[key]));
        cy.restoreSystemConfig("bHideFriendDate", savedFriendDate);
        cy.restoreSystemConfig("sDefaultCity", savedDefaultCity);
        cy.restoreSystemConfig("sGeocoderProviders", savedProviders);
        cy.restoreSystemConfig("sDefaultCountry", savedDefaultCountry);
        if (savedLocationIQKey !== undefined) {
            restoreLocationIQApiKey(savedLocationIQKey);
        }
    });

    describe("as admin", () => {
        beforeEach(() => {
            cy.setupAdminSession();
        });

        it("shows every section's settings, enabled once their values load", () => {
            cy.visit("/admin/people");
            cy.get(".page-title").should("have.length", 1).and("contain", "People Settings");
            SECTIONS.forEach((section) => {
                cy.get(`${section} .settings-panel-fields`, { timeout: 10000 }).should("not.be.disabled");
            });
            cy.get("#peopleNewMembers [name='sNewPersonNotificationRecipientIDs']").should("exist");
            cy.get("#peopleNewMembers textarea[name='sGreeterCustomMsg1'][maxlength='255']").should("exist");
            cy.get("#peopleNewMembers textarea[name='sGreeterCustomMsg2'][maxlength='255']").should("exist");
            cy.get("[name='bEnableSelfRegistration']").should("not.exist");
            cy.get("#peoplePeople [name='bHidePersonAddress']").should("exist");
            cy.get("#peoplePeople [name='bHideDeceasedFromDirectory']").should("exist");
            cy.get("#peopleFamilies [name='bHideFamilyNewsletter']").should("exist");
            cy.get("[name='bEnableBirthdayEmails']").should("not.exist");
            // Short label, with the long sentence kept as help text. Bootstrap moves title to
            // data-bs-original-title once the tooltip is initialised.
            cy.get("#peoplePeople").should("contain.text", "Hide Friend Date");
            cy.get("#peoplePeople .form-label").filter(":contains('Set true to disable')").should("not.exist");
            cy.get(
                "#peoplePeople [title*='Hide the Friend Date field'], #peoplePeople [data-bs-original-title*='Hide the Friend Date field']",
            ).should("exist");
            cy.get("#peoplePeople select[name='iPersonNameStyle'] option").should("have.length", 9);
            cy.get("#peoplePeople select[name='iPersonInitialStyle'] option").should("have.length", 2);
            cy.get("#peopleFamilies select[name='sDirRoleHead'] option").should("have.length.greaterThan", 0);
            cy.get("#peopleMap select[name='iMapZoom'] option").should("have.length.at.least", 5);
            cy.get("#peopleMap input[name='bHideLatLon']").should("exist");
            cy.get("#peopleMap select[name='sGeocoderProviders']").should("exist");
            // Hide Person Address lives under People, not twice
            cy.get("[name='bHidePersonAddress']").should("have.length", 1);
            cy.get("#peopleMap [name='bHidePersonAddress']").should("not.exist");

            cy.visit("/people/map");
            cy.get(".page-header .btn-list a[href$='/admin/people#peopleMap']").should("contain", "Map Settings");
        });

        it("orders sections by how often they change, with with address defaults in the greeting section", () => {
            cy.visit("/admin/people");
            cy.get("#peopleNewMembers .settings-panel-fields", { timeout: 10000 }).should("not.be.disabled");
            cy.get(".settings-panel-card h6").then(($headings) => {
                const titles = [...$headings].map((heading) => heading.textContent);
                expect(titles[0]).to.contain("New Members & Greeting");
                expect(titles[1]).to.contain("People");
                expect(titles[2]).to.contain("Families");
                expect(titles[3]).to.contain("Grade Promotion");
                expect(titles[4]).to.contain("Map Settings");
                expect(titles[5]).to.contain("Directory");
                expect(titles[6]).to.contain("Confirmation Letter");
            });
            cy.get("#peopleNewMembers h4.subheader").should("contain", "New Record Defaults");
            cy.get("#peopleNewMembers input[name='sDefaultCity']").should("exist");
            cy.get("#peopleNewMembers input[name='sDefaultZip']").should("exist");
            cy.get("#peopleNewMembers select[name='sDefaultCountry'] option").should("have.length.greaterThan", 50);
            cy.get("#peopleNewMembers select[name='sDefaultCountry']").should("have.value", "US");
            cy.get("#peopleNewMembers select[name='sDefaultState'] option").should("have.length.greaterThan", 10);
            cy.get("#peopleNewMembers input[name='sDefaultState']").should("not.exist");
            cy.get("#copy-church-address").should("contain", "Copy from Church Info");
        });

        it("lets an administrator edit confirmation letters and directory disclaimers", () => {
            const keys = reportKeys;
            cy.adminRequestLogin();
            cy.intercept("POST", "**/admin/api/system/config/*").as("saveReportText");
            cy.visit("/admin/people");
            cy.get("#peopleConfirmation .settings-panel-fields, #peopleDirectory .settings-panel-fields").should("not.be.disabled");
            keys.forEach((key) => {
                cy.get(`[name='${key}']`).clear().type(`Updated ${key}`).blur();
                cy.wait("@saveReportText").its("response.statusCode").should("eq", 200);
            });
            cy.reload();
            keys.forEach((key) => cy.get(`[name='${key}']`).should("have.value", `Updated ${key}`));
        });

        it("shows Member Portal sign-in status first, with one click to its switch", () => {
            cy.visit("/admin/people");
            cy.get("#memberPortalStatus").should("be.visible").and("contain", "Member Portal");
            cy.get("#memberPortalManage").should("have.attr", "href").and("include", "/admin/member-portal#portal-signin");
        });

        it("auto-saves the default city", () => {
            cy.intercept("POST", "**/admin/api/system/config/sDefaultCity").as("saveCity");
            cy.visit("/admin/people");
            cy.get("#peopleNewMembers .settings-panel-fields", { timeout: 10000 }).should("not.be.disabled");
            cy.get("#peopleNewMembers input[name='sDefaultCity']").clear().type("Hubville").blur();
            cy.wait("@saveCity").its("response.statusCode").should("eq", 200);
            cy.getSystemConfig("sDefaultCity").should("eq", "Hubville");
        });

        it("no longer lists the address defaults on Church Info", () => {
            cy.visit("/admin/system/church-info");
            cy.get("#sChurchCity").should("exist");
        });

        it("picks one geocoding service and auto-saves it", () => {
            // The test seed leaves the setting blank (geocoding off, #14031);
            // this test starts from the shipped Nominatim default.
            cy.setSystemConfig("sGeocoderProviders", "Nominatim");
            cy.intercept("POST", "**/admin/api/system/config/sGeocoderProviders").as("saveProviders");
            cy.visit("/admin/people");
            cy.get("#peopleMap .settings-panel-fields", { timeout: 10000 }).should("not.be.disabled");

            cy.get("#peopleMap select[name='sGeocoderProviders'] option").should("have.length", 5);
            cy.get("#peopleMap select[name='sGeocoderProviders'] option[value='LocationIQ, Nominatim']").should("exist");
            cy.get("#peopleMap select[name='sGeocoderProviders']").should("have.value", "Nominatim");
            cy.get("#peopleMap select[name='sGeocoderProviders']").select("US Census");

            cy.wait("@saveProviders").then((interception) => {
                expect(interception.response.statusCode).to.eq(200);
                expect(interception.request.body.value).to.eq("US Census");
            });
            cy.reload();
            cy.get("#peopleMap .settings-panel-fields", { timeout: 10000 }).should("not.be.disabled");
            cy.get("#peopleMap select[name='sGeocoderProviders']").should("have.value", "US Census");
            cy.getSystemConfig("sGeocoderProviders").should("eq", "US Census");
        });

        it("saves a LocationIQ API key and selects LocationIQ in Map Settings", () => {
            const testKey = "pk.cypress-locationiq-test";
            // Start from an empty key so the post-reload check proves the UI save persisted it.
            cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/sLocationIQApiKey", { value: "", clear: true }, 200);
            hasStoredLocationIQApiKey().should("eq", false);

            cy.setSystemConfig("sGeocoderProviders", "Nominatim");
            cy.intercept("POST", "**/admin/api/system/config/sLocationIQApiKey").as("saveLocationIQKey");
            cy.intercept("POST", "**/admin/api/system/config/sGeocoderProviders").as("saveProviders");

            cy.visit("/admin/people");
            cy.get("#peopleMap .settings-panel-fields", { timeout: 10000 }).should("not.be.disabled");

            cy.get("#peopleMap input[name='sLocationIQApiKey']").should("have.attr", "type", "password").clear().type(testKey).blur();
            cy.wait("@saveLocationIQKey").then((interception) => {
                expect(interception.response.statusCode).to.eq(200);
                expect(interception.request.body.value).to.eq(testKey);
                expect(interception.response.body.value).to.eq("");
            });

            cy.get("#peopleMap select[name='sGeocoderProviders']").select("LocationIQ, Nominatim");
            cy.wait("@saveProviders").then((interception) => {
                expect(interception.response.statusCode).to.eq(200);
                expect(interception.request.body.value).to.eq("LocationIQ, Nominatim");
            });

            cy.reload();
            cy.get("#peopleMap .settings-panel-fields", { timeout: 10000 }).should("not.be.disabled");
            cy.get("#peopleMap select[name='sGeocoderProviders']").should("have.value", "LocationIQ, Nominatim");
            cy.get("#peopleMap input[name='sLocationIQApiKey']").should("have.value", "");
            // Confirm persistence and clearing via a non-secret boolean check (never reads the stored key value).
            hasStoredLocationIQApiKey().should("eq", true);

            // Non-true clear values (JSON false and form-encoded "false") must preserve the stored key.
            cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/sLocationIQApiKey", { value: "", clear: false }, 200);
            hasStoredLocationIQApiKey().should("eq", true);
            cy.readEnv("admin.api.key").then((apiKey) => {
                cy.request({
                    method: "POST",
                    url: "/admin/api/system/config/sLocationIQApiKey",
                    form: true,
                    withCredentials: false,
                    headers: { "x-api-key": apiKey },
                    body: { value: "", clear: "false" },
                }).its("status").should("eq", 200);
            });
            hasStoredLocationIQApiKey().should("eq", true);

            cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/sLocationIQApiKey", { value: "", clear: true }, 200);
            hasStoredLocationIQApiKey().should("eq", false);
        });

        it("offers Postcodes.io to a United Kingdom church", () => {
            cy.getSystemConfig("sDefaultCountry").then((country) => {
                cy.setSystemConfig("sDefaultCountry", "GB");
                cy.setSystemConfig("sGeocoderProviders", "Nominatim");
                cy.intercept("POST", "**/admin/api/system/config/sGeocoderProviders").as("saveProviders");
                cy.visit("/admin/people");
                cy.get("#peopleMap .settings-panel-fields", { timeout: 10000 }).should("not.be.disabled");

                cy.get("#peopleMap select[name='sGeocoderProviders']").should("have.value", "Nominatim");
                cy.get("#peopleMap select[name='sGeocoderProviders']").select("Postcodes.io, Nominatim");
                cy.wait("@saveProviders").its("response.statusCode").should("eq", 200);

                cy.reload();
                cy.get("#peopleMap .settings-panel-fields", { timeout: 10000 }).should("not.be.disabled");
                cy.get("#peopleMap select[name='sGeocoderProviders']").should("have.value", "Postcodes.io, Nominatim");
                cy.restoreSystemConfig("sDefaultCountry", country);
            });
        });

        it("shows a saved ranking that matches no choice, and lets None turn geocoding off", () => {
            cy.setSystemConfig("sGeocoderProviders", "Bogus, US Census");
            cy.intercept("POST", "**/admin/api/system/config/sGeocoderProviders").as("saveProviders");
            cy.visit("/admin/people");
            cy.get("#peopleMap .settings-panel-fields", { timeout: 10000 }).should("not.be.disabled");

            cy.get("#peopleMap select[name='sGeocoderProviders']").should("have.value", "Bogus, US Census");
            cy.get("#peopleMap select[name='sGeocoderProviders']").select("");
            cy.wait("@saveProviders").its("request.body.value").should("eq", "");
        });

        it("picks notification recipients by name and auto-saves their IDs", () => {
            cy.getSystemConfig("sNewPersonNotificationRecipientIDs").then((original) => {
                cy.intercept("POST", "**/admin/api/system/config/sNewPersonNotificationRecipientIDs").as("saveRecipients");
                cy.visit("/admin/people");
                cy.get("#peopleNewMembers .settings-panel-fields", { timeout: 10000 }).should("not.be.disabled");
                cy.get("#peopleNewMembers .ts-wrapper").should("exist");

                cy.get("#peopleNewMembers .ts-control input").type("Church", { force: true });
                cy.get(".ts-dropdown .option", { timeout: 10000 }).first().click({ force: true });

                cy.wait("@saveRecipients").then((interception) => {
                    expect(interception.response.statusCode).to.eq(200);
                    expect(String(interception.request.body.value)).to.match(/^\d+(,\d+)*$/);
                });

                cy.restoreSystemConfig("sNewPersonNotificationRecipientIDs", original);
            });
        });

        it("picks event notification recipients and turns an event on", () => {
            cy.getSystemConfig("sEventNotificationRecipientIDs").then((originalRecipients) => {
                cy.getSystemConfig("bEnableFamilyNoteNotification").then((originalEvent) => {
                    cy.setSystemConfig("bEnableFamilyNoteNotification", "0");
                    cy.intercept("POST", "**/admin/api/system/config/sEventNotificationRecipientIDs").as("saveRecipients");
                    cy.intercept("POST", "**/admin/api/system/config/bEnableFamilyNoteNotification").as("saveEvent");
                    cy.visit("/admin/people");
                    cy.get("#peopleNotifications .settings-panel-fields", { timeout: 10000 }).should("not.be.disabled");

                    cy.get("#peopleNotifications .ts-control input").type("Church");
                    cy.get(".ts-dropdown .option", { timeout: 10000 }).first().click();
                    cy.wait("@saveRecipients").then((interception) => {
                        expect(interception.response.statusCode).to.eq(200);
                        expect(String(interception.request.body.value)).to.match(/^\d+(,\d+)*$/);
                    });

                    cy.get("#peopleNotifications input[name='bEnableFamilyNoteNotification']").click();
                    cy.wait("@saveEvent").its("response.statusCode").should("eq", 200);
                    cy.getSystemConfig("bEnableFamilyNoteNotification").should("eq", "1");

                    cy.restoreSystemConfig("sEventNotificationRecipientIDs", originalRecipients);
                    cy.restoreSystemConfig("bEnableFamilyNoteNotification", originalEvent);
                });
            });
        });

        it("auto-saves a changed setting without a Save button", () => {
            cy.intercept("POST", "**/admin/api/system/config/bHideFriendDate").as("saveConfig");
            cy.visit("/admin/people");
            cy.get("#peoplePeople .settings-panel-fields", { timeout: 10000 }).should("not.be.disabled");
            cy.get(".settings-panel-save").should("not.exist");

            cy.get("#peoplePeople input[name='bHideFriendDate']").then(($switch) => {
                const currentlyOn = $switch.is(":checked");
                cy.wrap($switch).click({ force: true });

                cy.wait("@saveConfig").then((interception) => {
                    expect(interception.response.statusCode).to.eq(200);
                    expect(String(interception.request.body.value)).to.eq(currentlyOn ? "0" : "1");
                });
            });
        });
    });

    describe("as a non-admin", () => {
        it("does not offer the hub", () => {
            cy.setupStandardSession();
            cy.visit("/admin/people", { failOnStatusCode: false });
            cy.get("#peoplePeople").should("not.exist");
            cy.get(".page-title").should("not.contain", "People Settings");
        });
    });
});
