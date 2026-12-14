/// <reference types="cypress" />

/**
 * Member Portal (MP2, #9863) — what a member session sees.
 *
 * Seed persona: Lena Black (person 100, family 20), signed in with her email
 * (member sign-in design §6.1). A member session never opens the staff side (A14).
 */
before(() => {
    cy.rememberTestEnv(["admin.api.key"]);
});

const LENA = 100;

const login = () => {
    cy.signInAsMember(LENA);
    cy.visit("/portal/");
};

describe("Member Portal — member landing", () => {
    it("renders disabled action buttons and links with their reason", () => {
        login();
        const reason = `Unavailable for "A&B" <members>`;
        cy.window().its("CRM.buildActionMenu").should("be.a", "function");
        cy.window().then((win) => {
            const menu = win.document.createElement("div");
            menu.innerHTML = win.CRM.buildActionMenu([
                { type: "button", label: "Delete", disabledReason: reason },
                { type: "link", label: "Edit", href: "#edit", disabledReason: reason },
                { type: "link", label: "View", href: "#view" },
            ]);
            const disabledItems = menu.querySelectorAll('.dropdown-item[aria-disabled="true"]');
            expect(disabledItems).to.have.length(2);
            for (const item of disabledItems) {
                expect(item.getAttribute("title")).to.equal(reason);
            }
            expect(menu.querySelector('[href="#view"]').hasAttribute("aria-disabled")).to.be.false;
        });
    });

    it("The web root sends a member session to /portal", () => {
        cy.signInAsMember(LENA);
        cy.visit("/");
        cy.location("pathname", { timeout: 10000 }).should("match", /\/portal\/$/);
    });

    it("The account menu offers Sign out, which returns to the login page", () => {
        login();
        cy.url({ timeout: 10000 }).should("include", "/portal");
        cy.get("#portal-account-toggle").click();
        cy.get("#portal-account-menu").contains('[role="menuitem"]', "Sign out").click();
        cy.location("pathname", { timeout: 10000 }).should("match", /\/session\/?$/);
    });

    it("The retired /external/limited-access URL redirects to /portal", () => {
        login();
        cy.url({ timeout: 10000 }).should("include", "/portal");
        cy.visit("external/limited-access", { failOnStatusCode: false });
        cy.url({ timeout: 10000 }).should("include", "/portal");
        cy.url().should("not.include", "/external/limited-access");
    });

    it("direct staff page visits send a member session to staff sign-in", () => {
        login();
        ["people/dashboard", "admin/people"].forEach((path) => {
            cy.visit(path, { failOnStatusCode: false });
            cy.location("pathname", { timeout: 10000 }).should("match", /\/session\/begin$/);
        });
    });
});

/**
 * The home page's Profile card.
 *
 * The card used to print the sentence "Your name, email, phone numbers and
 * photo." under the member's name — a description of the information rather
 * than the information. It now shows the values themselves, taken from the same
 * `PortalSelfService::getProfile()` the Profile page renders.
 *
 * Seed persona: Lena Black (person 100), family role 2 = Spouse.
 *
 * Her email and mobile number are NOT hard-coded here:
 * member.portal-profile.spec.js edits both and does not put them back, so
 * whichever spec runs second would read stale values. The card is checked
 * against `GET /api/portal/me` — the very record it renders — which is the
 * assertion that matters anyway: the card shows the member's details rather
 * than a sentence about them.
 *
 * Birthday follows the Profile page: it is shown only when
 * `bPortalAllowBirthdayEdit` is on, so the test asserts the *agreement* between
 * the two pages rather than hard-coding one of the states.
 */
