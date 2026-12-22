/// <reference types="cypress" />

import { LEGACY_PAGES, MVC_PAGES } from "../../../support/mvc-pages";

// A subdirectory install serves the app under a path such as /churchcrm. A request that
// skips that path leaves the install, so every same-origin request a page makes stays inside it.
const base = () => new URL(Cypress.config("baseUrl"));
const installPath = () => base().pathname.replace(/\/$/, "");

// The report endpoints answer with a PDF, which cy.visit() rejects.
const HTML_LEGACY_PAGES = LEGACY_PAGES.filter((page) => !page.startsWith("/Reports/"));

describe("Page requests stay inside the install path", () => {
    let seen;

    const watchRequests = () => {
        seen = { outside: [], missingAssets: [], inFlight: 0, lastStarted: Date.now() };
        const checkOutside = installPath() !== "";
        cy.intercept({ url: /.*/ }, (req) => {
            const url = new URL(req.url);
            if (url.origin !== base().origin) {
                return;
            }
            seen.inFlight += 1;
            seen.lastStarted = Date.now();
            if (checkOutside && url.pathname !== installPath() && !url.pathname.startsWith(`${installPath()}/`)) {
                seen.outside.push(`${req.method} ${url.pathname}`);
            }
            req.on("response", (res) => {
                seen.inFlight = Math.max(0, seen.inFlight - 1);
                if (["script", "stylesheet"].includes(req.resourceType) && res.statusCode === 404) {
                    seen.missingAssets.push(url.pathname);
                }
            });
        });
    };

    const waitForQuiet = (quietMs = 300, timeoutMs = 3000) => {
        cy.then(() => {
            const deadline = Date.now() + timeoutMs;
            const check = () => {
                const quiet = seen.inFlight === 0 && Date.now() - seen.lastStarted >= quietMs;
                if (quiet || Date.now() >= deadline) {
                    return;
                }
                return cy.wait(50, { log: false }).then(check);
            };
            return check();
        });
    };

    const expectNoStrayRequests = () => {
        waitForQuiet();
        cy.then(() => {
            if (installPath() !== "") {
                expect(seen.outside, "requests outside the install path").to.deep.equal([]);
            }
            expect(seen.missingAssets, "scripts and styles that returned 404").to.deep.equal([]);
        });
    };

    context("signed in as an administrator", () => {
        beforeEach(() => {
            cy.setupAdminSession();
            watchRequests();
        });

        [...Object.values(MVC_PAGES).flat(), ...HTML_LEGACY_PAGES].forEach((page) => {
            it(`${page} requests only its own install`, () => {
                cy.visit(page, { failOnStatusCode: false });
                cy.get("body").should("exist");
                expectNoStrayRequests();
            });
        });
    });

    context("leaving a report page", () => {
        beforeEach(() => cy.setupAdminSession());

        ["/people/reports/directory", "/people/reports/letters-and-labels"].forEach((page) => {
            it(`${page} Cancel returns to the dashboard of its own install`, () => {
                cy.visit(page);
                cy.contains("a.btn", "Cancel").click();
                cy.location("pathname").should("eq", `${installPath()}/people/dashboard`);
            });
        });
    });

    context("signed out", () => {
        beforeEach(() => {
            cy.clearAllCookies();
            watchRequests();
        });

        it("the sign-in page requests only its own install", () => {
            cy.visit("/session/begin", { failOnStatusCode: false });
            cy.get("body").should("exist");
            expectNoStrayRequests();
        });
    });
});
