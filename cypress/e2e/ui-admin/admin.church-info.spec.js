/// <reference types="cypress" />

describe("Admin - Church Information Page", () => {
    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("should display the church information page with all sections", () => {
        cy.visit("admin/system/church-info");

        // Verify page title
        cy.contains("Church Information", { timeout: 5000 }).should("be.visible");

        // Verify all section headings are present (single page, no tabs)
        cy.contains("Church Identity").should("be.visible");
        cy.contains("Contact Information").should("be.visible");
        cy.contains("Location").should("be.visible");
        cy.contains("Display Preview").should("be.visible");
    });

    it("marks all eight identity, contact and location fields required, with country first", () => {
        cy.visit("admin/system/church-info");

        [
            "#sChurchName",
            "#sChurchPhone",
            "#sChurchEmail",
            "#sChurchAddress",
            "#sChurchCountry",
            "#sChurchCity",
            "#sChurchZip",
        ].forEach((selector) => {
            cy.get(selector).should("have.attr", "required");
        });
        // The state field is built once the country dropdown loads.
        cy.get("#sChurchCountry", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");
        cy.get("#sChurchState", { timeout: 10000 }).should("have.attr", "required");

        // Country drives the state list and labels, so it comes before
        // city, state and postal code.
        cy.get("#sChurchCountry").then(($country) => {
            const country = $country[0];
            ["#sChurchCity", "#sChurchStateContainer", "#sChurchZip"].forEach((selector) => {
                const el = Cypress.$(selector)[0];
                expect(
                    country.compareDocumentPosition(el) & Node.DOCUMENT_POSITION_FOLLOWING,
                    `country before ${selector}`,
                ).to.not.eq(0);
            });
        });
    });

    it("follows the country for state and postal code labels, keeping the required asterisk", () => {
        cy.visit("admin/system/church-info");
        cy.get("#sChurchCountry", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");

        cy.tomSelectByValue("#sChurchCountry", "CA");
        cy.get("#sChurchStateLabel").should("contain.text", "Province").and("contain.text", "*");
        cy.get("#sChurchZipLabel").should("contain.text", "Postal Code").and("contain.text", "*");

        cy.tomSelectByValue("#sChurchCountry", "US");
        cy.get("#sChurchStateLabel").should("contain.text", "State").and("contain.text", "*");
        cy.get("#sChurchZipLabel").should("contain.text", "ZIP Code").and("contain.text", "*");
    });

    it("should display all church identity and contact fields", () => {
        cy.visit("admin/system/church-info");

        cy.get("#sChurchName").should("exist");
        cy.get("#sChurchWebSite").should("exist");
        cy.get("#sChurchTaxId").should("exist");
        cy.get("#sChurchPhone").should("exist");
        cy.get("#sChurchEmail").should("exist");
    });

    it("should display all location fields", () => {
        cy.visit("admin/system/church-info");

        cy.get("#sChurchAddress").should("exist");
        cy.get("#sChurchCity").should("exist");
        cy.get("#sChurchStateContainer").should("exist");
        cy.get("#sChurchZip").should("exist");
        cy.get("#sChurchCountry").should("exist");
    });

    it("should update state dropdown when country changes to US", () => {
        cy.visit("admin/system/church-info");

        // Wait for TomSelect to initialize on country dropdown
        cy.get("#sChurchCountry", { timeout: 5000 }).siblings(".ts-wrapper").should("exist");

        // Set country to US
        cy.tomSelectByValue("#sChurchCountry", "US");

        // Wait for state select to be created and TomSelect to initialize
        cy.get("#sChurchState", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");

        // Verify state dropdown is populated with US states
        cy.get("#sChurchState option").should("have.length.greaterThan", 50);
        cy.get("#sChurchState option").contains("Alabama").should("exist");
        cy.get("#sChurchState option").contains("California").should("exist");
    });

    it("should populate provinces when Canada is selected", () => {
        cy.visit("admin/system/church-info");

        cy.get("#sChurchCountry", { timeout: 5000 }).siblings(".ts-wrapper").should("exist");

        cy.tomSelectByValue("#sChurchCountry", "CA");

        cy.get("#sChurchState", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");

        cy.get("#sChurchState option").should("have.length.greaterThan", 1);
        cy.get("#sChurchState option").contains("Alberta").should("exist");
        cy.get("#sChurchState option").contains("Ontario").should("exist");
    });

    it("should show UK constituent countries when United Kingdom is selected", () => {
        cy.visit("admin/system/church-info");

        cy.get("#sChurchCountry", { timeout: 5000 }).siblings(".ts-wrapper").should("exist");

        cy.tomSelectByValue("#sChurchCountry", "GB");

        cy.get("#sChurchState", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");

        cy.get("#sChurchState option").contains("England").should("exist");
        cy.get("#sChurchState option").contains("Scotland").should("exist");
        cy.get("#sChurchState option").contains("Wales").should("exist");
        cy.get("#sChurchState option").contains("Northern Ireland").should("exist");
    });

    it("should show text input for countries without states", () => {
        cy.visit("admin/system/church-info");

        cy.get("#sChurchCountry", { timeout: 5000 }).siblings(".ts-wrapper").should("exist");

        // Select a country that has states first (e.g., US)
        cy.tomSelectByValue("#sChurchCountry", "US");
        cy.get("#sChurchState", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");

        // Clear the country selection
        cy.tomSelectByValue("#sChurchCountry", "");

        // Should fall back to text input
        cy.get("#sChurchStateContainer").find("input[type='text']", { timeout: 5000 }).should("exist");
    });

    it("should have TomSelect initialized for dropdowns", () => {
        cy.visit("admin/system/church-info");

        cy.get("#sChurchCountry", { timeout: 5000 }).siblings(".ts-wrapper").should("exist");
    });

    it("should display the preview section", () => {
        cy.visit("admin/system/church-info");

        cy.contains("Display Preview").should("be.visible");
        cy.contains("This is how your church information will appear on reports and directories").should("be.visible");
    });

    it("should allow saving church information when all required fields are filled", () => {
        cy.visit("admin/system/church-info");

        // Wait for page to fully load — ensure country dropdown is initialized (which populates state)
        cy.get("#sChurchCountry", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");

        // Fill required fields
        cy.get("#sChurchName").clear().type("Test Church");
        cy.get("#sChurchPhone").clear().type("(555) 123-4567");
        cy.get("#sChurchEmail").clear().type("test@example.com");
        cy.get("#sChurchAddress").clear().type("123 Main St");
        cy.get("#sChurchCity").clear().type("Springfield");

        // Country defaults to US on page load — wait for state dropdown to populate
        cy.get("#sChurchState", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");

        // Select state from default US country
        cy.tomSelectByValue("#sChurchState", "IL");

        // Fill ZIP code
        cy.get("#sChurchZip").clear().type("62701");

        // Submit form
        cy.get("#church-info-form").submit();

        // Verify redirect and success
        cy.url({ timeout: 10000 }).should("include", "church-info");
        cy.contains("Church information saved successfully", { timeout: 10000 }).should("be.visible");
    });

    it("should prevent saving when required church name is empty", () => {
        cy.visit("admin/system/church-info");

        cy.get("#sChurchName").clear();
        cy.get("#church-info-form").submit();

        cy.get("#sChurchName").should("have.attr", "required");
    });

    it("names every missing field when a save is blocked", () => {
        cy.visit("admin/system/church-info");

        cy.get("#sChurchName").clear();
        cy.get("#sChurchPhone").clear();
        cy.get("#sChurchAddress").clear();
        cy.get("#church-info-form").submit();

        cy.contains("Please fill in the required fields: Church Name, Phone Number, Street Address.").should(
            "be.visible",
        );
        ["#sChurchName", "#sChurchPhone", "#sChurchAddress"].forEach((selector) => {
            cy.get(selector).should("have.class", "is-invalid");
        });
    });

    it("rejects an invalid email address", () => {
        cy.visit("admin/system/church-info");

        cy.get("#sChurchEmail").clear().type("not-an-email");
        cy.get("#church-info-form").submit();

        cy.contains("Email address is not valid.").should("be.visible");
        cy.get("#sChurchEmail").should("have.class", "is-invalid");
    });

    it("should refuse a save without a valid CSRF token", () => {
        cy.visit("/admin/system/church-info");
        cy.get('#church-info-form input[name="csrf_token"]').invoke("val").should("not.be.empty");

        cy.get("#sChurchName")
            .invoke("val")
            .then((savedName) => {
                const body = {
                    sChurchName: "Cross Site Church",
                    sChurchAddress: "123 Main St",
                    sChurchCity: "Springfield",
                    sChurchState: "IL",
                    sChurchZip: "62701",
                    sChurchCountry: "US",
                    sChurchPhone: "(555) 123-4567",
                    sChurchEmail: "test@example.com",
                    iChurchLatitude: "39.78",
                    iChurchLongitude: "-89.65",
                };

                [body, { ...body, csrf_token: "invalid" }].forEach((forged) => {
                    cy.request({
                        method: "POST",
                        url: "/admin/system/church-info",
                        form: true,
                        body: forged,
                        failOnStatusCode: false,
                    })
                        .its("status")
                        .should("eq", 403);
                });

                cy.getSystemConfig("sChurchName").should("eq", savedName);
            });
    });

    // Map coordinates / GPS-pin regression — issue #8528
    // Auto-geocoding via Nominatim fails for many international addresses
    // and for users who only have GPS coordinates. The form must let admins
    // enter latitude/longitude manually as a fallback (or override).
    describe("Map Coordinates (#8528)", () => {
        // Helper: fill the always-required text fields so submission can succeed
        function fillRequiredFields(suffix = "") {
            cy.get("#sChurchName").clear().type("Coord Test Church" + suffix);
            cy.get("#sChurchPhone").clear().type("(555) 123-4567");
            cy.get("#sChurchEmail").clear().type("coord-test@example.com");
            cy.get("#sChurchAddress").clear().type("123 Main St");
            cy.get("#sChurchCity").clear().type("Springfield");
            cy.get("#sChurchState", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");
            cy.tomSelectByValue("#sChurchState", "IL");
            cy.get("#sChurchZip").clear().type("62701");
        }

        it("should expose latitude and longitude input fields", () => {
            cy.visit("admin/system/church-info");

            cy.get("#iChurchLatitude").should("exist").and("have.attr", "type", "number");
            cy.get("#iChurchLongitude").should("exist").and("have.attr", "type", "number");
            cy.contains("Map Coordinates").should("be.visible");
        });

        it("should accept manually entered GPS coordinates and persist them", () => {
            cy.visit("admin/system/church-info");

            cy.get("#sChurchCountry", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");
            fillRequiredFields(" Manual");

            // The reporter's exact case: GPS coordinates from Davao City, Philippines
            cy.get("#iChurchLatitude").clear().type("7.0933301");
            cy.get("#iChurchLongitude").clear().type("125.5818270");

            cy.get("#church-info-form").submit();

            cy.url({ timeout: 10000 }).should("include", "church-info");
            cy.contains("Church information saved successfully", { timeout: 10000 }).should("be.visible");

            // Coordinates should round-trip back into the form on the redirect
            cy.get("#iChurchLatitude").should("have.value", "7.0933301");
            cy.get("#iChurchLongitude").should("have.value", "125.581827");
        });

        it("should reject latitude outside the valid -90..90 range", () => {
            cy.visit("admin/system/church-info");

            cy.get("#sChurchCountry", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");
            fillRequiredFields(" BadLat");

            // 91 is out of range
            cy.get("#iChurchLatitude").clear().type("91");
            cy.get("#iChurchLongitude").clear().type("0");

            cy.get("#church-info-form").submit();

            cy.contains("Latitude must be a number between -90 and 90", { timeout: 10000 }).should("be.visible");
            // The user's bad input should still be in the field so they can correct it
            cy.get("#iChurchLatitude").should("have.value", "91");
        });

        it("should reject longitude outside the valid -180..180 range", () => {
            cy.visit("admin/system/church-info");

            cy.get("#sChurchCountry", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");
            fillRequiredFields(" BadLng");

            cy.get("#iChurchLatitude").clear().type("0");
            cy.get("#iChurchLongitude").clear().type("181");

            cy.get("#church-info-form").submit();

            cy.contains("Longitude must be a number between -180 and 180", { timeout: 10000 }).should("be.visible");
            cy.get("#iChurchLongitude").should("have.value", "181");
        });

        it("should reject lat without lng (and vice versa)", () => {
            cy.visit("admin/system/church-info");

            cy.get("#sChurchCountry", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");
            fillRequiredFields(" OnlyLat");

            cy.get("#iChurchLatitude").clear().type("40.7128");
            cy.get("#iChurchLongitude").clear();

            cy.get("#church-info-form").submit();

            cy.contains("Both latitude and longitude must be provided together", { timeout: 10000 }).should("be.visible");
        });

        it("should fall back to auto-geocoding when both coordinate fields are blank", () => {
            cy.visit("admin/system/church-info");

            cy.get("#sChurchCountry", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");
            fillRequiredFields(" Auto");

            // Explicitly blank both lat and lng — POST handler should fall back
            // to GeoUtils::getLatLong() with the address. We don't assert on
            // the resulting coordinates (Nominatim is external) — only that
            // the save itself succeeds.
            cy.get("#iChurchLatitude").clear();
            cy.get("#iChurchLongitude").clear();

            cy.get("#church-info-form").submit();

            cy.url({ timeout: 10000 }).should("include", "church-info");
            // Either success (Nominatim found the address) OR a warning that
            // it couldn't auto-locate — both are valid outcomes depending on
            // network and OSM coverage.
            cy.get("body", { timeout: 10000 }).should(($body) => {
                const text = $body.text();
                expect(
                    text.includes("Church information saved successfully") ||
                        text.includes("could not be auto-located"),
                ).to.equal(true);
            });
        });
    });

    // Church social media links — issue #9907.
    // Four optional URL config items (sChurchX / sChurchYouTube /
    // sChurchFacebook / sChurchInstagram) live next to sChurchWebSite and are
    // edited from a "Social Media" card on this page. Empty is allowed;
    // anything else must be an absolute https:// URL.
    describe("Social media links (#9907)", () => {
        const SOCIAL_KEYS = ["sChurchX", "sChurchYouTube", "sChurchFacebook", "sChurchInstagram"];

        const SOCIAL_VALUES = {
            sChurchX: "https://x.com/testchurch",
            sChurchYouTube: "https://www.youtube.com/@testchurch",
            sChurchFacebook: "https://facebook.com/testchurch",
            sChurchInstagram: "https://instagram.com/testchurch",
        };

        // Helper: fill the always-required text fields so submission can succeed
        function fillRequiredFields(suffix = "") {
            cy.get("#sChurchName").clear().type("Social Test Church" + suffix);
            cy.get("#sChurchPhone").clear().type("(555) 123-4567");
            cy.get("#sChurchEmail").clear().type("social-test@example.com");
            cy.get("#sChurchAddress").clear().type("123 Main St");
            cy.get("#sChurchCity").clear().type("Springfield");
            cy.get("#sChurchState", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");
            cy.tomSelectByValue("#sChurchState", "IL");
            cy.get("#sChurchZip").clear().type("62701");
        }

        after(() => {
            // Leave the install as we found it — blank every social link.
            SOCIAL_KEYS.forEach((key) => {
                cy.makePrivateAdminAPICall("POST", `/admin/api/system/config/${key}`, { value: "" });
            });
        });

        it("should render the Social Media card with the four brand inputs", () => {
            cy.visit("admin/system/church-info");

            cy.contains("Social Media").should("be.visible");

            SOCIAL_KEYS.forEach((key) => {
                cy.get(`#${key}`).should("exist").and("have.attr", "type", "url");
            });

            // Brand icons in each input group (Font Awesome Free brands)
            cy.get("#social-icon-x").should("have.class", "fa-x-twitter");
            cy.get("#social-icon-youtube").should("have.class", "fa-youtube");
            cy.get("#social-icon-facebook").should("have.class", "fa-facebook");
            cy.get("#social-icon-instagram").should("have.class", "fa-instagram");
        });

        it("should save the four links, persist them across a reload and show preview icons", () => {
            cy.visit("admin/system/church-info");

            cy.get("#sChurchCountry", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");
            fillRequiredFields(" Save");

            SOCIAL_KEYS.forEach((key) => {
                cy.get(`#${key}`).clear().type(SOCIAL_VALUES[key]);
            });

            cy.get("#church-info-form").submit();

            cy.url({ timeout: 10000 }).should("include", "church-info");
            cy.contains("Church information saved successfully", { timeout: 10000 }).should("be.visible");

            // Values round-trip into the form after the redirect
            SOCIAL_KEYS.forEach((key) => {
                cy.get(`#${key}`).should("have.value", SOCIAL_VALUES[key]);
            });

            // ...and a full reload still shows them (i.e. they were persisted)
            cy.visit("admin/system/church-info");
            SOCIAL_KEYS.forEach((key) => {
                cy.get(`#${key}`).should("have.value", SOCIAL_VALUES[key]);
            });

            // Preview card renders one icon link per set network
            cy.get("#preview-social-line").should("not.have.class", "d-none");
            cy.get("#preview-social-line a").should("have.length", 4);
            cy.get("#preview-social-x")
                .should("have.attr", "href", SOCIAL_VALUES.sChurchX)
                .and("have.attr", "target", "_blank")
                .and("have.attr", "rel", "noopener noreferrer");
            cy.get("#preview-social-youtube").should("have.attr", "href", SOCIAL_VALUES.sChurchYouTube);
            cy.get("#preview-social-facebook").should("have.attr", "href", SOCIAL_VALUES.sChurchFacebook);
            cy.get("#preview-social-instagram").should("have.attr", "href", SOCIAL_VALUES.sChurchInstagram);
        });

        it("should expose the saved links through the admin config API", () => {
            SOCIAL_KEYS.forEach((key) => {
                cy.makePrivateAdminAPICall("GET", `/admin/api/system/config/${key}`).then((resp) => {
                    expect(resp.body.value, key).to.equal(SOCIAL_VALUES[key]);
                });
            });
        });

        it("should reject a plain http:// social URL", () => {
            cy.visit("admin/system/church-info");

            cy.get("#sChurchCountry", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");
            fillRequiredFields(" BadScheme");

            cy.get("#sChurchFacebook").clear().type("http://facebook.com/testchurch");

            cy.get("#church-info-form").submit();

            cy.contains("Facebook must be a full https:// web address", { timeout: 10000 }).should("be.visible");
            // The bad input is echoed back so the admin can correct it
            cy.get("#sChurchFacebook").should("have.value", "http://facebook.com/testchurch");
        });

        it("should reject a junk social value that is not a URL", () => {
            cy.visit("admin/system/church-info");

            cy.get("#sChurchCountry", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");
            fillRequiredFields(" Junk");

            cy.get("#sChurchInstagram").clear().type("not-a-url");

            cy.get("#church-info-form").submit();

            cy.contains("Instagram must be a full https:// web address", { timeout: 10000 }).should("be.visible");
            cy.get("#sChurchInstagram").should("have.value", "not-a-url");
        });

        it("should allow clearing every social link again", () => {
            cy.visit("admin/system/church-info");

            cy.get("#sChurchCountry", { timeout: 10000 }).siblings(".ts-wrapper").should("exist");
            fillRequiredFields(" Clear");

            SOCIAL_KEYS.forEach((key) => {
                cy.get(`#${key}`).clear();
            });

            cy.get("#church-info-form").submit();

            cy.contains("Church information saved successfully", { timeout: 10000 }).should("be.visible");
            cy.get("#preview-social-line").should("have.class", "d-none");
        });
    });

    // Tests for the "Generate Coordinates" button and live map preview added in PR #9375.
    describe("Generate Coordinates button and live map preview", () => {
        it("should display the Generate Coordinates button on the page", () => {
            cy.visit("admin/system/church-info");

            cy.get("#generate-coordinates-btn").should("be.visible");
            cy.contains("Generate Coordinates").should("be.visible");
        });

        it("should not call geocoder when no address fields are filled", () => {
            // Track whether the geocoder endpoint is called (it must not be).
            let geocoderCalled = false;
            cy.intercept("POST", "**/api/geocoder/address", (req) => {
                geocoderCalled = true;
                req.reply({ statusCode: 200, body: { Latitude: 0, Longitude: 0 } });
            });

            cy.visit("admin/system/church-info");

            // Wait for country TomSelect to be ready, then clear it (blank country)
            cy.get("#sChurchCountry", { timeout: 5000 }).siblings(".ts-wrapper").should("exist");
            cy.tomSelectByValue("#sChurchCountry", "");

            // Clear all fields that buildAddressForGeocoding() reads.
            // sChurchState is zeroed out directly via the window because
            // TomSelect's setValue("") does not always dispatch the native
            // 'change' event that the jQuery handler needs to replace the
            // state dropdown with an empty text input.
            cy.get("#sChurchAddress").clear();
            cy.get("#sChurchCity").clear();
            cy.get("#sChurchZip").clear();
            cy.window().then((win) => {
                const stateEl = win.document.getElementById("sChurchState");
                if (stateEl) stateEl.value = "";
            });

            cy.get("#generate-coordinates-btn").click();

            // When all address fields are empty the handler returns early:
            // the geocoder is never called and the button is never disabled.
            // Using toast-visibility assertions for this case is fragile
            // (toast animation timing), so we verify the observable behavior:
            // (a) button stays enabled — it is only disabled during a live request;
            // (b) geocoder endpoint was not contacted.
            cy.get("#generate-coordinates-btn").should("not.be.disabled");
            cy.wrap(null).then(() => {
                expect(geocoderCalled, "geocoder must not be called when address is empty").to.be.false;
            });
        });

        it("should populate lat/lng fields after successful geocoding", () => {
            cy.intercept("POST", "**/api/geocoder/address", {
                statusCode: 200,
                body: { Latitude: 40.7128, Longitude: -74.006 },
            }).as("geocode");

            cy.visit("admin/system/church-info");

            cy.get("#sChurchAddress").clear().type("123 Main St");
            cy.get("#sChurchCity").clear().type("New York");
            cy.get("#sChurchZip").clear().type("10001");

            cy.get("#generate-coordinates-btn").click();
            cy.wait("@geocode");

            cy.get("#iChurchLatitude").should("have.value", "40.7128");
            cy.get("#iChurchLongitude").should("have.value", "-74.006");
        });

        it("should show success notification and reveal map container after geocoding", () => {
            cy.intercept("POST", "**/api/geocoder/address", {
                statusCode: 200,
                body: { Latitude: 51.5074, Longitude: -0.1278 },
            }).as("geocode");

            cy.visit("admin/system/church-info");

            cy.get("#sChurchAddress").clear().type("1 London Bridge");
            cy.get("#sChurchCity").clear().type("London");

            cy.get("#generate-coordinates-btn").click();
            cy.wait("@geocode");

            // Success toast
            cy.contains("Coordinates Updated", { timeout: 5000 }).should("be.visible");

            // Map container should have d-none removed
            cy.get("#church-location-map").should("not.have.class", "d-none");

            // "Add coordinates to see a map" alert should be hidden
            cy.get("#no-coords-alert").should("have.class", "d-none");
        });

        it("should show warning when geocoding returns zero coordinates (address not found)", () => {
            cy.intercept("POST", "**/api/geocoder/address", {
                statusCode: 200,
                body: { Latitude: 0, Longitude: 0 },
            }).as("geocodeNotFound");

            cy.visit("admin/system/church-info");

            cy.get("#sChurchAddress").clear().type("Nonexistent Street XYZ12345");
            cy.get("#sChurchCity").clear().type("Nowhere");

            cy.get("#generate-coordinates-btn").click();
            cy.wait("@geocodeNotFound");

            cy.contains("Could not find coordinates for that address", { timeout: 5000 }).should("be.visible");
        });

        it("should show error notification when geocoding request fails (network/server error)", () => {
            cy.intercept("POST", "**/api/geocoder/address", {
                statusCode: 500,
                body: {},
            }).as("geocodeFail");

            cy.visit("admin/system/church-info");

            cy.get("#sChurchAddress").clear().type("123 Main St");
            cy.get("#sChurchCity").clear().type("Springfield");

            cy.get("#generate-coordinates-btn").click();
            cy.wait("@geocodeFail");

            cy.contains("Geocoding request failed. Please try again.", { timeout: 5000 }).should("be.visible");
        });

        it("should flag coordinates as stale when address is edited after geocoding", () => {
            cy.intercept("POST", "**/api/geocoder/address", {
                statusCode: 200,
                body: { Latitude: 40.7128, Longitude: -74.006 },
            }).as("geocode");

            cy.visit("admin/system/church-info");

            // Geocode a valid address
            cy.get("#sChurchAddress").clear().type("123 Main St");
            cy.get("#sChurchCity").clear().type("New York");

            cy.get("#generate-coordinates-btn").click();
            cy.wait("@geocode");

            // Confirm coordinates were set
            cy.get("#iChurchLatitude").should("have.value", "40.7128");

            // Now edit the city — this should trigger the stale-coordinates warning
            cy.get("#sChurchCity").clear().type("Boston");

            // #generate-coordinates-help should switch to text-warning style
            cy.get("#generate-coordinates-help")
                .should("have.class", "text-warning")
                .and("contain", "Address changed since coordinates were last set");
        });

        describe("422 validation re-render (#14562)", () => {
            let prevName;
            let prevLat;
            let prevLng;

            afterEach(() => {
                if (prevName !== undefined) {
                    cy.restoreSystemConfig("sChurchName", prevName);
                }
                if (prevLat !== undefined) {
                    cy.restoreSystemConfig("iChurchLatitude", prevLat);
                }
                if (prevLng !== undefined) {
                    cy.restoreSystemConfig("iChurchLongitude", prevLng);
                }
            });

            it("keeps blank coordinates empty and preserves setup actions on 422 validation failure (#14562)", () => {
                cy.getSystemConfig("sChurchName").then((v) => {
                    prevName = v;
                });
                cy.getSystemConfig("iChurchLatitude").then((v) => {
                    prevLat = v;
                });
                cy.getSystemConfig("iChurchLongitude").then((v) => {
                    prevLng = v;
                });

                cy.setSystemConfig("sChurchName", "");
                cy.setSystemConfig("iChurchLatitude", "");
                cy.setSystemConfig("iChurchLongitude", "");

                cy.intercept("POST", "**/admin/system/church-info").as("submitChurchInfo");
                cy.visit("admin/system/church-info");
                cy.get("#sChurchState").siblings(".ts-wrapper").should("exist");

                cy.get("#sChurchName").clear().type("Grace Community Church");
                cy.get("#sChurchAddress").clear().type("123 Main St");
                cy.get("#sChurchCity").clear().type("Springfield");
                cy.tomSelectByValue("#sChurchState", "IL");
                cy.get("#sChurchZip").clear().type("62701");
                cy.get("#sChurchPhone").clear().type("555-0100");
                cy.get("#sChurchEmail").clear().type("not-an-email");
                cy.get("#iChurchLatitude").clear();
                cy.get("#iChurchLongitude").clear();

                // Bypass HTML5 client validation so the server 422 re-render path is exercised.
                cy.get("#church-info-form").invoke("attr", "novalidate", "novalidate").submit();
                cy.wait("@submitChurchInfo").its("response.statusCode").should("eq", 422);

                cy.get("#iChurchLatitude").should("have.value", "");
                cy.get("#iChurchLongitude").should("have.value", "");
                cy.get("#church-info-back-to-setup").should("be.visible");
                cy.get("#church-info-setup-note").should("be.visible");
            });
        });
    });
});
