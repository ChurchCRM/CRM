import { PORTAL_PAGES, SMOKE_AREAS, WALLED_AREAS } from "./smoke-areas";

// Opens a page and fails on a server error, an uncaught JavaScript error, a missing script or
// stylesheet, or a page that never renders its main landmark.
export const expectRenders = (page, landmark) => {
    const origin = new URL(Cypress.config("baseUrl")).origin;
    const problems = [];

    cy.on("uncaught:exception", (error) => {
        if (!error.message.includes("ResizeObserver loop")) {
            problems.push(`JavaScript error: ${error.message.trim()}`);
        }
        return false;
    });
    cy.intercept({ url: /.*/ }, (request) => {
        const url = new URL(request.url);
        if (url.origin !== origin) {
            return;
        }
        request.on("response", (response) => {
            const missingAsset = ["script", "stylesheet"].includes(request.resourceType) && response.statusCode === 404;
            if (response.statusCode >= 500 || missingAsset) {
                problems.push(`${request.method} ${url.pathname} returned ${response.statusCode}`);
            }
        });
    });

    cy.visit(page);
    cy.location("pathname").should((pathname) => expect(pathname.endsWith(page), `stayed on ${page}, ended on ${pathname}`).to.equal(true));
    cy.get(landmark).should("be.visible");
    cy.then(() => expect(problems, `problems while loading ${page}`).to.deep.equal([]));
};

export function runStaffSmoke(persona) {
    const areas = SMOKE_AREAS.filter((row) => row.personas.includes(persona));
    const walled = WALLED_AREAS.find((page) => !areas.some((row) => row.page === page));

    describe(`Smoke: ${persona}`, () => {
        beforeEach(() => cy.setupPersonaSession(persona));

        areas.forEach(({ area, page }) => {
            it(`opens ${area} (${page})`, () => expectRenders(page, "#main-content"));
        });

        if (walled) {
            it(`is refused ${walled}`, () => {
                cy.visit(walled, { failOnStatusCode: false });
                cy.location("pathname").should("include", "/system/access-denied");
            });
        }
    });
}

export function runPortalSmoke(persona) {
    describe(`Smoke: ${persona}`, () => {
        beforeEach(() => cy.setupPersonaSession(persona));

        PORTAL_PAGES.forEach((page) => {
            it(`opens ${page}`, () => expectRenders(page, "#portal-main"));
        });

        it("is sent to the staff sign-in from a staff page", () => {
            cy.visit("/people/dashboard", { failOnStatusCode: false });
            cy.location("pathname").should("match", /\/session\/begin$/);
        });
    });
}
