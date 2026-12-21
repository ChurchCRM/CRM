/// <reference types="cypress" />

/**
 * First-use milestones (#13202): first_login, data_choice and import_completed
 * are claimed once per new install. A test install must never claim or send one,
 * so every first-use path here runs normally and leaves no milestone record.
 * The once-per-install and property rules are covered by TelemetryMilestoneTest.
 */
describe("First-use milestones on a test install", () => {
    const FINISHED = "bSetupFinished";
    const DAYS = "iSetupDashboardDays";
    const lastName = `MilestoneSpec${Date.now()}`;
    const saved = {};

    const expectNoMilestoneRecord = () => cy.task("telemetry:milestoneRecord").should("eq", null);

    before(() => {
        [FINISHED, DAYS].forEach((key) => cy.getSystemConfig(key).then((value) => (saved[key] = value)));
    });

    after(() => {
        [FINISHED, DAYS].forEach((key) => cy.restoreSystemConfig(key, saved[key]));
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${lastName}`, null, 200).then(({ body }) => {
            cy.cleanupImportedPeople(body.map((hit) => hit.objid));
        });
    });

    it("signs in, imports people and finishes setup without recording a milestone", () => {
        expectNoMilestoneRecord();

        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
        expectNoMilestoneRecord();

        cy.visit("/admin/import/people");
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });
        cy.get("#csvFile").selectFile(
            { contents: Cypress.Buffer.from(`FirstName,LastName\nFirst,${lastName}\n`), fileName: "first-use.csv", mimeType: "text/csv" },
            { force: true },
        );
        cy.get("#csv-import-form").submit();
        cy.get("#mapping-card").should("be.visible");
        cy.get("#execute-import").click();
        cy.get("#summary-imported").should("have.text", "1");
        expectNoMilestoneRecord();

        cy.setSystemConfig(FINISHED, 0);
        cy.setSystemConfig(DAYS, 30);
        cy.makePrivateAdminAPICall("POST", `/admin/api/system/config/${FINISHED}`, { value: "1" }, 200)
            .its("body.value")
            .should("eq", "1");
        expectNoMilestoneRecord();
    });
});
