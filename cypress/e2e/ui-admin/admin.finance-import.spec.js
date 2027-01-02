import { absoluteUrl } from "../../support/urls";

describe("Admin finance CSV import", () => {
    const path = "/admin/import/finance";
    const headers = "User ID,Last Name,First Name,Date,Category,Campaign,Source,Batch,Details,Note,Check #,Amount,Tax Deductible,Fee,Family ID";
    const newFund = "Migration Mission Gifts";
    const externalIdGift = "External ID import";
    const envelopeFallbackGift = "Envelope fallback import";
    const externalIdFamilies = [];
    const apiGroupKeys = [];
    const payments = [
        headers,
        "200,Hart,Demo,03/15/2022,General Fund,,In Person,B1,,Envelope import,9152,125.05,Yes,,09600",
        `201,Ray,Demo,2023-01-06,${newFund},,Online,B1,,Name import,,50.25,No,,Ray`,
        "202,Unknown,Demo,2023-01-06,General Fund,,Online,B1,,Skipped import,,25,Yes,,Missing Import Family",
    ].join("\n");

    function submit(action = "next") {
        cy.get(`button[name="action"][value="${action}"]`).click();
        cy.wait("@financeImport").its("response.statusCode").should("eq", 303);
    }

    function upload(csv, mode = "Payment") {
        cy.get(`input[name="mode"][value="${mode}"]`).check();
        submit();
        cy.get("#finance-import-file").selectFile({
            contents: Cypress.Buffer.from(csv),
            fileName: "finance-export.csv",
            mimeType: "text/csv",
        }, { force: true });
        submit();
    }

    function count(key, value) {
        cy.get(`#finance-import-counts [data-count="${key}"]`).should("have.text", String(value));
    }

    function readRecords(familyId, marker) {
        return cy.request(`/api/payments/family/${familyId}/list?fyid=0`).then(({ body }) =>
            body.data.filter((record) => record.Comment === marker),
        );
    }

    function deleteRecords(familyId, marker) {
        readRecords(familyId, marker).then((records) => {
            for (const record of records) {
                cy.request("DELETE", "/api/payments/" + encodeURIComponent(record.GroupKey));
            }
        });
    }

    function postGift(type, date, amount, comment, extra = {}) {
        return cy.request("POST", "/api/payments/pledges", {
            type, iMethod: "CASH", FamilyID: "2", Date: date, FYID: 27,
            FundSplit: JSON.stringify([{ FundID: "1", Amount: amount, NonDeductible: 0, Comment: comment }]),
            ...extra,
        }).then(({ body }) => {
            apiGroupKeys.push(body.groupKey);
            return body.groupKey;
        });
    }

    function deleteGift(groupKey) {
        cy.request("DELETE", "/api/payments/" + encodeURIComponent(groupKey));
        apiGroupKeys.splice(apiGroupKeys.indexOf(groupKey), 1);
    }

    function reviewOneRow(row, check, giftDate = "2022-12-08", amount = 60) {
        return runImportToPreview(
            ["Family Name,Date,Amount,Fund,Check Number,Note", `Hart,${giftDate},${amount},General Fund,${check},${row}`].join("\n"),
        );
    }

    function parseHtml(html) {
        return new DOMParser().parseFromString(html, "text/html");
    }

    function readFormState() {
        return cy.request(path).then(({ body }) => {
            const doc = parseHtml(body);
            const revision = doc.querySelector('input[name="revision"]')?.getAttribute("value") || "";
            const csrfToken = doc.querySelector('input[name="csrf_token"]')?.getAttribute("value") || "";
            return { doc, html: body, revision, csrfToken };
        });
    }

    function postStep(fields) {
        return readFormState().then(({ revision, csrfToken }) =>
            cy.request({
                method: "POST",
                url: path,
                form: true,
                followRedirect: false,
                body: { revision, ...(csrfToken ? { csrf_token: csrfToken } : {}), action: "next", ...fields },
            }).then((res) => {
                expect(res.status).to.eq(303);
                return res.headers.location || path;
            }),
        );
    }

    function originUrl(serverPath) {
        return new URL(serverPath, Cypress.config("baseUrl")).toString();
    }

    function uploadCsvStep(csv) {
        return readFormState().then(({ revision, csrfToken }) =>
            cy.window().then(async (win) => {
                const form = new win.FormData();
                form.append("revision", revision);
                if (csrfToken) {
                    form.append("csrf_token", csrfToken);
                }
                form.append("action", "next");
                form.append("csv", new win.Blob([csv], { type: "text/csv" }), "finance-export.csv");
                const res = await win.fetch(absoluteUrl(path), {
                    method: "POST",
                    body: form,
                    redirect: "manual",
                });
                expect([303, 0]).to.include(res.status);
            }),
        );
    }

    function readBatchDetails(doc) {
        const href = doc.querySelector("#finance-import-check")?.getAttribute("href");
        expect(href).to.be.a("string").and.not.be.empty;
        return cy.request(originUrl(href)).then(({ body }) => parseHtml(body));
    }

    function readDefaultMapping(doc) {
        const fields = {};
        for (const el of doc.querySelectorAll('select[name^="mapping["], select[name="dateOrder"], select[name="decimal"], input[name^="mapping["]')) {
            const name = el.getAttribute("name");
            if (name && el.value !== undefined) {
                fields[name] = el.value;
            }
        }
        return fields;
    }

    function runImportToPreview(csv, { mode = "Payment", mapping = {}, familyAction = "next", familyChoices = {}, fundChoices = { "fund[0]": "1" } } = {}) {
        return postStep({ action: "cancel" })
            .then(() => postStep({ mode }))
            .then(() => uploadCsvStep(csv))
            .then(() => readFormState().then(({ doc }) => postStep({ ...readDefaultMapping(doc), ...mapping })))
            .then(() => postStep({ action: familyAction, ...familyChoices }))
            .then(() => postStep(fundChoices))
            .then(() => readFormState());
    }

    function submitPreviewOrCommit(action, includeRows = []) {
        const fields = { action };
        for (const row of includeRows) {
            fields[`include[${row}]`] = "1";
        }
        return postStep(fields).then((location) => {
            const url = originUrl(location);
            return cy.request(url).then(({ body }) => ({ doc: parseHtml(body), html: body, location: url }));
        });
    }

    function docCount(doc, key) {
        return doc.querySelector(`#finance-import-counts [data-count="${key}"]`)?.textContent?.trim();
    }

    function createFamily(name, externalId) {
        cy.visit("/people/family/new");
        cy.get("#FamilyName").type(name);
        cy.get("#ExternalID").type(externalId);
        cy.get('button[name="FamilySubmit"]').click();
        cy.get("#family-profile-header").should("be.visible");
        return cy.location("pathname").then((pathname) => {
            const id = Number(pathname.split("/").pop());
            externalIdFamilies.push(id);
            return id;
        });
    }

    let decimalSeparator;

    before(() => {
        cy.setFamilyEnvelope(2, 9600);
        cy.setupAdminSession();
        cy.getSystemConfig("sDecimalSeparator").then((value) => {
            decimalSeparator = value;
        });
    });

    beforeEach(() => {
        cy.setupAdminSession();
        cy.intercept("POST", "**/admin/import/finance").as("financeImport");
    });

    after(() => {
        cy.setupAdminSession();
        deleteRecords(2, "Envelope import");
        deleteRecords(4, "Name import");
        deleteRecords(2, "Fiscal year split");
        deleteRecords(2, "Mixed Pledge");
        deleteRecords(2, "Mixed Gift");
        deleteRecords(2, "Money Format Gift");
        deleteRecords(2, "Unreadable Kept");
        deleteRecords(2, "Rollback Gift");
        deleteRecords(3, "Rollback Gift");
        deleteRecords(2, envelopeFallbackGift);
        deleteRecords(2, "Overlap changed");
        deleteRecords(2, "Transfer import check");
        deleteRecords(2, "Transfer import reference");
        for (const marker of ["In-kind piano", "In-kind hymnals", "In-kind tables"]) {
            deleteRecords(2, marker);
        }
        for (const key of apiGroupKeys) {
            cy.request("DELETE", "/api/payments/" + encodeURIComponent(key));
        }
        for (const marker of ["Check original", "Check repeat", "File check first", "File check second", "Pledge check gift", "Race original", "Race repeat", "Source first", "Source second", "Identity repeat", "Gift check repeat", "Keep first", "Keep second", "Revive repeat", "Refresh first", "Refresh second", "Added repeat", "Both repeat", "Changed first", "Changed second"]) {
            deleteRecords(2, marker);
        }
        deleteRecords(3, "File check other");
        for (const familyId of externalIdFamilies) {
            deleteRecords(familyId, externalIdGift);
        }
        cy.request("/api/donation-funds").then(({ body }) => {
            for (const fund of body.funds.filter((item) => [newFund, "Rollback Fund"].includes(item.name))) {
                cy.request("DELETE", "/finance/api/funds/" + fund.id);
            }
        });
        cy.setFamilyEnvelope(2, 0);
        cy.restoreSystemConfig("sDecimalSeparator", decimalSeparator);
        cy.cleanupFamilies(externalIdFamilies);
    });

    it("imports a Giving Detail export for active and inactive families and skips duplicates on re-import", () => {
        cy.visit("/admin/import");
        cy.get(`a[href$="${path}"]`).should("be.visible").click();
        upload(payments);
        cy.get('label[for="finance-map-family"]').should("have.text", "Family in File");
        cy.get("#finance-map-family").select("14");
        submit();
        cy.get('[role="alert"]').should("contain.text", "1 record cannot be read");
        cy.get("#finance-row-errors").should("contain.text", "CSV record 2").and("contain.text", "the selected date order");
        cy.get("#finance-date-order").select("mdy");
        submit();

        cy.get("#finance-family-counts").should("have.text", "2 matched, 1 to review");
        cy.get("#finance-unmatched").should("contain.text", "Missing Import Family");
        cy.get('#finance-family-options option[value="4"]').should("have.text", "Ray (Inactive)");
        cy.contains("summary", "Review automatic matches").click();
        cy.get("#finance-matched tbody tr").eq(0).should("contain.text", "Hart").and("not.contain.text", "Inactive");
        cy.get("#finance-matched tbody tr").eq(1).find("td").eq(1).should("contain.text", "Ray").and("contain.text", "Inactive");
        cy.get("#finance-matched tbody tr").eq(0).find("td").last().should("have.text", "Envelope Number");
        cy.get("#finance-matched tbody tr").eq(1).find("td").last().should("have.text", "Family Name");
        submit("skip-unmatched");
        cy.get("#finance-fund-1").select("create");
        submit();

        count("matched", 2);
        count("unmatched", 1);
        count("imported", 2);
        cy.get('[data-totals="byFund"]').should("contain.text", newFund).and("contain.text", "125.05").and("contain.text", "50.25");
        cy.get('[data-totals="byYear"]').contains("tr", "2022").should("contain.text", "125.05");
        cy.get('[data-totals="byYear"]').contains("tr", "2023").should("contain.text", "50.25");
        cy.get('[data-totals="byFiscalYear"]').should("contain.text", "125.05").and("contain.text", "50.25");
        submit("commit");
        count("imported", 2);
        count("fundsCreated", 1);
        cy.get("#finance-import-skipped").should("contain.text", "No family selected");

        readRecords(2, "Envelope import").then((records) => {
            expect(records).to.have.length(1);
            expect(records[0]).to.include({ Fund: "General Fund", Method: "CHECK", Date: "2022-03-15" });
            cy.request("/api/payments/pledges/" + encodeURIComponent(records[0].GroupKey)).its("body").should("include", { depositId: null });
        });
        readRecords(4, "Name import").then((records) => {
            expect(records).to.have.length(1);
            expect(records[0].Fund).to.eq(newFund);
            expect(Number(records[0].Nondeductible)).to.eq(50.25);
        });

        cy.location("pathname").then((summaryPath) => {
            cy.contains("a", "Close Summary").click();
            cy.get(`a[href="${summaryPath}"]`).click();
            count("imported", 2);
        });

        cy.contains("a", "Close Summary").click();
        upload(payments);
        cy.get('label[for="finance-map-family"]').should("have.text", "Family in File");
        cy.get("#finance-map-family").select("14");
        cy.get("#finance-date-order").select("mdy");
        submit();
        submit("skip-unmatched");
        submit();
        count("skipped", 3);
        count("imported", 0);
        cy.get("#finance-duplicates tbody tr").should("have.length", 2);
        cy.get("#finance-duplicates tbody tr").eq(0).find("td").first().should("contain.text", "Hart").find(".text-secondary").should("have.text", "Family in File: 09600");
        cy.get("#finance-duplicates tbody tr").eq(1).find("td").first().should("contain.text", "Ray").find(".badge").should("have.text", "Inactive");
        cy.get('#finance-duplicates input[name="include[2]"]').check();
        cy.get('button[value="commit"]').should("be.disabled");
        submit("preview");
        count("imported", 1);
        cy.get('#finance-duplicates input[name="include[2]"]').uncheck();
        submit("preview");
        count("imported", 0);
        submit("commit");
        count("imported", 0);
        count("skipped", 3);
        readRecords(2, "Envelope import").should("have.length", 1);
        readRecords(4, "Name import").should("have.length", 1);
    });

    it("shows the resolved family and CSV identity for a manually mapped duplicate", () => {
        postGift("Payment", "2022-09-01", 20, "Manual mapped duplicate");
        cy.visit(path);
        upload([
            "Family Name,Date,Amount,Fund,Note",
            "Manual Giving Match,2022-09-01,20,General Fund,Manual mapped duplicate",
        ].join("\n"));
        submit();
        cy.get("#finance-unmatched tbody tr").should("have.length", 1).and("contain.text", "Manual Giving Match");
        cy.get('#finance-unmatched input[name="family[2]"]').clear().type("2");
        submit();
        cy.get("#finance-fund-0").select("1");
        submit();
        cy.get("#finance-duplicates tbody tr").should("have.length", 1);
        cy.get("#finance-duplicates tbody tr td")
            .first()
            .should("contain.text", "Hart")
            .and("not.contain.text", "Inactive")
            .find(".small")
            .should("have.text", "Family in File: Manual Giving Match");
        // Drop the draft so the next visit starts at step 1.
        submit("cancel");
    });

    it("shows the resolved family and CSV identity for an External Family ID duplicate", () => {
        const stamp = Date.now();
        const externalId = `EXT-${stamp}`;
        const familyName = `External ID Duplicate ${stamp}`;
        createFamily(familyName, externalId).then((familyId) => {
            postGift("Payment", "2022-09-02", 25, "External ID duplicate", { FamilyID: String(familyId) });
            cy.visit(path);
            upload([
                "External Family ID,Date,Amount,Fund,Note",
                `${externalId},2022-09-02,25,General Fund,External ID duplicate`,
            ].join("\n"));
            submit();
            submit();
            cy.get("#finance-fund-0").select("1");
            submit();
            cy.get("#finance-duplicates tbody tr").should("have.length", 1);
            cy.get("#finance-duplicates tbody tr td")
                .first()
                .should("contain.text", familyName)
                .and("not.contain.text", "Inactive")
                .find(".small")
                .should("have.text", `Family in File: ${externalId}`);
            // Drop the draft so the next visit starts at step 1.
            submit("cancel");
        });
    });

    it("imports a mixed file and keeps pledges as full commitments with their source dates", () => {
        runImportToPreview([
            "Family Name,Record Type,Date,Amount,Pledge Start,Pledge End,Pledged Amount,Frequency,Note",
            "Hart,Payment,2022-05-15,20.50,,,,,Mixed Gift",
            "Hart,Pledge,,,2022-05-15,2023-05-15,275.50,Monthly,Mixed Pledge",
        ].join("\n"), { mode: "both" }).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("2");
            expect(doc.querySelector('[data-totals="byYear"]')?.textContent).to.include("20.50").and.to.include("275.50");
            expect(doc.querySelector('[data-totals="byFiscalYear"]')?.textContent).to.include("20.50").and.to.include("275.50");
        });
        submitPreviewOrCommit("commit");

        readRecords(2, "Mixed Pledge").then(([pledge]) => {
            expect(pledge).to.include({ Schedule: "Monthly", PledgeOrPayment: "Pledge" });
            expect(Number(pledge.Amount)).to.eq(275.5);
            const groupKey = encodeURIComponent(pledge.GroupKey);
            cy.request("/api/payments/pledges/" + groupKey).then(({ body }) => {
                expect(body).to.include({ amountBasis: "total", firstInstallment: "2022-05-15", lastInstallment: "2023-05-15" });
                cy.request("PUT", "/api/payments/" + groupKey, {
                    FamilyID: 2,
                    Date: body.date,
                    FYID: body.fyId,
                    type: "Pledge",
                    schedule: "Monthly",
                    amountBasis: "total",
                    iMethod: null,
                    DepositID: null,
                    FundSplit: JSON.stringify([{ FundID: 1, Amount: 275.5, Comment: "Mixed Pledge" }]),
                });
                cy.request("/api/payments/pledges/" + groupKey).its("body").should("include", {
                    firstInstallment: "2022-05-15",
                    lastInstallment: "2023-05-15",
                });
            });
        });
    });

    it("flags a check number the family already used and imports it only when included", () => {
        const check = 700000 + (Date.now() % 100000);
        const giftFile = (date, amount, note) => ["Family Name,Date,Amount,Fund,Check Number,Note", `Hart,${date},${amount},General Fund,${check},${note}`].join("\n");
        runImportToPreview(giftFile("2022-09-01", "40", "Check original")).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("1");
            expect(doc.querySelector("#finance-duplicates")).to.be.null;
        });
        submitPreviewOrCommit("commit").then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("1");
        });

        runImportToPreview(giftFile("2022-09-08", "55", "Check repeat")).then(({ doc, revision: oldRevision, csrfToken }) => {
            expect(docCount(doc, "imported")).to.eq("0");
            expect(docCount(doc, "skipped")).to.eq("1");
            const rows = doc.querySelectorAll("#finance-duplicates tbody tr");
            expect(rows).to.have.length(1);
            expect(rows[0].getAttribute("data-reason")).to.eq("duplicateCheck");
            expect(rows[0].textContent).to.include(`Check ${check} is already recorded for this family.`);
            submitPreviewOrCommit("preview", [2]).then(({ doc: previewDoc }) => {
                expect(docCount(previewDoc, "imported")).to.eq("1");
                cy.request({
                    method: "POST",
                    url: path,
                    form: true,
                    body: { revision: oldRevision, ...(csrfToken ? { csrf_token: csrfToken } : {}), action: "commit" },
                    followRedirect: false,
                }).its("status").should("eq", 303);
                readRecords(2, "Check repeat").should("be.empty");
                readFormState().then(({ doc: alertDoc }) => {
                    expect(alertDoc.querySelector('[role="alert"]')?.textContent).to.include("Review the current step before continuing.");
                });
            });
        });
        submitPreviewOrCommit("commit", [2]).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("1");
            expect(doc.querySelector("#finance-import-overridden")?.textContent).to.include("CSV record 2: Check number already used by the family");
            readBatchDetails(doc).then((batchDoc) => {
                expect(batchDoc.querySelector('#importBatchNotes [data-reason="includedDuplicateCheck"]')?.textContent?.trim()).to.eq("1");
            });
        });
        readRecords(2, "Check repeat").should("have.length", 1);
    });

    it("imports a bank transfer with a reference matching a check number", () => {
        const check = 800000 + (Date.now() % 100000);
        runImportToPreview([
            "Family Name,Date,Amount,Fund,Payment Method,Check Number,Note",
            `Hart,2022-10-01,40,General Fund,Check,${check},Transfer import check`,
            `Hart,2022-10-02,41,General Fund,Bank Transfer,000${check},Transfer import reference`,
        ].join("\n")).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("2");
            expect(docCount(doc, "skipped")).to.eq("0");
        });
        submitPreviewOrCommit("commit").then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("2");
        });
        readRecords(2, "Transfer import reference").then((records) => {
            expect(records).to.have.length(1);
            cy.request(`/api/payments/pledges/${encodeURIComponent(records[0].GroupKey)}`).its("body").should("include", {
                method: "TRANSFER",
                transferReference: `000${check}`,
                checkNo: null,
            });
        });
    });

    it("imports gifts in kind under each method name, with what was given and no check number", () => {
        runImportToPreview([
            "Family Name,Date,Amount,Fund,Payment Method,Check Number,Note",
            "Hart,2022-10-03,300,General Fund,Gift in kind,,In-kind piano",
            "Hart,2022-10-04,40,General Fund,In kind,1234,In-kind hymnals",
            "Hart,2022-10-05,75,General Fund,NonCash,,In-kind tables",
        ].join("\n")).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("3");
        });
        submitPreviewOrCommit("commit").then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("3");
        });
        for (const marker of ["In-kind piano", "In-kind hymnals", "In-kind tables"]) {
            readRecords(2, marker).then((records) => {
                expect(records, marker).to.have.length(1);
                cy.request(`/api/payments/pledges/${encodeURIComponent(records[0].GroupKey)}`).its("body").should("include", { method: "NONCASH", checkNo: null });
            });
        }
    });

    it("flags a check number repeated for one family in the same file", () => {
        const check = 800000 + (Date.now() % 100000);
        runImportToPreview([
            "Family Name,Date,Amount,Fund,Check Number,Note",
            `Hart,2022-09-10,20,General Fund,${check},File check first`,
            `Hart,2022-09-11,25,General Fund,${check},File check second`,
            `Lewis,2022-09-11,25,General Fund,${check},File check other`,
        ].join("\n")).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("2");
            expect(docCount(doc, "skipped")).to.eq("1");
            const rows = doc.querySelectorAll("#finance-duplicates tbody tr");
            expect(rows).to.have.length(1);
            expect(rows[0].textContent).to.include("Hart").and.to.include(`Check ${check} is also on CSV record 2.`);
        });
        submitPreviewOrCommit("commit").then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("2");
            expect(doc.querySelector("#finance-import-skipped")?.textContent).to.include("CSV record 3: Check number already used by the family");
            expect(doc.querySelector("#finance-import-overridden")).to.be.null;
            readBatchDetails(doc).then((batchDoc) => {
                expect(batchDoc.querySelector('#importBatchSkipped [data-reason="duplicateCheck"]')?.textContent?.trim()).to.eq("1");
                expect(batchDoc.querySelector("#importBatchNotes")).to.be.null;
            });
        });
        readRecords(2, "File check first").should("have.length", 1);
        readRecords(2, "File check second").should("be.empty");
        readRecords(3, "File check other").should("have.length", 1);
    });

    it("compares a check number only with the family's payments, not its pledges", () => {
        const check = 600000 + (Date.now() % 100000);
        postGift("Pledge", "2022-10-01", 300, "Pledge with check", { iCheckNo: String(check) });
        runImportToPreview(["Family Name,Date,Amount,Fund,Check Number,Note", `Hart,2022-10-02,30,General Fund,${check},Pledge check gift`].join("\n")).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("1");
            expect(doc.querySelector("#finance-duplicates")).to.be.null;
        });
        submitPreviewOrCommit("commit").then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("1");
        });
        readRecords(2, "Pledge check gift").should("have.length", 1);
    });

    it("skips an included repeated check when the same gift is posted before commit", () => {
        const check = 500000 + (Date.now() % 100000);
        const giftFile = (date, note) => ["Family Name,Date,Amount,Fund,Check Number,Note", `Hart,${date},45,General Fund,${check},${note}`].join("\n");
        runImportToPreview(giftFile("2022-10-05", "Race original"));
        submitPreviewOrCommit("commit").then(({ doc }) => expect(docCount(doc, "imported")).to.eq("1"));

        runImportToPreview(giftFile("2022-10-12", "Race repeat")).then(({ doc }) => {
            const row = doc.querySelector("#finance-duplicates tbody tr");
            expect(row?.getAttribute("data-reason")).to.eq("duplicateCheck");
        expect(row?.textContent).to.include("Hart");
            expect(row?.querySelector("td .text-secondary")).to.be.null;
        });
        submitPreviewOrCommit("preview", [2]).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("1");
            postGift("Payment", "2022-10-12", 45, "Race posted");
        });
        submitPreviewOrCommit("commit", [2]).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("0");
            expect(doc.querySelector("#finance-import-skipped")?.textContent).to.include("CSV record 2: Likely Duplicate");
            expect(doc.querySelector("#finance-import-overridden")).to.be.null;
        });
        readRecords(2, "Race repeat").should("be.empty");
    });

    it("skips an included repeated check when the recorded check is deleted before commit", () => {
        const check = 600000 + (Date.now() % 100000);
        const giftFile = (date, note) => ["Family Name,Date,Amount,Fund,Check Number,Note", `Hart,${date},45,General Fund,${check},${note}`].join("\n");
        runImportToPreview(giftFile("2022-11-02", "Removed original"));
        submitPreviewOrCommit("commit").then(({ doc }) => expect(docCount(doc, "imported")).to.eq("1"));

        runImportToPreview(giftFile("2022-11-09", "Removed repeat"));
        submitPreviewOrCommit("preview", [2]).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("1");
            deleteRecords(2, "Removed original");
        });
        submitPreviewOrCommit("commit", [2]).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("0");
            expect(doc.querySelector("#finance-import-skipped")?.textContent).to.include("CSV record 2: Check number already used by the family");
        });
        readRecords(2, "Removed repeat").should("be.empty");
    });

    it("skips an in-file repeat included for the file when the check is recorded before commit", () => {
        const check = 400000 + (Date.now() % 100000);
        runImportToPreview([
            "Family Name,Date,Amount,Fund,Check Number,Note",
            `Hart,2022-11-06,30,General Fund,${check},Source first`,
            `Hart,2022-11-13,35,General Fund,${check},Source second`,
        ].join("\n")).then(({ doc }) => {
            expect(doc.querySelector("#finance-duplicates tbody tr")?.textContent).to.include(`Check ${check} is also on CSV record 2.`);
        });
        submitPreviewOrCommit("preview", [3]).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("2");
            postGift("Payment", "2022-11-20", 99, "Source posted", { iMethod: "CHECK", iCheckNo: String(check) });
        });
        submitPreviewOrCommit("commit", [3]).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("0");
            expect(doc.querySelector("#finance-import-overridden")).to.be.null;
        });
        readRecords(2, "Source first").should("be.empty");
        readRecords(2, "Source second").should("be.empty");
    });

    it("skips an included repeated check when the recorded payment it matched is replaced before commit", () => {
        const check = 300000 + (Date.now() % 100000);
        postGift("Payment", "2022-12-01", 50, "Identity first", { iMethod: "CHECK", iCheckNo: String(check) }).then((firstKey) => {
            reviewOneRow("Identity repeat", check).then(({ doc }) => {
                expect(doc.querySelector("#finance-duplicates tbody tr")?.getAttribute("data-reason")).to.eq("duplicateCheck");
            });
            submitPreviewOrCommit("preview", [2]).then(({ doc }) => {
                expect(docCount(doc, "imported")).to.eq("1");
                deleteGift(firstKey);
                postGift("Payment", "2022-12-02", 70, "Identity second", { iMethod: "CHECK", iCheckNo: String(check) });
            });
        });
        submitPreviewOrCommit("commit", [2]).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("0");
            expect(doc.querySelector("#finance-import-overridden")).to.be.null;
        });
        readRecords(2, "Identity repeat").should("be.empty");
    });

    it("skips an included exact gift when its check number is recorded on another payment before commit", () => {
        const check = 200000 + (Date.now() % 100000);
        postGift("Payment", "2022-12-15", 40, "Gift twin");
        reviewOneRow("Gift check repeat", check, "2022-12-15", 40).then(({ doc }) => {
            expect(doc.querySelector("#finance-duplicates tbody tr")?.getAttribute("data-reason")).to.eq("duplicate");
        });
        submitPreviewOrCommit("preview", [2]).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("1");
            postGift("Payment", "2022-12-16", 80, "Gift check posted", { iMethod: "CHECK", iCheckNo: String(check) });
        });
        submitPreviewOrCommit("commit", [2]).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("0");
            expect(doc.querySelector("#finance-import-overridden")).to.be.null;
        });
        readRecords(2, "Gift check repeat").should("be.empty");
    });

    it("keeps an unchecked in-file repeat skipped when the row it repeats is recorded before commit", () => {
        const check = 100000 + (Date.now() % 100000);
        runImportToPreview([
            "Family Name,Date,Amount,Fund,Check Number,Note",
            `Hart,2022-12-20,30,General Fund,${check},Keep first`,
            `Hart,2022-12-27,35,General Fund,${check},Keep second`,
        ].join("\n")).then(({ doc }) => {
            expect(doc.querySelector("#finance-duplicates tbody tr")?.textContent).to.include(`Check ${check} is also on CSV record 2.`);
            expect(docCount(doc, "imported")).to.eq("1");
            postGift("Payment", "2022-12-20", 30, "Keep twin");
        });
        submitPreviewOrCommit("commit").then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("0");
        });
        readRecords(2, "Keep first").should("be.empty");
        readRecords(2, "Keep second").should("be.empty");
    });

    it("drops an Include choice the refreshed preview rejected, even when its match returns before commit", () => {
        const check = 310000 + (Date.now() % 90000);
        postGift("Payment", "2022-12-03", 55, "Revive first", { iMethod: "CHECK", iCheckNo: String(check) });
        reviewOneRow("Revive repeat", check, "2022-12-05", 65).then(({ doc }) => {
            expect(doc.querySelector("#finance-duplicates tbody tr")?.getAttribute("data-reason")).to.eq("duplicateCheck");
        });
        postGift("Payment", "2022-12-05", 65, "Revive twin").then((twinKey) => {
            submitPreviewOrCommit("preview", [2]).then(({ doc }) => {
                expect(docCount(doc, "imported")).to.eq("0");
                expect(doc.querySelector('#finance-duplicates input[name="include[2]"]')?.hasAttribute("checked")).to.eq(false);
                deleteGift(twinKey);
            });
        });
        submitPreviewOrCommit("commit", [2]).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("0");
        });
        readRecords(2, "Revive repeat").should("be.empty");
    });

    it("keeps an unchecked in-file repeat skipped through Update Preview when the row it repeats is recorded", () => {
        const check = 120000 + (Date.now() % 80000);
        runImportToPreview([
            "Family Name,Date,Amount,Fund,Check Number,Note",
            `Hart,2022-12-21,31,General Fund,${check},Refresh first`,
            `Hart,2022-12-28,36,General Fund,${check},Refresh second`,
        ].join("\n")).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("1");
            postGift("Payment", "2022-12-21", 31, "Refresh twin");
        });
        submitPreviewOrCommit("preview").then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("0");
        });
        submitPreviewOrCommit("commit").then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("0");
        });
        readRecords(2, "Refresh first").should("be.empty");
        readRecords(2, "Refresh second").should("be.empty");
    });

    it("keeps a row for review when the gift it matched is deleted before the preview refreshes", () => {
        const include = '#finance-duplicates input[name="include[2]"]';
        postGift("Payment", "2022-12-13", 53, "Gone first").then((groupKey) => {
            reviewOneRow("Gone repeat", "", "2022-12-13", 53);
            deleteGift(groupKey);
        });
        // Back to the fund step and on again rebuilds the preview from the reviewed matches.
        postStep({ action: "back" }).then(() => postStep({ "fund[0]": "1" }));
        cy.visit(path);
        cy.get("#finance-duplicates tbody tr")
            .should("have.length", 1)
            .and("contain", "The record this row was reviewed against is no longer in ChurchCRM.");
        cy.get(include).should("not.be.checked");
        count("imported", 0);

        cy.get(include).check();
        submit("preview");
        cy.get(include).should("be.checked");
        count("imported", 1);
        cy.get(include).uncheck();
        submit("preview");
        count("imported", 0);

        submit("commit");
        count("imported", 0);
        readRecords(2, "Gone repeat").should("be.empty");
    });

    it("skips an included exact gift when another identical gift is recorded before commit", () => {
        postGift("Payment", "2022-12-09", 47, "Added first");
        reviewOneRow("Added repeat", "", "2022-12-09", 47).then(({ doc }) => {
            expect(doc.querySelector("#finance-duplicates tbody tr")?.getAttribute("data-reason")).to.eq("duplicate");
        });
        submitPreviewOrCommit("preview", [2]).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("1");
            postGift("Payment", "2022-12-09", 47, "Added second");
        });
        submitPreviewOrCommit("commit", [2]).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("0");
        });
        readRecords(2, "Added repeat").should("be.empty");
    });

    it("names both reasons when an identical gift also repeats the check number", () => {
        const check = 210000 + (Date.now() % 90000);
        postGift("Payment", "2022-12-11", 52, "Both first", { iMethod: "CHECK", iCheckNo: String(check) });
        reviewOneRow("Both repeat", check, "2022-12-11", 52).then(({ doc }) => {
            const row = doc.querySelector("#finance-duplicates tbody tr");
            expect(row?.getAttribute("data-reason")).to.eq("duplicate");
            expect(row?.textContent)
                .to.include("Same date, amount, and fund as a record already in ChurchCRM.")
                .and.to.include(`Check ${check} is already recorded for this family.`);
        });
        submitPreviewOrCommit("preview", [2]);
        submitPreviewOrCommit("commit", [2]).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("1");
            expect(doc.querySelector("#finance-import-overridden")?.textContent)
                .to.include("CSV record 2: Likely Duplicate")
                .and.to.include("CSV record 2: Check number already used by the family");
            readBatchDetails(doc).then((batchDoc) => {
                expect(batchDoc.querySelector('#importBatchNotes [data-reason="includedDuplicateGift"]')?.textContent?.trim()).to.eq("1");
                expect(batchDoc.querySelector('#importBatchNotes [data-reason="includedDuplicateCheck"]')?.textContent?.trim()).to.eq("1");
            });
        });
    });

    it("asks for a fresh confirmation when a matching gift is recorded between preview and commit", () => {
        runImportToPreview([
            "Family Name,Date,Amount,Fund,Check Number,Note",
            "Hart,2022-12-17,61,General Fund,,Changed first",
            "Hart,2022-12-18,62,General Fund,,Changed second",
        ].join("\n")).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("2");
            postGift("Payment", "2022-12-17", 61, "Changed twin");
        });
        submitPreviewOrCommit("commit").then(({ doc, location }) => {
            expect(location).to.not.include("/summary/");
            expect(doc.querySelector('[role="alert"]')?.textContent)
                .to.include("changed since you approved the preview")
                .and.to.include("records to import from 2 to 1");
            expect(docCount(doc, "imported")).to.eq("1");
        });
        readRecords(2, "Changed first").should("be.empty");
        readRecords(2, "Changed second").should("be.empty");
        submitPreviewOrCommit("commit").then(({ doc, location }) => {
            expect(location).to.include("/summary/");
            expect(docCount(doc, "imported")).to.eq("1");
        });
        readRecords(2, "Changed first").should("be.empty");
        readRecords(2, "Changed second").should("have.length", 1);
    });

    it("keeps a row selectable when the gift it matched is deleted between preview and commit", () => {
        postGift("Payment", "2022-12-15", 57, "Vanish first").then((groupKey) => {
            reviewOneRow("Vanish repeat", "", "2022-12-15", 57);
            submitPreviewOrCommit("preview", [2]).then(({ doc }) => {
                expect(docCount(doc, "imported")).to.eq("1");
                deleteGift(groupKey);
            });
        });
        submitPreviewOrCommit("commit", [2]).then(({ doc, location }) => {
            expect(location).to.not.include("/summary/");
            expect(doc.querySelector('[role="alert"]')?.textContent).to.include("changed since you approved the preview");
            expect(doc.querySelector("#finance-duplicates tbody tr")?.textContent)
                .to.include("The record this row was reviewed against is no longer in ChurchCRM.");
            expect(doc.querySelector('#finance-duplicates input[name="include[2]"]')?.hasAttribute("checked")).to.eq(false);
            expect(docCount(doc, "imported")).to.eq("0");
        });
        readRecords(2, "Vanish repeat").should("be.empty");
        submitPreviewOrCommit("preview", [2]).then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("1");
        });
        submitPreviewOrCommit("commit", [2]).then(({ doc, location }) => {
            expect(location).to.include("/summary/");
            expect(docCount(doc, "imported")).to.eq("1");
        });
        readRecords(2, "Vanish repeat").should("have.length", 1);
    });

    it("links a refused commit back to Map funds when the selected fund was removed", () => {
        cy.request("POST", "/finance/api/funds", { name: `Repair Fund ${Date.now() % 100000}`, active: true }).then(({ body }) => {
            const fundId = body.fund.id;
            runImportToPreview(
                ["Family Name,Date,Amount,Fund,Check Number,Note", "Hart,2022-12-19,63,Repair Source,,Repair gift"].join("\n"),
                { fundChoices: { "fund[0]": String(fundId) } },
            ).then(({ doc }) => {
                expect(docCount(doc, "imported")).to.eq("1");
                cy.request("DELETE", `/finance/api/funds/${fundId}`);
            });
        });
        submitPreviewOrCommit("commit").then(({ doc, location }) => {
            expect(doc.querySelector('[role="alert"]')?.textContent).to.include("A selected fund was removed");
            expect(doc.querySelector("#finance-import-repair")?.textContent?.trim()).to.eq("Map funds");
            cy.visit(location);
        });
        cy.get("#finance-import-repair").click();
        cy.wait("@financeImport").its("response.statusCode").should("eq", 303);
        cy.get("#finance-fund-0").should("exist");
        submit("cancel");
    });

    it("reads decimal commas and currency symbols, blanks unknown methods, and skips refunds and zero amounts", () => {
        cy.setSystemConfig("sDecimalSeparator", ",");
        postStep({ action: "cancel" })
            .then(() => postStep({ mode: "Payment" }))
            .then(() =>
                uploadCsvStep([
                    "Family Name;Date;Amount;Fund;Method;Note",
                    "Hart;2022-07-03;R$ 1.234,56;General Fund;Cash;Money Format Gift",
                    "Hart;2022-07-04;25,00 €;General Fund;PayPal;Money Format Gift",
                    "Hart;2022-07-05;£7,5;General Fund;Online;Money Format Gift",
                    "Hart;2022-07-06;-25,00;General Fund;Cash;Money Format Refund",
                    "Hart;2022-07-07;0,00;General Fund;Cash;Money Format Zero",
                ].join("\n")),
            )
            .then(() => readFormState())
            .then(({ doc }) => {
                const defaults = readDefaultMapping(doc);
                expect(defaults.decimal).to.eq(",");
                return postStep({ ...defaults, decimal: "." });
            })
            .then(() => readFormState())
            .then(({ doc }) => {
                expect(doc.querySelector('[role="alert"]')?.textContent).to.include("records cannot be read");
                expect(doc.querySelector("#finance-row-errors")?.textContent)
                    .to.include("CSV record 2")
                    .and.to.include("using . as the decimal separator");
                return postStep({ ...readDefaultMapping(doc), decimal: "," });
            })
            .then(() => postStep({ action: "next" }))
            .then(() => postStep({ "fund[0]": "1" }))
            .then(() => readFormState())
            .then(({ doc }) => {
                expect(docCount(doc, "imported")).to.eq("3");
                expect(docCount(doc, "skipped")).to.eq("2");
                expect(doc.querySelector("#finance-import-skipped")?.textContent)
                    .to.include("CSV record 5: Refund or negative amount")
                    .and.to.include("CSV record 6: Zero amount");
            });

        submitPreviewOrCommit("commit").then(({ doc }) => {
            expect(docCount(doc, "imported")).to.eq("3");
            expect(doc.querySelector("#finance-import-skipped")?.textContent)
                .to.include("CSV record 5: Refund or negative amount")
                .and.to.include("CSV record 6: Zero amount");
            readBatchDetails(doc).then((batchDoc) => {
                const refund = batchDoc.querySelector('#importBatchSkipped [data-reason="refundGift"]');
                const zero = batchDoc.querySelector('#importBatchSkipped [data-reason="zeroGift"]');
                expect(refund?.textContent?.trim()).to.eq("1");
                expect(refund?.previousElementSibling?.textContent?.trim()).to.eq("Refunds and negative amounts");
                expect(zero?.textContent?.trim()).to.eq("1");
                expect(zero?.previousElementSibling?.textContent?.trim()).to.eq("Gifts with a zero amount");
            });
        });

        readRecords(2, "Money Format Gift").then((records) => {
            const byDate = Object.fromEntries(records.map((record) => [record.Date, [Number(record.Amount), record.Method]]));
            expect(byDate).to.deep.equal({
                "2022-07-03": [1234.56, "CASH"],
                "2022-07-04": [25, null],
                "2022-07-05": [7.5, null],
            });
        });
        readRecords(2, "Money Format Refund").should("have.length", 0);
        cy.restoreSystemConfig("sDecimalSeparator", decimalSeparator);
    });

    it("lists every unreadable record at once and imports the rest when they are skipped", () => {
        cy.visit(path);
        upload([
            "Family Name,Date,Amount,Fund,Method,Note",
            "Hart,2022-08-01,15,General Fund,Cash,Unreadable Kept",
            "Hart,2022-13-45,20,General Fund,Cash,Unreadable Date",
            "Hart,2022-08-03,12abc,General Fund,Cash,Unreadable Amount",
            "Hart,2022-08-04,30,General Fund,Cash,Unreadable Kept",
        ].join("\n"));
        submit();
        cy.get('[role="alert"]').should("contain.text", "2 records cannot be read");
        cy.get("#finance-row-errors li").should("have.length", 2);
        cy.get("#finance-row-errors").should("contain.text", "CSV record 3: ").and("contain.text", "CSV record 4: ");
        submit("skip-invalid");
        submit();
        cy.get("#finance-fund-0").select("1");
        submit();
        count("imported", 2);
        count("skipped", 2);
        cy.get("#finance-import-skipped")
            .should("contain.text", "CSV record 3: Could not be read: ")
            .and("contain.text", "CSV record 4: Could not be read: ");
        submit("commit");
        count("imported", 2);
        cy.get("#finance-import-skipped").should("contain.text", "CSV record 4: Could not be read: ");
        cy.get("#finance-import-check").click();
        cy.get('#importBatchSkipped [data-reason="invalidRow"]').should("have.text", "2").prev().should("have.text", "Rows that could not be read");
        readRecords(2, "Unreadable Kept").should("have.length", 2);
    });

    it("refreshes the unreadable-record list before accepting skip after parsing settings change", () => {
        const csv = [
            "Family Name,Date,Amount,Fund,Method,Note",
            "Hart,2022-08-01,15,General Fund,Cash,Skip Refresh Kept",
            "Hart,2022-13-45,20,General Fund,Cash,Skip Refresh Bad Date",
            "Hart,2022-08-03,12.50,General Fund,Cash,Skip Refresh Dot Amount",
        ].join("\n");
        // A retry starts from a clean draft, whatever step an earlier attempt left open.
        postStep({ action: "cancel" })
            .then(() => postStep({ mode: "Payment" }))
            .then(() => uploadCsvStep(csv))
            .then(() => readFormState())
            .then(({ doc }) => postStep({ ...readDefaultMapping(doc), decimal: "." }))
            .then(() => readFormState())
            .then(({ doc }) => {
                const listed = Array.from(doc.querySelectorAll("#finance-row-errors li"), (item) => item.textContent);
                expect(listed).to.have.length(1);
                expect(listed[0]).to.include("CSV record 3: ");
                const token = doc.querySelector('input[name="rowErrorToken"]')?.getAttribute("value");
                expect(token).to.be.a("string").and.not.be.empty;
                // Change the decimal separator while the older list is displayed, then skip with that list's token.
                return postStep({ ...readDefaultMapping(doc), decimal: ",", rowErrorToken: token, action: "skip-invalid" });
            })
            .then(() => readFormState())
            .then(({ doc }) => {
                expect(doc.querySelector('[role="alert"]')?.textContent).to.include("Review the updated list of records that cannot be read before skipping them");
                expect(doc.querySelector("#finance-decimal")?.value).to.eq(",");
                const listed = Array.from(doc.querySelectorAll("#finance-row-errors li"), (item) => item.textContent);
                expect(listed).to.have.length(2);
                expect(listed[0]).to.include("CSV record 3: ");
                expect(listed[1]).to.include("CSV record 4: ").and.to.include("using , as the decimal separator");
                expect(doc.querySelector('button[name="action"][value="skip-invalid"]')).to.not.eq(null);
                expect(doc.querySelector("#finance-import-counts"), "the stale skip does not reach the preview").to.eq(null);
            });

        cy.visit(path);
        cy.get("#finance-row-errors li").should("have.length", 2);
        // Changing a source column in the browser and pressing Skip also shows the refreshed list first.
        cy.get("#finance-map-amount").then(($select) => {
            const note = Array.from($select[0].options).find((option) => option.textContent.startsWith("Note ("));
            cy.get("#finance-map-amount").select(note.value);
        });
        submit("skip-invalid");
        cy.get('[role="alert"]').should("contain.text", "Review the updated list of records that cannot be read before skipping them");
        cy.get("#finance-row-errors li").should("have.length", 3).each(($item) => {
            cy.wrap($item).should("contain.text", "decimal separator");
        });
        submit("skip-invalid");
        cy.get("#finance-row-errors").should("not.exist");
        cy.get('button[name="action"][value="skip-invalid"]').should("not.exist");
        cy.get("#finance-family-counts").should("exist");
        submit("cancel");
        cy.get('input[name="mode"]').should("exist");
    });

    it("rolls back the file and new fund when a row cannot be saved", () => {
        runImportToPreview(
            [
                "Family Name,Date,Amount,Fund,Method,Check Number,Note",
                "Hart,2022-06-01,10,Rollback Fund,Cash,,Rollback Gift",
                "Lewis,2022-06-02,20,Rollback Fund,Cash,9434,Rollback Gift",
            ].join("\n"),
            { fundChoices: { "fund[0]": "create", "fundName[0]": "Rollback Fund" } },
        );
        submitPreviewOrCommit("commit").then(({ doc, location }) => {
            expect(doc.querySelector('[role="alert"]')?.textContent)
                .to.include("No records or funds were imported")
                .and.to.include("CSV record 3");
            expect(docCount(doc, "imported")).to.eq("0");
            expect(docCount(doc, "skipped")).to.eq("2");
            readRecords(2, "Rollback Gift").should("have.length", 0);
            cy.request("/api/donation-funds").its("body.funds").should((funds) => {
                expect(funds.map((fund) => fund.name)).not.to.include("Rollback Fund");
            });
            const summaryPathname = new URL(location).pathname;
            postStep({ action: "cancel" })
                .then(() => readFormState())
                .then(({ doc: listDoc }) => {
                    const savedHref = [...listDoc.querySelectorAll("a[href]")]
                        .map((a) => a.getAttribute("href"))
                        .find((href) => href && href.endsWith(summaryPathname));
                    expect(savedHref).to.be.a("string");
                    return cy.request(originUrl(savedHref));
                })
                .then(({ body }) => {
                    expect(parseHtml(body).querySelector('[role="alert"]')?.textContent).to.include("CSV record 3");
                });
        });
    });

    describe("external ID and overlap matching", () => {
        const givingExternalId = "09600";
        const givingCaseId = `Giving-${Date.now()}`;
        const sharedExternalId = `Shared-${Date.now()}`;
        const malformedShared = `Malformed-${Date.now()}`;
        let givingExternalIdFamily;
        let givingNameFamily;
        let overlapExternalIdFamily;

        before(() => {
            cy.setupAdminSession();
            createFamily("External ID Giving Family", givingExternalId).then((id) => {
                givingExternalIdFamily = id;
            });
            createFamily(givingExternalId, givingCaseId).then((id) => {
                givingNameFamily = id;
            });
            createFamily("Overlap External Family", "9600").then((id) => {
                overlapExternalIdFamily = id;
            });
            createFamily("Shared ID Family One", sharedExternalId);
            createFamily("Shared ID Family Two", sharedExternalId);
            createFamily(malformedShared, `${malformedShared}-own`);
            createFamily("Malformed External Family", malformedShared);
            createFamily("Refresh External Family", "9601");
        });

        it("imports giving by exact External Family ID before envelope number and family name", () => {
        const externalId = givingExternalId;
        const caseSensitiveId = givingCaseId;
        const externalIdFamily = givingExternalIdFamily;
        const nameFamily = givingNameFamily;
        postStep({ action: "cancel" })
            .then(() => postStep({ mode: "Payment" }))
            .then(() =>
                uploadCsvStep([
                    "External Family ID,Date,Amount,Fund,Note",
                    `${externalId},2022-07-01,42.50,General Fund,${externalIdGift}`,
                    `009600,2022-07-02,12.50,General Fund,${envelopeFallbackGift}`,
                    `${caseSensitiveId.toLowerCase()},2022-07-03,15.50,General Fund,Case mismatch`,
                ].join("\n")),
            )
            .then(() => readFormState())
            .then(({ doc }) => postStep(readDefaultMapping(doc)))
            .then(() => readFormState())
            .then(({ doc }) => {
                expect(doc.querySelector("#finance-family-counts")?.textContent?.trim()).to.eq("1 matched, 1 to review, 1 overlapping");
                expect(doc.querySelector("#finance-unmatched")?.textContent).to.include(caseSensitiveId.toLowerCase());
                const overlapRows = doc.querySelectorAll("#finance-overlaps tbody tr");
                expect(overlapRows).to.have.length(1);
                expect(overlapRows[0].textContent)
                    .to.include("External ID Giving Family")
                    .and.to.include("External Family ID")
                    .and.to.include("Hart (2): Envelope Number")
                    .and.to.include(`${externalId} (${nameFamily}): Family Name`);
                expect(doc.querySelector('#finance-overlaps input[name="family[2]"]')?.getAttribute("value")).to.eq(String(externalIdFamily));
                const matchedRows = doc.querySelectorAll("#finance-matched tbody tr");
                expect(matchedRows).to.have.length(1);
                expect(matchedRows[0].textContent).to.include("Hart").and.to.include("Envelope Number");
                return postStep({ action: "skip-unmatched" });
            })
            .then(() => postStep({ "fund[0]": "1" }))
            .then(() => submitPreviewOrCommit("commit"))
            .then(({ doc }) => {
                expect(docCount(doc, "imported")).to.eq("2");
                expect(docCount(doc, "skipped")).to.eq("1");
            });

        readRecords(externalIdFamily, externalIdGift).should("have.length", 1);
        readRecords(2, envelopeFallbackGift).should("have.length", 1);
        readRecords(2, externalIdGift).should("be.empty");
        readRecords(nameFamily, externalIdGift).should("be.empty");
    });

    it("lets the treasurer change or skip an overlapping match", () => {
        const changed = "Overlap changed";
        const skipped = "Overlap skipped";
        const externalIdFamily = overlapExternalIdFamily;
        cy.visit(path);
        cy.get('input[name="mode"][value="Payment"]').check();
        submit();
        cy.get("#finance-import-file").selectFile({
            contents: Cypress.Buffer.from([
                "External Family ID,Date,Amount,Fund,Note",
                `9600,2022-08-01,11,General Fund,${changed}`,
                `9600,2022-08-02,12,General Fund,${skipped}`,
            ].join("\n")),
            fileName: "finance-export.csv",
            mimeType: "text/csv",
        }, { force: true });
        submit();
        cy.get("#finance-help-family").should("contain.text", "only when it is stored as the External Family ID");
        submit();

        cy.get("#finance-overlaps tbody tr").should("have.length", 2);
        // No unmatched rows, so the overlaps are the only rows that need attention.
        cy.get("#finance-family-counts").should("have.text", "0 matched, 0 to review, 2 overlapping");
        cy.get('input[name="family[2]"]').clear().type("2");
        cy.get('button[name="skipRow"][value="3"]').click();
        cy.get('input[name="family[2]"]').should("have.value", "2");
        cy.get('input[name="family[3]"]').should("have.value", "skip");
        submit();
        cy.get("#finance-fund-0").select("1");
        submit();
        count("imported", 1);
        count("skipped", 1);
        submit("commit");
        count("imported", 1);

        readRecords(2, changed).should("have.length", 1);
        readRecords(externalIdFamily, changed).should("be.empty");
        readRecords(externalIdFamily, skipped).should("be.empty");
        readRecords(2, skipped).should("be.empty");
    });

    it("keeps a value shared by two External Family IDs in review", () => {
        const sharedId = sharedExternalId;
        cy.visit(path);
        upload(["External Family ID,Date,Amount,Fund", `${sharedId},2022-08-03,13,General Fund`].join("\n"));
        submit();

        cy.get("#finance-family-counts").should("have.text", "0 matched, 1 to review");
        cy.get("#finance-unmatched").should("contain.text", sharedId);
        cy.get("#finance-matched").should("not.exist");
        submit();
        cy.get('[role="alert"]').should("contain.text", "Choose an existing family or skip CSV record 2");
        submit("cancel");
    });

    it("refuses a malformed family choice and keeps the review editable", () => {
        // One family's name is another family's External Family ID, so that row overlaps.
        const shared = malformedShared;
        cy.visit(path);
        upload([
            "External Family ID,Date,Amount,Fund",
            `${shared},2022-08-05,14,General Fund`,
            `Nobody-${Date.now()},2022-08-06,15,General Fund`,
        ].join("\n"));
        submit();
        cy.get("#finance-overlaps tbody tr").should("have.length", 1);
        cy.get("#finance-unmatched tbody tr").should("have.length", 1);

        // A family choice sent as a list instead of one value, for the overlapping and the unmatched row.
        cy.get('input[name="csrf_token"]').invoke("val").then((csrf) => {
            cy.get('input[name="revision"]').invoke("val").then((revision) => {
                cy.request({
                    method: "POST",
                    url: path,
                    form: true,
                    followRedirect: false,
                    body: { csrf_token: csrf, revision, action: "next", "family[2][]": "2", "family[3][]": "skip" },
                }).its("status").should("eq", 303);
            });
        });

        cy.visit(path);
        cy.get('[role="alert"]').should("contain.text", "Choose an existing family or skip CSV record 2");
        cy.get('#finance-overlaps input[name="family[2]"]').clear().type("2");
        cy.get('#finance-unmatched input[name="family[3]"]').clear().type("skip");
        submit();
        cy.get("#finance-fund-0").should("exist");
        submit("cancel");
    });

    it("refuses a malformed fund choice or name and keeps the fund step editable", () => {
        cy.visit(path);
        upload([
            "Family Name,Date,Amount,Fund",
            "Hart,2022-08-08,17,General Fund",
        ].join("\n"));
        submit();
        submit();
        cy.get("#finance-fund-0").should("exist");

        // A choice sent as a list instead of one value.
        cy.get('input[name="csrf_token"]').invoke("val").then((csrf) => {
            cy.get('input[name="revision"]').invoke("val").then((revision) => {
                cy.request({
                    method: "POST",
                    url: path,
                    form: true,
                    followRedirect: false,
                    body: { csrf_token: csrf, revision, action: "next", "fund[0][]": "1", "fundName[0]": "General Fund" },
                }).its("status").should("eq", 303);
            });
        });

        cy.visit(path);
        cy.get('[role="alert"]').should("contain.text", "Choose an existing fund or create one for each source value");
        cy.get("#finance-fund-0").should("exist");

        // A new fund name sent as a list instead of one value.
        cy.get('input[name="csrf_token"]').invoke("val").then((csrf) => {
            cy.get('input[name="revision"]').invoke("val").then((revision) => {
                cy.request({
                    method: "POST",
                    url: path,
                    form: true,
                    followRedirect: false,
                    body: { csrf_token: csrf, revision, action: "next", "fund[0]": "1", "fundName[0][]": "General Fund" },
                }).its("status").should("eq", 303);
            });
        });

        cy.visit(path);
        cy.get('[role="alert"]').should("contain.text", "Enter a name of 1 to 30 characters");

        // The step still renders, so the import can be completed.
        cy.get("#finance-fund-0").select("1");
        submit();
        submit("cancel");
    });

    it("keeps an explicit skip when the overlapping envelope changes", () => {
        cy.setFamilyEnvelope(2, 9601);
        cy.setupAdminSession();
        cy.visit(path);
        upload([
            "External Family ID,Date,Amount,Fund",
            "9601,2022-08-04,13,General Fund",
        ].join("\n"));
        submit();
        cy.get('#finance-overlaps input[name="family[2]"]').clear().type("skip");

        cy.request("/finance/envelopes").then(({ body }) => {
            cy.request({
                method: "POST",
                url: "/finance/envelopes",
                form: true,
                body: {
                    csrf_token: body.match(/name="csrf_token" value="([^"]+)"/)[1],
                    action: "save",
                    "envelopes[2]": "0",
                },
            });
        });
        submit();
        cy.get('[role="alert"]').should("contain.text", "Family matches changed");
        cy.get('#finance-unmatched input[name="family[2]"]').should("have.value", "skip");
        submit();
        submit();
        count("imported", 0);
        count("skipped", 1);
        submit("cancel");
    });
    });

    it("does not give SimpleChurchCRM instructions on the upload step", () => {
        cy.visit(path);
        for (const mode of ["Payment", "Pledge", "both"]) {
            cy.get(`input[name="mode"][value="${mode}"]`).check();
            submit();
            cy.get("#finance-import-file").should("exist");
            cy.get("#import-source").should("exist");
            cy.get("body").should("not.contain.text", "SimpleChurchCRM");
            if (mode === "both") {
                cy.contains("add a column with Payment or Pledge on each row").should("be.visible");
            }
            submit("back");
        }
    });

    it("states the size limit and names size when a file is too big", () => {
        cy.visit(path);
        cy.get('input[name="mode"][value="Payment"]').check();
        submit();
        cy.get("#finance-upload-limit").should("contain", "MB or less");
        cy.get("#finance-import-file").invoke("attr", "data-max-bytes").then((max) => {
            const oversized = { contents: Cypress.Buffer.alloc(Number(max) + 1, "a"), fileName: "big.csv", mimeType: "text/csv" };
            cy.get("#finance-import-file").selectFile(oversized, { force: true });
            cy.get("#finance-file-too-large").should("be.visible").and("contain", "File size exceeds the server limit of");
            cy.get("#finance-import-file").should("have.value", "");
            cy.get("#finance-import-file").selectFile({ contents: Cypress.Buffer.from("Family Name,Amount\n"), fileName: "small.csv" }, { action: "drag-drop", force: true });
            cy.get("#finance-file-too-large").should("not.be.visible");
            cy.get("#finance-import-file").selectFile(oversized, { action: "drag-drop", force: true });
            cy.get("#finance-file-too-large").should("be.visible");

            // The server refuses it too when the browser does not check.
            cy.get("#finance-import-file").invoke("removeAttr", "data-max-bytes").selectFile(oversized, { force: true });
            submit();
            cy.get(".alert-danger:not(#finance-file-too-large)").should("contain", "File size exceeds the server limit of");
        });

        submit("cancel");
    });

    it("keeps the upload step when a replacement file is too big", () => {
        cy.visit(path);
        upload("Family Name,Date,Amount\nHart,2022-07-03,10\n");
        submit("back");
        cy.get("#finance-import-file").should("not.have.attr", "required");
        cy.get("#finance-import-file").invoke("attr", "data-max-bytes").then((max) => {
            cy.get("#finance-import-file").selectFile({ contents: Cypress.Buffer.alloc(Number(max) + 1, "a"), fileName: "big.csv" }, { force: true });
        });
        cy.get('button[name="action"][value="next"]').click();
        cy.get("#finance-import-file").should("match", ":invalid");
        cy.get("#finance-file-too-large").should("be.visible");
        cy.get("#finance-import-file").selectFile({ contents: Cypress.Buffer.from("Family Name,Date,Amount\nHart,2022-07-04,12\n"), fileName: "small.csv" }, { force: true });
        cy.get("#finance-import-file").should("match", ":valid");

        submit("cancel");
    });

    describe("fiscal year totals", () => {
        let originalMonth;

        before(() => {
            cy.setupAdminSession();
            cy.getSystemConfig("iFYMonth").then((value) => {
                originalMonth = value;
            });
            cy.setSystemConfig("iFYMonth", 7);
        });

        after(() => {
            cy.setupAdminSession();
            cy.restoreSystemConfig("iFYMonth", originalMonth);
        });

        it("shows July fiscal-year totals beside the calendar-year totals", () => {
            // July fiscal year: 2022-03-15 is 2021/22; 2022-08-01 and 2023-01-15 are 2022/23.
            const note = "Fiscal year split";
            const findRowText = (doc, tableSelector, label) => {
                const row = [...doc.querySelectorAll(`${tableSelector} tr`)].find((tr) => tr.textContent?.includes(label));
                expect(row !== undefined, `${tableSelector} row ${label}`).to.be.true;
                return row.textContent || "";
            };
            runImportToPreview(
                [
                    "Family Name,Date,Amount,Fund,Method,Note",
                    `Hart,2022-03-15,100.10,General Fund,Cash,${note}`,
                    `Hart,2022-08-01,40.20,General Fund,Cash,${note}`,
                    `Hart,2023-01-15,25.30,General Fund,Cash,${note}`,
                    `Nobody Fiscal,2024-02-01,999.99,General Fund,Cash,${note}`,
                ].join("\n"),
                { familyAction: "skip-unmatched" },
            ).then(({ doc }) => {
                expect(docCount(doc, "matched")).to.eq("3");
                expect(docCount(doc, "unmatched")).to.eq("1");
                expect(docCount(doc, "imported")).to.eq("3");
                const headings = [...doc.querySelectorAll("h3")].map((h) => h.textContent?.trim());
                expect(headings).to.include("Totals by Fiscal Year").and.to.include("Totals by Calendar Year");
                expect(findRowText(doc, '[data-totals="byYear"]', "2022")).to.include("140.30");
                expect(findRowText(doc, '[data-totals="byYear"]', "2023")).to.include("25.30");
                expect(findRowText(doc, '[data-totals="byFiscalYear"]', "2021/22")).to.include("100.10").and.to.include("Giving History");
                expect(findRowText(doc, '[data-totals="byFiscalYear"]', "2022/23")).to.include("65.50").and.to.include("Giving History");
                expect(doc.querySelector('[data-totals="byYear"]')?.textContent).to.not.include("999.99");
                expect(doc.querySelector('[data-totals="byFiscalYear"]')?.textContent).to.not.include("999.99");
            });

            submitPreviewOrCommit("commit").then(({ doc }) => {
                expect(docCount(doc, "imported")).to.eq("3");
                expect(findRowText(doc, '[data-totals="byYear"]', "2022")).to.include("140.30");
                expect(findRowText(doc, '[data-totals="byFiscalYear"]', "2021/22")).to.include("100.10");
                expect(findRowText(doc, '[data-totals="byFiscalYear"]', "2022/23")).to.include("65.50");
            });
            readRecords(2, note).should("have.length", 3);
        });
    });
});
