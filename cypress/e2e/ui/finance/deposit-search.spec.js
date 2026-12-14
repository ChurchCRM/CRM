/// <reference types="cypress" />

/**
 * E2E tests for the /finance/deposit/search MVC page (#9379).
 *
 * Coverage:
 *  1. Page load + search form submit with date range → DataTable updates, URL has filter params
 *  2. Select All checkbox → export buttons enable/disable with selected count
 *  3. CSV export via bulk endpoint → verify headers, sample row values, no formula-injection
 *     trigger chars at the START of fields (CsvExporter prepends a tab to =,-,+,@ values)
 *
 * Note on CSV formula-injection safety:
 *   CsvExporter prepends \t (tab) to values starting with =, -, +, @.
 *   Tests must assert that exported fields do NOT start with those trigger chars,
 *   NOT that they start with a tab — both representations are safe.
 *
 * Note on test isolation (#9728):
 *   Cypress runs with testIsolation enabled, so the page is reset between tests.
 *   Every test that touches the DOM must therefore establish the session AND visit
 *   the page in `beforeEach` — a one-shot `before` hook leaves every test after the
 *   first looking at a blank page.
 */

const DEPOSIT_SEARCH_URL = "/finance/deposit/search";
const FORMULA_TRIGGERS = /^[=\-+@]/;
// deposit_dep id 1 is seeded with payments by cypress/data/seed.sql
const SEEDED_DEPOSIT_ID = 1;

// ---------------------------------------------------------------------------
// 1. Page load & search form
// ---------------------------------------------------------------------------