describe("Member Portal — the home page's Profile card", () => {
    beforeEach(() => {
        login();
    });

    it("shows the member's name and their real email and mobile number", () => {
        cy.get("#portal-home-profile-card", { timeout: 10000 }).should("contain.text", "Lena");
        cy.request("/api/portal/me").then(({ body }) => {
            const me = body.profile;
            expect(me.email, "the seed gives Lena an email address").to.contain("@");
            expect(me.cellPhone, "the seed gives Lena a mobile number").to.not.be.empty;
            cy.get("#portal-home-profile-card [data-field=email]").should("contain.text", me.email);
            cy.get("#portal-home-profile-card [data-field=cellPhone]").should(
                "contain.text",
                me.cellPhone
            );
            cy.get("#portal-home-profile-card").should(
                "not.contain.text",
                "Your name, email, phone numbers and photo."
            );
        });
    });

    it("shows the home phone and the family role too", () => {
        cy.request("/api/portal/me").then(({ body }) => {
            const me = body.profile;
            cy.get("#portal-home-profile-card [data-field=homePhone]").should(
                "contain.text",
                me.homePhone
            );
        });
        cy.get("#portal-home-profile-card [data-field=familyRole]").should("contain.text", "Spouse");
    });

    it("keeps the 'Update your details' link to the Profile page", () => {
        cy.get("#portal-home-profile-card")
            .contains("Update your details")
            .should("have.attr", "href")
            .and("match", /\/portal\/profile$/);
    });

    it("shows the birthday exactly when the Profile page does", () => {
        cy.get("#portal-home-profile-card").then(($card) => {
            const onHome = $card.find("[data-field=birthday]").length > 0;
            cy.visit("/portal/profile");
            cy.get("#portal-profile-details").then(($details) => {
                const onProfile = $details.find("[data-field=birthday]").length > 0;
                expect(onHome, "birthday on the home card matches the Profile page").to.eq(onProfile);
            });
        });
    });
    // Footer social links — issue #9907.
    // The footer's right-hand side is the church's own social accounts, read
    // from `church.socialLinks` (ChurchMetaData::getChurchSocialLinks()). The
    // ChurchCRM credit link that used to live there is gone for good.
    describe("Footer social links (#9907)", () => {
        const adminKey = () => Cypress.testEnv("admin.api.key");

        const SOCIAL = [
            { config: "sChurchX", id: "x", label: "X", url: "https://x.com/seedchurch" },
            { config: "sChurchYouTube", id: "youtube", label: "YouTube", url: "https://www.youtube.com/@seedchurch" },
            { config: "sChurchFacebook", id: "facebook", label: "Facebook", url: "https://facebook.com/seedchurch" },
            { config: "sChurchInstagram", id: "instagram", label: "Instagram", url: "https://instagram.com/seedchurch" },
        ];

        const setConfig = (name, value) =>
            cy.request({
                method: "POST",
                url: `/admin/api/system/config/${name}`,
                headers: { "content-type": "application/json", "x-api-key": adminKey() },
                body: { value },
                failOnStatusCode: false,
            });

        /** The content-box right edge of the footer row, i.e. inside its padding. */
        const rowContentRight = (row) => {
            const rect = row.getBoundingClientRect();
            return rect.right - parseFloat(window.getComputedStyle(row).paddingRight);
        };

        const setAllSocial = (on) => {
            SOCIAL.forEach((network) => setConfig(network.config, on ? network.url : ""));
        };

        let originalWebsite = null;

        before(() => setAllSocial(true));

        // Leave the install as we found it — no church social links configured.
        after(() => {
            setAllSocial(false);
            if (originalWebsite !== null) {
                setConfig("sChurchWebSite", originalWebsite);
            }
        });

        it("The footer shows one icon link per configured network, opened safely", () => {
            login();
            cy.url({ timeout: 10000 }).should("include", "/portal");

            cy.get(".portal-footer-social a").should("have.length", SOCIAL.length);

            SOCIAL.forEach((network) => {
                cy.get(`.portal-footer-social a[aria-label="${network.label}"]`)
                    .should("have.attr", "href", network.url)
                    .and("have.attr", "target", "_blank")
                    .and("have.attr", "rel", "noopener noreferrer");
            });
        });

        it("The footer links only to web addresses, whatever an administrator typed", () => {
            cy.request({
                url: "/admin/api/system/config/sChurchWebSite",
                headers: { "x-api-key": adminKey() },
            }).then((resp) => {
                originalWebsite = resp.body.value ?? "";
                setConfig("sChurchWebSite", "javascript:alert(document.domain)");
                setConfig("sChurchX", "javascript:alert(document.domain)");
                login();
                cy.url({ timeout: 10000 }).should("include", "/portal");
                cy.get(".portal-footer").should("exist");
                cy.get('.portal-footer a[href^="javascript"]').should("not.exist");
                cy.get(".portal-footer").should("not.contain.text", "Church website");

                setConfig("sChurchWebSite", "https://www.example.org/");
                cy.visit("/portal/");
                cy.get('.portal-footer a.portal-footer-detail[href="https://www.example.org/"]').should("exist");

                setConfig("sChurchX", SOCIAL[0].url);
            });
        });

        it("The social links sit on the right-hand side of the footer row", () => {
            login();
            cy.url({ timeout: 10000 }).should("include", "/portal");

            // The footer row is also the portal container, so its border box is
            // wider than its content box by the container's own side padding.
            // Compare against the CONTENT edge, which is where a right-aligned
            // child actually ends.
            cy.get(".portal-footer-inner").then(($row) => {
                const contentRight = rowContentRight($row[0]);
                cy.get(".portal-footer-social").then(($social) => {
                    const socialRight = $social[0].getBoundingClientRect().right;
                    expect(contentRight - socialRight, "social links are right-aligned").to.be.lessThan(2);
                });
            });
        });

        it("The social links stay right-aligned when the row wraps on a phone", () => {
            cy.viewport(375, 812);
            login();
            cy.url({ timeout: 10000 }).should("include", "/portal");

            cy.get(".portal-footer-inner").then(($row) => {
                const contentRight = rowContentRight($row[0]);
                const churchRect = $row[0].querySelector(".portal-footer-church").getBoundingClientRect();
                cy.get(".portal-footer-social").then(($social) => {
                    const socialRect = $social[0].getBoundingClientRect();
                    expect(contentRight - socialRect.right, "still right-aligned").to.be.lessThan(2);
                    // ...and on a phone the row has wrapped, so the icons sit on
                    // their own line below the church details.
                    expect(socialRect.top, "wrapped below the church details")
                        .to.be.greaterThan(churchRect.top);
                });
            });
        });

        it("With no social links configured the footer shows neither icons nor a ChurchCRM link", () => {
            setAllSocial(false);

            login();
            cy.url({ timeout: 10000 }).should("include", "/portal");

            cy.get(".portal-footer").should("exist");
            cy.get(".portal-footer-social").should("not.exist");
            cy.get(".portal-footer-credit").should("not.exist");
            cy.get('.portal-footer a[href^="https://churchcrm.io"]').should("not.exist");

            // Restore for any test that runs after this one in the same suite.
            setAllSocial(true);
        });
    });
});

/**
 * The nav is feature-gated, one entry at a time (design §5).
 */
describe("Member Portal — the navigation follows the enabled features", () => {
    it("shows Volunteering and its home-page card", () => {
        login();
        cy.url({ timeout: 10000 }).should("include", "/portal");

        cy.get("#portal-nav")
            .find("a[href$='/portal/volunteer/schedule']")
            .should("exist")
            .and("contain", "Volunteering");

        // The home page's volunteering card is real, not a "Coming soon" tile.
        cy.get("#portal-volunteering-card").should("exist");
        cy.get("#portal-volunteering-card .portal-placeholder-badge").should("not.exist");
    });

    it("Home is always there, and is the active entry on /portal", () => {
        login();
        cy.url({ timeout: 10000 }).should("include", "/portal");
        cy.get("#portal-nav .portal-nav-link.is-active").should("contain", "Home");
    });
});
