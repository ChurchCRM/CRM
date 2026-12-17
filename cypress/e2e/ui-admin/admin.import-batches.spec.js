import { absoluteUrl, stripBasePath } from "../../support/urls";

describe("Admin import batches", () => {
    const batchPage = "/admin/import/batches";
    const pack = "src/admin/demo/import-pack";
    // Other import specs leave batches with the same file names, so only rows created after rememberBatches() count.
    let earlierBatches = [];
    const batchIds = (html) =>
        Cypress.$(html).find("#importBatches tbody tr[data-batch-id]").map((_, row) => row.dataset.batchId).get();
    const rememberBatches = () =>
        cy.request(batchPage).then(({ body }) => {
            earlierBatches = batchIds(body);
        });
    const batchRow = (file) =>
        cy
            .get("#importBatches tbody tr[data-batch-id]")
            .filter((_, row) => !earlierBatches.includes(row.dataset.batchId) && row.querySelector("th").textContent.trim() === file)
            .should("have.length", 1);
    const verifiedCount = (kind, column) =>
        cy.get(`#importBatchCounts tr[data-kind="${kind}"] [data-count="${column}"]`).invoke("text");

    function expectLanded(kind, count) {
        verifiedCount(kind, "expected").should("eq", String(count));
        verifiedCount(kind, "landed").should("eq", String(count));
    }

    function addGroupField(groupId, name, type = "1") {
        cy.visit(`/groups/${groupId}/properties/form`);
        cy.get("#newFieldType").select(type);
        cy.get("#newFieldName").type(name);
        cy.get('button[name="AddField"]').click();
        return cy.get(`input[value="${name}"]`).closest("tr");
    }

    function enableGroupProperties(groupId) {
        cy.request("POST", `/api/groups/${groupId}/setGroupSpecificPropertyStatus`, {
            GroupSpecificPropertyStatus: true,
        }).its("body.status").should("eq", "group specific properties enabled");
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
        batchRow(file).invoke("attr", "data-batch-id").then((batchId) => {
            batchRow(file).find(`[data-kind="${kind}"]`).invoke("text").then((count) => {
                expect(Number(count)).to.be.greaterThan(0);
                batchRow(file).contains("Check Import").click();
                verifiedCount(kind, "landed").should("eq", count);
                cy.get(`#importBatchCounts tr[data-kind="${kind}"] th`).invoke("text").then((label) => {
                    cy.contains("button", "Remove Import Batch").click();
                    cy.get(".bootbox-confirm").should("contain", file).and("contain", `${label.trim()}: ${count}`).find(".bootbox-cancel").click();
                    cy.get(".bootbox-confirm").should("not.exist");
                    cy.location("pathname").should("match", new RegExp(`/admin/import/batches/${batchId}$`));
                    verifiedCount(kind, "landed").should("eq", count);
                });
            });
            cy.contains("button", "Remove Import Batch").click();
            cy.get(".bootbox-confirm .bootbox-accept").click();
            cy.location("pathname", { timeout: 120000 }).should("match", /\/admin\/import\/batches$/);
            cy.contains('[role="alert"]', "Import batch removed.").should("be.visible");
            cy.get(`#importBatches tbody tr[data-batch-id="${batchId}"]`).should("not.exist");
        });
    }

    it("returns to the original people, families, groups and funds after importing and removing the demo pack", () => {
        let importedRoleListId;
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
        rememberBatches();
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
        // The demo pack has 5 "Visitor" classifications and 6 family roles on people without a family,
        // which the import cannot use, so Check Import lists them instead of reporting a clean run (#13187).
        cy.get("#importBatchMatches").should("not.exist");
        cy.get("#importBatchUnusedNotice").should("contain.text", "could not use 11 values");
        cy.get("#importBatchUnusedValues tbody tr").should("have.length", 11);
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

        cy.get("@beforeGroups").then((before) => {
            cy.request("/api/groups/").its("body").then((groups) => {
                const importedGroup = groups.find(({ Id }) => !before.some((group) => group.Id === Id));
                const { Id, RoleListId } = importedGroup;
                importedRoleListId = RoleListId;
                enableGroupProperties(Id);
                addGroupField(Id, "Imported group check-in");
                cy.request("POST", `/api/groups/${Id}/roles`, { roleName: "Added after import" });
                cy.request("POST", `/api/groups/${Id}/properties/3`, {});
                cy.request(`/api/groups/${Id}/members`).its("body.Person2group2roleP2g2rs").then((members) => {
                    const { FamId } = members.find(({ Person }) => Number(Person.FamId) > 0).Person;
                    cy.request("POST", `/api/people/properties/family/${FamId}/2`, {});
                });
            });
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
        cy.get(".bootbox-confirm .bootbox-accept").click();
        cy.contains('[role="alert"]', "Other records still use data from this import.").should("be.visible");

        cy.visit(batchPage);
        removeBatch("pledges.csv", "pledges");
        removeBatch("giving-detail.csv", "payments");
        removeBatch("people.csv", "people");

        cy.then(() => {
            cy.request({
                url: `/admin/system/options?mode=groupcustom&ListID=${importedRoleListId}`,
                followRedirect: false,
            }).its("status").should("eq", 302);
        });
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

    describe("Roster batch in an existing group", () => {
        const groupName = `Roster cleanup ${Date.now()}`;
        const memberId = 2;
        const retainedMemberId = 1;
        let groupId;

        after(() => {
            if (groupId) {
                cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, 200);
            }
        });

        it("clears imported member values and references while keeping the group and its existing member", () => {
            cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
            rememberBatches();
            cy.intercept("POST", "**/admin/api/import/roster/upload").as("uploadRoster");
            cy.intercept("POST", "**/admin/api/import/roster/preview").as("previewRoster");
            cy.intercept("POST", "**/admin/api/import/roster/execute").as("importRoster");
            cy.request("POST", "/api/groups/", { groupName }).its("body.Id").then((id) => {
                groupId = id;
                enableGroupProperties(id);
                cy.request("POST", `/api/groups/${id}/addperson/${retainedMemberId}`, { RoleID: 1 });
                addGroupField(id, "Checked in");
                addGroupField(id, "Contact person", "9").find('select[name$="special"]').select(String(id));
                cy.get('button[name="SaveChanges"]').click();

                cy.visit("/admin/import/rosters");
                cy.get("#csvFile").selectFile({
                    contents: Cypress.Buffer.from(`Group,Person\n${groupName},Mathew Campbell\n`),
                    fileName: "cleanup-roster.csv",
                    mimeType: "text/csv",
                }, { force: true });
                cy.get('#csv-import-form button[type="submit"]').click();
                cy.wait("@uploadRoster").its("response.statusCode").should("eq", 200);
                cy.get('.mapping-select[data-header="Group"]').select("Group");
                cy.get('.mapping-select[data-header="Person"]').select("Person");
                cy.get("#preview-import").click();
                cy.wait("@previewRoster").its("response.statusCode").should("eq", 200);
                cy.get("#execute-group-import").click();
                cy.wait("@importRoster").its("response.statusCode").should("eq", 200);
                cy.get("#summary-memberships-added").should("have.text", "1");

                const memberProperties = (personId) => `/groups/${id}/members/${personId}/properties`;
                const field = (label, selector) => cy.contains('form[name="GroupPropEditor"] tr', label).find(selector);
                const saveProperties = () => cy.get('input[name="GroupPropSubmit"]').click();
                cy.visit(memberProperties(memberId));
                field("Checked in", 'input[value="true"]').check();
                saveProperties();
                cy.visit(memberProperties(memberId));
                field("Checked in", 'input[value="true"]').should("be.checked");
                cy.visit(memberProperties(retainedMemberId));
                field("Contact person", "select").select(String(memberId));
                saveProperties();
                cy.visit(memberProperties(retainedMemberId));
                field("Contact person", "select").should("have.value", String(memberId));

                cy.visit(batchPage);
                removeBatch("cleanup-roster.csv", "memberships");
                cy.request(`/api/groups/${id}/members`).its("body.Person2group2roleP2g2rs").should((members) => {
                    expect(members.map(({ PersonId }) => Number(PersonId))).to.deep.equal([retainedMemberId]);
                });

                cy.request("POST", `/api/groups/${id}/addperson/${memberId}`, { RoleID: 1 });
                cy.visit(memberProperties(memberId));
                field("Checked in", 'input[value=""]').should("be.checked");
                cy.visit(memberProperties(retainedMemberId));
                field("Contact person", "select").should("have.value", "0");
            });
        });
    });
});