describe("Deposit Search: page load and search form", () => {
  beforeEach(() => {
    cy.setupAdminSession();
    // Visit with ?fyid=0 (All Time) so the server-rendered table includes the
    // seed deposits from 2018 (FY22). Without this the page defaults to the
    // current fiscal year, which has no seed data and leaves the table empty.
    cy.visit(`${DEPOSIT_SEARCH_URL}?fyid=0`);
  });

  it("submits a date range and restores it into the search form", () => {
    cy.get("#depositFiltersToggle").click();
    cy.get("#dateStart").clear().type("2020-01-01");
    cy.get("#dateEnd").clear().type("2099-12-31");
    cy.get("#depositFilterForm").submit();

    cy.url().should("include", "dateStart=2020-01-01");
    cy.url().should("include", "dateEnd=2099-12-31");
    cy.get("#depositSearchForm").should("not.be.visible");
    cy.get("#depositFilterSummary").should("contain.text", "From Date: 2020-01-01");
    cy.get("#dateStart").should("have.value", "2020-01-01");
    cy.get("#dateEnd").should("have.value", "2099-12-31");
  });

  it("clears the date range when the treasurer switches fiscal year", () => {
    cy.visit(DEPOSIT_SEARCH_URL + "?fyid=22");
    cy.get("#depositFiltersToggle").click();
    cy.get("#depositId").type(String(SEEDED_DEPOSIT_ID));
    cy.get("#dateStart").type("2090-01-01");
    cy.get("#dateEnd").type("2099-12-31");
    cy.get("#deposit-slip-fyid").select("0");

    cy.location("search").should("include", "fyid=0");
    cy.get("#dateStart").should("have.value", "");
    cy.get("#dateEnd").should("have.value", "");
    cy.get(`#depositsTable tbody tr[data-deposit-id="${SEEDED_DEPOSIT_ID}"]`).should("be.visible");
  });

  it("filters by deposit ID", () => {
    cy.get("#depositFiltersToggle").click();
    cy.get("#depositId").clear().type(String(SEEDED_DEPOSIT_ID));
    cy.get("#depositFilterForm").submit();

    cy.url().should("include", `depositId=${SEEDED_DEPOSIT_ID}`);
    // The submit reloads the page, so wait for DataTables to re-initialise
    // before counting rows.
    cy.get("#depositsTable_wrapper").should("exist");
    cy.get("#depositsTable tbody tr[data-deposit-id]")
      .should("have.length", 1)
      .and("have.attr", "data-deposit-id", String(SEEDED_DEPOSIT_ID));
    cy.get("#depositsTable thead").should("not.contain.text", "Teller");
    cy.get("#depositsTable tbody tr[data-deposit-id] td").should("have.length", 8);
  });

  it("finds and opens an open deposit, then exports several selected deposits", () => {
    cy.viewport(1440, 900);
    cy.get("#deposit-slip-fyid").should("be.visible");
    cy.get("#depositSearchForm").should("not.be.visible");
    cy.get("#depositsTable_wrapper input[type=search]").should("not.exist");
    cy.get("#btnSelectAll").should("not.exist");
    cy.get("#depositsTable tbody tr[data-deposit-id]").first().should(($row) => {
      expect($row[0].getBoundingClientRect().bottom).to.be.lessThan(900);
    });

    cy.get("#depositFiltersToggle").click();
    cy.get("#closed").select("0");
    cy.get("#depositFilterForm").submit();
    cy.get("#depositFilterSummary").should("contain.text", "Status: Open");
    const depositLinks = "#depositsTable_wrapper tbody tr[data-deposit-id] td:nth-child(2) a";
    cy.get(depositLinks).first().invoke("text").then((depositId) => {
      cy.contains(depositLinks, new RegExp(`^${depositId}$`)).click();
      cy.location("pathname").should("match", new RegExp(`/finance/deposit/${depositId}$`));
    });
    cy.go("back");

    const seededRow = `[data-deposit-id="${SEEDED_DEPOSIT_ID}"]`;
    cy.get("#depositsTable_wrapper .dt-length select").select("-1");
    cy.get(`#depositsTable tbody .row-select${seededRow}`).check();
    cy.get("#depositsTable tbody .row-select").not(seededRow).first().check();
    cy.get("#selectedCount").should("contain.text", "2 rows selected");
    cy.get("#depositsTable tbody .row-select:checked").then(($selected) => {
      const ids = [...$selected].map((row) => row.dataset.depositId).sort();
      cy.intercept("GET", "**/api/deposits/csv?*").as("export");
      cy.get("#btnExportCSV").click();
      cy.wait("@export").then(({ request, response }) => {
        expect(response.statusCode).to.eq(200);
        expect(new URL(request.url).searchParams.get("ids").split(",").sort()).to.deep.equal(ids);
        const filename = response.headers["content-disposition"].split("filename=")[1].replaceAll('"', "");
        cy.readFile(`${Cypress.config("downloadsFolder")}/${filename}`).should("include", "Deposit");
      });
    });
  });

  it("clears filters when Clear button is clicked", () => {
    cy.visit(`${DEPOSIT_SEARCH_URL}?dateStart=2020-01-01&dateEnd=2099-12-31`);
    cy.get("#depositFiltersToggle").click();
    cy.get("#depositFilterForm").contains("a", "Clear").click();
    cy.url().should("not.include", "dateStart");
    cy.url().should("not.include", "dateEnd");
  });
});

// ---------------------------------------------------------------------------
// 2. Row selection & export button state
// ---------------------------------------------------------------------------

describe("Deposit Search: row selection and export buttons", () => {
  beforeEach(() => {
    cy.setupAdminSession();
    // ?fyid=0 (All Time) ensures seed deposits from 2018 appear in the table.
    cy.visit(`${DEPOSIT_SEARCH_URL}?fyid=0`);
    // The selection handlers are bound after DataTables initialises.
    cy.get("#depositsTable_wrapper").should("exist");
    cy.get("#depositsTable tbody .row-select").should("have.length.greaterThan", 0);
  });

  it("Select All checkbox enables export buttons and shows the selected count", () => {
    cy.get("#selectAllCheckbox").check();

    cy.get("#btnExportCSV").should("not.be.disabled");
    cy.get("#btnExportOFX").should("not.be.disabled");
    cy.get("#btnExportPDF").should("not.be.disabled");
    cy.get("#selectedCount").should("be.visible").and("contain.text", "selected");
  });

  it("unchecking Select All disables export buttons", () => {
    cy.get("#selectAllCheckbox").check();
    cy.get("#btnExportCSV").should("not.be.disabled");

    cy.get("#selectAllCheckbox").uncheck();
    cy.get("#btnExportCSV").should("be.disabled");
    cy.get("#btnExportOFX").should("be.disabled");
    cy.get("#btnExportPDF").should("be.disabled");
    cy.get("#selectedCount").should("not.be.visible");
  });

  it("checking an individual row enables the delete and export buttons", () => {
    cy.get("#depositsTable tbody .row-select").first().check();
    cy.get("#btnDeleteSelected").should("not.be.disabled");
    cy.get("#btnExportCSV").should("not.be.disabled");
  });
});

