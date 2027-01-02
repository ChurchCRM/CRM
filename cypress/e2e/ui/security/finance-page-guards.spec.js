/// <reference types="cypress" />

/**
 * Fundraiser pages stay open to a ManageFundraisers user and hidden from the menu of
 * one without it. The denial of /fundraiser/ and /finance/ is the gate rows in
 * cypress/support/gates/fundraiser.js and finance.js.
 */

const ACCESS_DENIED = "/system/access-denied";

// Fundraiser pages gated on isManageFundraisersEnabled().
const READABLE_FUNDRAISER_PAGES = [
    "fundraiser/",
    "fundraiser/editor",
    "fundraiser/1/paddle-numbers",
    "fundraiser/1/donated-items/editor",
    "fundraiser/1/paddle-numbers/editor",
];

describe("ManageFundraisers permission guard on fundraiser pages", () => {
    describe("User WITHOUT ManageFundraisers (judith.matthews: AddRecords+EditRecords, ManageFundraisers=0)", () => {
        beforeEach(() => {
            cy.setupNoFinanceSession();
        });

        it("does not show Fundraiser menu items", () => {
            cy.visit("/people/dashboard");
            cy.contains("a", "Create New Fundraiser").should("not.exist");
            cy.contains("a", "Add Donors to Buyer List").should("not.exist");
            cy.contains("a", "View Buyers").should("not.exist");
        });
    });

    describe("User WITH ManageFundraisers (tony.wade: ManageFundraisers=1, Admin=0)", () => {
        beforeEach(() => {
            cy.setupStandardSession();
        });

        READABLE_FUNDRAISER_PAGES.forEach((page) => {
            it(`allows ${page}`, () => {
                cy.visit(`/${page}`, { failOnStatusCode: false });
                cy.url().should("not.include", ACCESS_DENIED);
            });
        });

        it("shows Fundraiser menu items", () => {
            cy.visit("/people/dashboard");
            cy.contains("a", "Create New Fundraiser").should("exist");
        });
    });
});

/**
 * Tests that the bEnabledFundraiser feature flag gates /fundraiser/ for ALL
 * users — including admins — when set to false.
 *
 * The flag is toggled via the admin config API, then restored in an after()
 * hook so subsequent specs start with the default (enabled) state.
 */
describe("bEnabledFundraiser feature flag — fundraiser module disabled", () => {
    after(() => {
        // Always restore the flag regardless of test outcome so other specs
        // that visit fundraiser pages are not broken.
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bEnabledFundraiser", { value: "1" }, 200);
    });

    it("refuses the Legacy Administrator on /fundraiser/ when disabled", () => {
        cy.setupAdminSession();

        // Disable the feature flag.
        cy.request({
            method: "POST",
            url: "/admin/api/system/config/bEnabledFundraiser",
            body: { value: "0" },
            headers: { "Content-Type": "application/json" },
        });

        cy.visit("/fundraiser/", { failOnStatusCode: false });
        cy.url().should("include", ACCESS_DENIED);
    });

    it("blocks API access to /api/fundraisers when disabled (returns 403)", () => {
        cy.setupAdminSession();

        // Disable the feature flag.
        cy.request({
            method: "POST",
            url: "/admin/api/system/config/bEnabledFundraiser",
            body: { value: "0" },
            headers: { "Content-Type": "application/json" },
        });

        cy.request({
            method: "GET",
            url: "/api/fundraisers",
            failOnStatusCode: false,
        }).its("status").should("eq", 403);
    });

    it("hides Fundraisers button on Finance dashboard when disabled", () => {
        cy.setupAdminSession();

        // Disable the feature flag.
        cy.request({
            method: "POST",
            url: "/admin/api/system/config/bEnabledFundraiser",
            body: { value: "0" },
            headers: { "Content-Type": "application/json" },
        });

        cy.visit("/finance/", { failOnStatusCode: false });
        cy.contains("a", "Fundraisers").should("not.exist");
    });
});

describe("bEnabledFinance feature flag — finance module disabled", () => {
    // The admin session validates against a finance route, so the flag is toggled with the API key.
    const setFinanceModule = (value) =>
        cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/bEnabledFinance", { value }, 200);

    after(() => setFinanceModule("1"));

    it("refuses the Legacy Administrator on finance routes while the module is off", () => {
        cy.setupAdminSession();
        setFinanceModule("0");

        cy.request({ method: "GET", url: "/api/deposits/open-count", failOnStatusCode: false })
            .its("status")
            .should("eq", 403);
    });
});
