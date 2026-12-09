import { absoluteUrl } from "../../../support/urls";

describe("People Cleanup links", () => {
    const tools = {
        "Status Mismatches": "/people/reports/status-mismatches",
        "Duplicate Emails": "/people/email/duplicate",
        "People Without Emails": "/people/email/missing",
    };
    const cases = [
        ["staff-all-but-finance", ["Status Mismatches"]],
        ["email-only-staff", ["Duplicate Emails", "People Without Emails"]],
        ["staff-all-but-admin", Object.keys(tools)],
        ["zero-permission-staff", []],
    ];

    for (const [persona, allowed] of cases) {
        it(`shows the cleanup tools available to ${persona}`, () => {
            cy.setupPersonaSession(persona);
            cy.visit("/people/dashboard");
            // The first-walk Quick tour (#firstWalk) auto-opens on
            // DOMContentLoaded for a persona who has not finished it, and
            // its offcanvas header covers the page-header Reports link:
            // master run 47837706006 timed out clicking that link for
            // email-only-staff because the open tour panel covered it.
            // This suite is about the cleanup links, not the tour, so
            // dismiss the panel when it opened and wait for it to finish
            // hiding before clicking (settle-before-interact).
            cy.get("body").then(($body) => {
                const $panel = $body.find("#firstWalk");
                if ($panel.length && ($panel.hasClass("show") || $panel.hasClass("showing"))) {
                    cy.get("#firstWalk .btn-close").click();
                    cy.get("#firstWalk").should("not.have.class", "show").and("not.have.class", "showing");
                }
            });
            cy.get('.page-header a[href$="/people/reports"]').should("be.visible").click();
            cy.get("#peopleReports").should("be.visible");
            cy.get("#peopleCleanup").should(allowed.length ? "be.visible" : "not.exist");

            for (const [title, path] of Object.entries(tools)) {
                if (!allowed.includes(title)) {
                    cy.get(`a[href$="${path}"]`).should("not.exist");
                }
            }

            for (const title of allowed) {
                cy.contains("#peopleCleanup a", title).should("be.visible").then(($link) => {
                    const url = $link.prop("href");
                    expect(url).to.equal(absoluteUrl(tools[title]));
                    cy.request({ url, followRedirect: false }).then(({ status, body }) => {
                        expect(status).to.equal(200);
                        const page = new DOMParser().parseFromString(body, "text/html");
                        expect(page.querySelector(".page-header h2")?.textContent).to.equal(title);
                    });
                });
            }
        });
    }
});
