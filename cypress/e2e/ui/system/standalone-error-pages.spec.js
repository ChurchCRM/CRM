/// <reference types="cypress" />
import { basePath } from "../../../support/urls";

describe("API Public - Standalone error pages", () => {
    const pages = [
        { url: "/errors/php-error.php", status: 503, title: "PHP Version Not Supported" },
        { url: "/errors/config-error.php", status: 503, title: "Configuration Error" },
        { url: "/errors/not-found.php?path=old-page.php", status: 404, title: "Page Not Found" },
    ];

    pages.forEach(({ url, status, title }) => {
        it(`renders ${title} on the shared Tabler layout with local assets`, () => {
            cy.request({ url, failOnStatusCode: false }).then((response) => {
                expect(response.status).to.equal(status);
                expect(response.body).to.include(`<h1 class="h2 mb-0">${title}</h1>`);
                expect(response.body).to.include('data-theme-mode="auto"');
                expect(response.body).to.include(`href="${basePath()}/skin/v2/error.min.css"`);
                expect(response.body).to.include(`src="${basePath()}/skin/v2/theme.min.js"`);
                expect(response.body).to.include(`href="${basePath()}/"`);
                expect(response.body).to.not.include("cdn.jsdelivr.net");
            });
        });
    });

    [
        { preference: "fr-FR", lang: "fr-FR", dir: "ltr", title: "Page introuvable", guidance: "La page demandée est introuvable." },
        { preference: "ar-EG", lang: "ar-EG", dir: "rtl", title: "الصفحة غير موجودة", guidance: "تعذر العثور على الصفحة المطلوبة." },
        { preference: "zz-ZZ", lang: "en", dir: "ltr", title: "Page Not Found", guidance: "The page you requested could not be found." },
    ].forEach(({ preference, lang, dir, title, guidance }) => {
        it(`renders direct 404 guidance for ${preference}`, () => {
            cy.visit("/errors/not-found.php?path=old-page.php", {
                failOnStatusCode: false,
                headers: { "Accept-Language": preference },
            });
            cy.get("html").should("have.attr", "lang", lang);
            cy.get("html").should("have.attr", "dir", dir);
            cy.contains("h1", title).should("be.visible");
            cy.contains(guidance).should("be.visible");
        });
    });

    it("config error page ignores a message supplied in the URL", () => {
        const crafted = "Call 555-0100 to restore your account";
        cy.request({ url: `/errors/config-error.php?error=${encodeURIComponent(crafted)}`, failOnStatusCode: false }).then((response) => {
            expect(response.status).to.equal(503);
            expect(response.body).to.not.include(crafted);
            expect(response.body).to.include("ChurchCRM could not read its configuration file.");
        });
    });

    it("follows a dark browser theme and fits a phone screen", () => {
        cy.viewport(390, 844);
        cy.visit("/errors/not-found.php?path=old-page.php", {
            failOnStatusCode: false,
            onBeforeLoad(win) {
                cy.stub(win, "matchMedia").callsFake((query) => ({
                    matches: query.includes("dark"),
                    media: query,
                    addEventListener() {},
                    removeEventListener() {},
                }));
            },
        });
        cy.get("html").should("have.attr", "data-bs-theme", "dark");
        cy.contains("h1", "Page Not Found").should("be.visible");
        cy.contains("code", "old-page.php").should("be.visible");
        cy.contains("a.btn", "Return Home").should("be.visible");
        cy.window().then((win) => {
            const doc = win.document;
            const sheet = [...doc.styleSheets].find((s) => s.href?.endsWith("/skin/v2/error.min.css"));
            expect(sheet, "error.min.css").to.exist;
            expect(sheet.cssRules.length).to.be.greaterThan(0);

            const darkSurface = doc.createElement("div");
            darkSurface.style.background = "var(--tblr-gray-900)";
            doc.body.appendChild(darkSurface);
            expect(win.getComputedStyle(doc.documentElement).colorScheme).to.equal("dark");
            expect(win.getComputedStyle(doc.body).backgroundColor).to.equal(win.getComputedStyle(darkSurface).backgroundColor);
            darkSurface.remove();

            expect(doc.documentElement.scrollWidth).to.be.at.most(win.innerWidth);
        });
    });
});
