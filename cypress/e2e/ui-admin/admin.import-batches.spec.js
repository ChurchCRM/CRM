import { absoluteUrl, stripBasePath } from "../../support/urls";

describe("Admin import batches", () => {
    const batchPage = "/admin/import/batches";
    const pack = "src/admin/demo/import-pack";
    const batchRow = (file) => cy.contains("#importBatches tbody th", file).closest("tr");
    const verifiedCount = (kind, column) =>
        cy.get(`#importBatchCounts tr[data-kind="${kind}"] [data-count="${column}"]`).invoke("text");

    function expectLanded(kind, count) {
        verifiedCount(kind, "expected").should("eq", String(count));
        verifiedCount(kind, "landed").should("eq", String(count));
    }

    function submitFinance(action = "next") {
        cy.get(`button[name="action"][value="${action}"]`).click();
        cy.wait("@financeImport", { responseTimeout: 120000 }).its("response.statusCode").should("eq", 303);
    }

    function importFinance(file, mode) {
        cy.visit("/admin/import/finance");
        cy.get(`input[name="mode"][value="${mode}"]`).check();
        submitFinance();
        cy.get("#finance-import-file").selectFile(`${pack}/${file}`, { force: true });
        submitFinance();
        submitFinance();
        cy.get("#finance-family-counts").should("contain.text", "0 to review");
        submitFinance();
        cy.get('select[name^="fund["]').each(($select) => {
            if (!$select.val()) {
                cy.wrap($select).select("create");
            }
        });
        submitFinance();
        submitFinance("commit");
        cy.get('#finance-import-counts [data-count="imported"]').should(($count) => {
            expect(Number($count.text())).to.be.greaterThan(0);
        });
        cy.get('#finance-import-counts [data-count="imported"]').invoke("text").then((imported) => {
            cy.get('#finance-import-counts [data-count="skipped"]').invoke("text").then((skipped) => {
                cy.get("#finance-import-check").click();
                expectLanded(mode === "Pledge" ? "pledges" : "payments", Number(imported));
                verifiedCount(`${mode === "Pledge" ? "pledges" : "payments"}Total`, "expected").then((total) => {
                    verifiedCount(`${mode === "Pledge" ? "pledges" : "payments"}Total`, "landed").should("eq", total);
                });
                cy.get("#importBatchMatches").should("be.visible");
                cy.get("body").then(($body) => {
                    const reasons = $body.find("#importBatchSkipped dd").toArray();
                    expect(reasons.reduce((sum, reason) => sum + Number(reason.textContent), 0)).to.equal(Number(skipped));
                });
            });
        });
    }

    function peopleCounts() {
        return cy.request("/people/dashboard").then(({ body }) => {
            const page = Cypress.$(body);

            return {
                people: Number(page.find("#peopleStatsDashboard").text()),
                families: Number(page.find("#familyCountDashboard").text()),
            };
        });
    }

    function removeBatch(file, kind) {
        batchRow(file).find(`[data-kind="${kind}"]`).invoke("text").then((count) => {
            expect(Number(count)).to.be.greaterThan(0);
            batchRow(file).contains("Check Import").click();
            verifiedCount(kind, "landed").should("eq", count);
        });
        cy.contains("button", "Remove Import Batch").click();
        cy.location("pathname", { timeout: 120000 }).should("match", /\/admin\/import\/batches$/);
        cy.contains('[role="alert"]', "Import batch removed.").should("be.visible");
        cy.contains("#importBatches tbody th", file).should("not.exist");
    }

    it("returns to the original people, families, groups and funds after importing and removing the demo pack", () => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("uploadPeople");
        cy.intercept("POST", "**/admin/api/import/csv/preview-groups").as("previewPeople");
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("importPeople");
        cy.intercept("POST", "**/admin/import/finance").as("financeImport");
        peopleCounts().as("beforePeople", { type: "static" });
        cy.request("/api/groups/").its("body").as("beforeGroups", { type: "static" });
        cy.request("/api/donation-funds").its("body.funds").as("beforeFunds", { type: "static" });
        cy.request("/api/payments/family/2/list?fyid=0").its("body.data").as("beforeGiving", { type: "static" });

        cy.visit("/admin/import/people");
        cy.get("#csvFile").selectFile(`${pack}/people.csv`, { force: true });
        cy.get('#csv-import-form button[type="submit"]').click();
        cy.wait("@uploadPeople").its("response.statusCode").should("eq", 200);
        cy.get("#import-group-type").select("Bible Study");
        cy.get("#preview-import").click();
        cy.wait("@previewPeople").its("response.statusCode").should("eq", 200);
        cy.get("#execute-group-import").click();
        cy.wait("@importPeople", { responseTimeout: 120000 }).its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should(($count) => expect(Number($count.text())).to.equal(247));
        cy.get("#summary-families").invoke("text").as("importedFamilies", { type: "static" });
        cy.get("#summary-check-import").click();
        cy.get("#importBatchRows").should("contain.text", "247");
        cy.get("#importBatchMatches").should("be.visible");
        expectLanded("people", 247);
        cy.get("@importedFamilies").then((families) => expectLanded("families", Number(families)));
        cy.get("@beforePeople").then((before) => {
            peopleCounts().then((after) => {
                verifiedCount("people", "landed").then(Number).should("eq", after.people - before.people);
                verifiedCount("families", "landed").then(Number).should("eq", after.families - before.families);
            });
        });
        cy.get("#importBatchFamilies a").should("have.length", 5).first().invoke("attr", "href").then((href) => {
            // getViewURI() already includes the install path. cy.request would resolve that against baseUrl and double it.
            cy.request(absoluteUrl(stripBasePath(href))).its("status").should("eq", 200);
        });

        importFinance("giving-detail.csv", "Payment");
        importFinance("pledges.csv", "Pledge");

        cy.visit("/admin/import");
        cy.contains("a", "Import Batches").click();
        cy.contains("Changes to existing records stay in place.").should("be.visible");
        batchRow("people.csv").contains("Check Import").click();
        cy.contains("#importBatches a", "Back").click();
        cy.location("pathname").should("match", /\/admin\/import\/batches$/);
        batchRow("people.csv").should("exist");

        batchRow("people.csv").contains("Check Import").click();
        cy.contains("button", "Remove Import Batch").click();
        cy.contains('[role="alert"]', "Other records still use data from this import.").should("be.visible");

        cy.visit(batchPage);
        removeBatch("pledges.csv", "pledges");
        removeBatch("giving-detail.csv", "payments");
        removeBatch("people.csv", "people");

        cy.get("@beforePeople").then((before) => peopleCounts().should("deep.equal", before));
        cy.get("@beforeGroups").then((before) => {
            cy.request("/api/groups/").its("body").should("deep.equal", before);
        });
        cy.get("@beforeFunds").then((before) => {
            cy.request("/api/donation-funds").its("body.funds").should("deep.equal", before);
        });
        cy.get("@beforeGiving").then((before) => {
            cy.request("/api/payments/family/2/list?fyid=0").its("body.data").should("deep.equal", before);
        });
    });
});
