import { absoluteUrl, stripBasePath } from "../../support/urls";

describe("Admin import batches", () => {
    const batchPage = "/admin/import/batches";
    const pack = "src/admin/demo/import-pack";
    const refusedPrefix = "Other records still use data from this import. Remove the dependent import batches or reassign those records first. Still in use: ";
    const batchRow = (file) => cy.contains("#importBatches tbody th", file).closest("tr");
    let blockerFamilyId;
    let blockerPledgeKey;

    after(() => {
        if (blockerPledgeKey) {
            cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(blockerPledgeKey)}`, null, [200, 404]);
        }
        if (blockerFamilyId) {
            cy.cleanupFamilies([blockerFamilyId]);
        }
    });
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
        cy.get('[role="alert"]').should("contain.text", `${refusedPrefix}pledges for these families, payments for these families.`);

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

    it("names the pledge that blocks removal and still removes the batch after email was sent", () => {
        const stamp = Date.now();
        const lastName = `BatchBlock${stamp}`;
        const fileName = `batch-blockers-${stamp}.csv`;
        const address = `batch-block-${stamp}@example.com`;
        const date = "2024-07-08";
        let personId;
        let familyId;
        let pledgeKey;

        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
        cy.visit("/admin/import/people");
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });
        cy.get("#csvFile").selectFile({
            contents: Cypress.Buffer.from(
                `FirstName,LastName,Email,FamilyRole,Address1,City,State,Zip\nAda,${lastName},${address},Head of Household,1 Import Lane,Springfield,IL,62701\n`,
            ),
            fileName,
            mimeType: "text/csv",
        }, { force: true });
        cy.get("#csv-import-form").submit();
        cy.get("#mapping-card").should("be.visible");
        cy.get("#execute-import").click();
        cy.get("#summary-imported").should("have.text", "1");

        cy.request(`/api/persons/search/${lastName}`).then(({ body }) => {
            expect(body).to.have.length(1);
            personId = body[0].objid;
            return cy.request(`/api/person/${personId}`);
        }).then(({ body }) => {
            familyId = body.FamId;
            blockerFamilyId = familyId;
            expect(body.Email).to.eq(address);
            expect(familyId).to.be.greaterThan(0);

            cy.sendComposerEmailNow({ personIds: [personId], subject: `Person ${stamp}`, body: "Sent to the imported person" }).then((sent) => {
                expect(sent.counts).to.include({ queued: 1, skipped: 0 });
                expect(sent.progress).to.include({ sent: 1, done: true });
            });
            cy.sendComposerEmailNow({ familyIds: [familyId], subject: `Family ${stamp}`, body: "Sent to the imported family" }).then((sent) => {
                expect(sent.counts).to.include({ queued: 1, skipped: 0 });
                expect(sent.progress).to.include({ sent: 1, done: true });
            });
            cy.makePrivateAdminAPICall("GET", `/api/email/log?personId=${personId}&limit=20`, null, 200).then(({ body: log }) => {
                expect(log.total).to.eq(1);
                expect(log.rows[0]).to.include({ personId, familyId: null, status: "sent" });
            });
            cy.makePrivateAdminAPICall("GET", `/api/email/log?familyId=${familyId}&limit=20`, null, 200).then(({ body: log }) => {
                const familyMail = log.rows.find((row) => row.familyId === familyId);
                expect(familyMail, "email history for the imported family").to.include({ personId: null, status: "sent" });
            });
            cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then(({ body: year }) =>
                cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
                    type: "Pledge",
                    iMethod: "CASH",
                    FamilyID: familyId,
                    Date: date,
                    FYID: year.fyId,
                    schedule: "Once",
                    FundSplit: JSON.stringify([{ FundID: "2", Amount: 25, NonDeductible: 0, Comment: "" }]),
                }, 200),
            ).then(({ body: created }) => {
                pledgeKey = created.groupKey;
                blockerPledgeKey = pledgeKey;
                expect(pledgeKey, "pledge group key").to.be.a("string").and.not.be.empty;

                cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
                cy.visit(batchPage);
                batchRow(fileName).contains("Review Batch").click();
                cy.contains("button", "Remove Import Batch").click();
                cy.get('[role="alert"]').should("contain.text", `${refusedPrefix}pledges for these families.`);
                cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(pledgeKey)}`, null, 200);
                cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
                cy.visit(batchPage);
                batchRow(fileName).contains("Review Batch").click();
                cy.contains("button", "Remove Import Batch").click();
                cy.location("pathname", { timeout: 120000 }).should("match", /\/admin\/import\/batches$/);
                cy.contains('[role="alert"]', "Import batch removed.").should("be.visible");
                cy.contains("#importBatches tbody th", fileName).should("not.exist");
                cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, 404);
                cy.makePrivateAdminAPICall("GET", `/api/family/${familyId}`, null, 404);
            });
        });
    });
});