// ---------------------------------------------------------------------------
// 3. CSV export — RFC 4180-compliant and formula-injection-safe
// ---------------------------------------------------------------------------

describe("Deposit Search: CSV export quality (bulk endpoint)", () => {
  beforeEach(() => {
    cy.setupAdminSession();
  });

  it("GET /api/deposits/csv returns a valid CSV with correct headers", () => {
    cy.request({
      method: "GET",
      url: `/api/deposits/csv?ids=${SEEDED_DEPOSIT_ID}`,
      headers: { Accept: "text/csv" },
      // Let the assertion below be the failure point ("expected 404 to equal
      // 200") instead of cy.request() throwing first with no diagnostic.
      failOnStatusCode: false,
    }).then((res) => {
      expect(res.status).to.eq(200);
      expect(res.headers["content-type"]).to.match(/text\/csv/i);
      expect(res.headers["content-disposition"]).to.match(/attachment/i);

      const lines = res.body.trim().split(/\r?\n/);
      expect(lines.length).to.be.gte(2, "should have a header row and at least one data row");

      const headerFields = lines[0].split(",");
      // The first header field should be 'Deposit ID' (possibly quoted by League CSV)
      const firstHeader = headerFields[0].replace(/^"(.+)"$/, "$1");
      expect(firstHeader).to.include("Deposit ID");
    });
  });

  it("CSV fields do not start with formula-injection trigger characters (=, -, +, @)", () => {
    cy.request({
      method: "GET",
      url: `/api/deposits/csv?ids=${SEEDED_DEPOSIT_ID}`,
      headers: { Accept: "text/csv" },
      // Let the assertion below be the failure point ("expected 404 to equal
      // 200") instead of cy.request() throwing first with no diagnostic.
      failOnStatusCode: false,
    }).then((res) => {
      expect(res.status).to.eq(200);

      /**
       * RFC 4180 quoted-field-aware row parser.
       * Handles quoted fields that contain commas or escaped double-quotes
       * (e.g. `"=HYPERLINK(evil),extra"` must be treated as ONE field, not two).
       * A naive split(",") would split that example and silently miss the
       * formula-injection trigger in the full field value.
       */
      function parseCsvRow(line) {
        const fields = [];
        let i = 0;
        while (i < line.length) {
          if (line[i] === '"') {
            // Quoted field — scan to the closing quote, collapsing "" → "
            let field = "";
            i++;
            while (i < line.length) {
              if (line[i] === '"' && i + 1 < line.length && line[i + 1] === '"') {
                field += '"';
                i += 2;
              } else if (line[i] === '"') {
                i++;
                break;
              } else {
                field += line[i++];
              }
            }
            fields.push(field);
            if (line[i] === ",") i++;
          } else {
            // Unquoted field — everything up to the next comma (or EOL)
            const end = line.indexOf(",", i);
            if (end === -1) {
              fields.push(line.slice(i));
              break;
            }
            fields.push(line.slice(i, end));
            i = end + 1;
          }
        }
        return fields;
      }

      const lines = res.body.trim().split(/\r?\n/);
      expect(lines.length).to.be.gte(2, "should have at least one data row to inspect");

      // Check data rows (skip header row at index 0)
      lines.slice(1).forEach((line, rowIdx) => {
        const fields = parseCsvRow(line);
        fields.forEach((value, colIdx) => {
          // CsvExporter prepends \t to formula triggers, so an unescaped
          // trigger at position 0 would be a regression.
          expect(FORMULA_TRIGGERS.test(value)).to.eq(
            false,
            `Row ${rowIdx + 2}, col ${colIdx + 1} starts with a formula trigger: "${value}"`,
          );
        });
      });
    });
  });
});

// ---------------------------------------------------------------------------
// 4. Authorization — non-finance user is blocked
// ---------------------------------------------------------------------------
