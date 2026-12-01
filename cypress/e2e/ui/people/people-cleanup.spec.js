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
            cy.get('.page-header a[href$="/people/reports"]').click();
            cy.get("#peopleReports").should("be.visible");
            cy.get("#peopleCleanup").should(allowed.length ? "be.visible" : "not.exist");

            for (const [title, path] of Object.entries(tools)) {
                if (!allowed.includes(title)) {
                    cy.get(`a[href$="${path}"]`).should("not.exist");
                }
            }

            for (const title of allowed) {
                cy.contains("#peopleCleanup a", title).click();
                cy.location("pathname").should("satisfy", (path) => path.endsWith(tools[title]));
                cy.contains(".page-header h2", title).should("be.visible");
                cy.go("back");
            }
        });
    }
});
