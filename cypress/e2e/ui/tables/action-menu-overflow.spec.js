/// <reference types="cypress" />

/**
 * Regression tests: action-menu dropdowns must not be clipped by overflow
 * containers wrapping tables.
 *
 * Root cause: Bootstrap's .table-responsive sets overflow-x:auto. The CSS
 * Overflow spec forces overflow-y to auto when overflow-x is auto/scroll,
 * clipping absolutely-positioned dropdown menus.
 *
 * Fix: replace each affected .table-responsive wrapper with
 * `<div class="table-clip-x">`.
 * `overflow-x: clip` is exempt from the coercion rule (only auto/scroll
 * trigger it), so overflow-y stays truly visible and the dropdown escapes.
 *
 * GitHub: https://github.com/ChurchCRM/CRM/issues/9373
 *
 * Scenarios covered:
 *   1. Family View  - Key People member table (inline-styled wrapper inside card-body)
 *   2. Family View  - Pledges and Payments DataTable (inline-styled wrapper, direct card child)
 *   3. Person View  - Group Assignments list-group (card-body context, no table wrapper)
 *
 * Each scenario is tested at three representative viewport widths.
 */

const VIEWPORTS = [
  { label: "375px mobile",   width: 375,  height: 812  },
  { label: "768px tablet",   width: 768,  height: 1024 },
  { label: "1920px desktop", width: 1920, height: 1080 },
];

/**
 * Open a dropdown trigger and assert the resulting menu is fully visible.
 * For Scenarios 1 & 2, also pass `containerFinder` to verify the container's
 * computed overflow-x/overflow-y — the authoritative check that the clipping
 * fix is in place.
 *
 * @param {string}   triggerSelector - CSS selector for the dropdown toggle button
 * @param {string}   context         - Human-readable label for failure messages
 * @param {Function} [containerFinder] - Optional: receives the Cypress chain after
 *   the menu opens and should assert computed overflow on the fixed container.
 */
function assertDropdownVisible(triggerSelector, context, containerFinder) {
  cy.get(triggerSelector, { timeout: 10000 })
    .first()
    .as("trigger")
    .click({ scrollBehavior: "center" });

  cy.get(".dropdown-menu.show:not(.navbar-vertical .dropdown-menu)")
    .as("menu")
    .should("be.visible");

  // If a container assertion is provided, run it while the dropdown is open.
  if (containerFinder) {
    cy.get("@menu").should("not.have.class", "dropdown-menu-fixed");
    containerFinder(context);
  }

  // Items inside the menu must be accessible — Bootstrap disables <a> items
  // via the .disabled CSS class (not the HTML disabled attribute, which is
  // invalid on anchors and always passes should("not.be.disabled")).
  cy.get("@menu")
    .find(".dropdown-item")
    .first()
    .should("not.have.class", "disabled");

  // Close the menu before next iteration to avoid state leakage.
  cy.get("@trigger").click({ scrollBehavior: "center" });
}

/**
 * Assert that the wrapper immediately surrounding the open dropdown has the
 * expected computed overflow values set by the per-wrapper fix.
 * Finds the closest `.table-clip-x` ancestor.
 *
 * @param {string} context - Label for assertion messages
 */
function assertContainerOverflow(context) {
  cy.get(".dropdown-menu.show:not(.navbar-vertical .dropdown-menu)")
    .closest(".table-clip-x")
    .then(($el) => {
      // Use ownerDocument.defaultView rather than window — window in a .then()
      // callback is the spec-runner frame, not the AUT. In Firefox this returns
      // an empty CSSStyleDeclaration; ownerDocument.defaultView always returns
      // the correct window for the element being inspected.
      const styles = $el[0].ownerDocument.defaultView.getComputedStyle($el[0]);
      expect(
        styles.overflowX,
        `[${context}] container overflow-x`,
      ).to.equal("clip");
      expect(
        styles.overflowY,
        `[${context}] container overflow-y`,
      ).to.equal("visible");
    });
}

// ── Scenario 1: Family View — Key People member-table row dropdown ────────────
// Family 1 is seeded with multiple members; their rows each carry a
// .btn[data-bs-toggle='dropdown'] ellipsis trigger inside a wrapper fixed with
// `.table-clip-x` (`overflow-x: clip; overflow-y: visible`).
//
// The 5-column table is wider than 375px. Scenario 2 covers table dropdowns at
// tablet and phone widths; this scenario covers the Key People table at desktop.
const SCENARIO1_VIEWPORTS = VIEWPORTS.filter(({ width }) => width === 1920);

describe("Scenario 1 — Family View member table dropdown", () => {
  beforeEach(() => cy.setupStandardSession());

  SCENARIO1_VIEWPORTS.forEach(({ label, width, height }) => {
    it(`[${label}] dropdown escapes table wrapper; container overflow is clip/visible`, () => {
      cy.viewport(width, height);
      cy.visit("/people/family/1");

      // Wait for the family members card-table to be present
      cy.get(".card-table", { timeout: 10000 }).should("exist");

      assertDropdownVisible(
        ".card-table [data-bs-toggle='dropdown']",
        `family member table @ ${label}`,
        assertContainerOverflow,
      );
    });
  });

  // At phone width .card-body scrolls sideways, so the menu is position:fixed.
  // It must stay the width of its items and sit on the button.
  it("[375px mobile] row menu stays on its button inside the scrolling card", () => {
    cy.viewport(375, 812);
    cy.visit("/people/family/1");
    cy.get(".card-table", { timeout: 10000 }).should("exist");

    cy.get(".card-table [data-bs-toggle='dropdown']")
      .first()
      .click({ scrollBehavior: "center" })
      .should(($button) => {
        const button = $button[0].getBoundingClientRect();
        const menu = $button[0].parentElement.querySelector(".dropdown-menu");
        expect(menu.classList.contains("show"), "menu is open").to.equal(true);
        const rect = menu.getBoundingClientRect();
        expect(rect.width, "menu width").to.be.within(80, 320);
        expect(rect.right, "menu stays with its button").to.be.closeTo(button.right, 16);
        expect(rect.left, "menu left edge").to.be.at.least(0);
        expect(rect.right, "menu right edge").to.be.at.most(375);
      });
  });
});

// ── Scenario 2: Family View — Pledges and Payments DataTable row dropdown ─────
// The pledges table (#pledge-payment-v2-table) sits in a wrapper fixed with
// `.table-clip-x` (direct child of .card). Uses the admin session (finance settings already
// true in seed) with real seed data. The default FY filter hides all seed
// pledges (2018 data), so we click "All Time" first to expose rows.
describe("Scenario 2 — Family View pledges DataTable dropdown", () => {
  beforeEach(() => cy.setupAdminSession());

  VIEWPORTS.forEach(({ label, width, height }) => {
    it(`[${label}] dropdown escapes table wrapper; container overflow is clip/visible`, () => {
      cy.viewport(width, height);

      // Intercept the DataTable AJAX before visiting so we can wait for
      // it to complete. Without this wait, the pill click fires while the
      // initial ?fyid=30 request is still in-flight; DataTables may drop
      // or defer ajax.url().load() calls made during an active request,
      // so the All-Time reload never fires and the row assertion times out.
      cy.intercept("GET", "**/api/payments/family/1/list*fyid=*").as("pledgeInit");
      cy.visit("/people/family/1#giving-history");

      // Wait for the initial DataTable AJAX (fyid=30, returns empty) to
      // complete before clicking the pill. The wrapper also confirms init.
      cy.wait("@pledgeInit");
      cy.get("#pledge-payment-v2-table_wrapper").should("exist");

      // Re-arm the intercept for the All-Time reload.
      cy.intercept("GET", "**/api/payments/family/1/list*fyid=*").as("pledgeAllTime");

      // Seed pledges for family 1 are from 2018; the default FY filter hides them.
      // Click "All Time" to remove the filter and reveal all rows.
      cy.get(".pledge-fy-pill[data-fy='0']").click();

      // Wait for the All-Time AJAX to complete so DataTables has rendered rows.
      cy.wait("@pledgeAllTime");

      // Wait for actual data rows (not the DataTables "No data available" empty row).
      cy.get("#pledge-payment-v2-table tbody tr:not(.dataTables_empty)")
        .should("have.length.at.least", 1);

      assertDropdownVisible(
        "#pledge-payment-v2-table [data-bs-toggle='dropdown']",
        `pledges DataTable @ ${label}`,
        assertContainerOverflow,
      );
    });
  });
});

// ── Scenario 3: Person View — Group Assignments list-group row dropdown ───────
// The group assignments list is inside a .card-body (not a fixed wrapper).
// Uses API setup to ensure person 2 is a member of group 9 ("Church Board").
describe("Scenario 3 — Person View group assignments dropdown", () => {
  const personId    = 2;
  const testGroupId = 9; // "Church Board" — always present in seed data

  beforeEach(() => {
    // Ensure membership via admin API before opening a browser session.
    // addperson is idempotent: returns 200 whether already a member or not.
    cy.makePrivateAdminAPICall(
      "POST",
      `/api/groups/${testGroupId}/addperson/${personId}`,
      { RoleID: 1 },
      [200],
    );
    cy.setupStandardSession();
  });

  VIEWPORTS.forEach(({ label, width, height }) => {
    it(`[${label}] dropdown is visible and items are clickable`, () => {
      cy.viewport(width, height);
      cy.visit(`/people/view/${personId}`);

      // Activate the Groups tab
      cy.get("#nav-item-groups").click();
      cy.get("#groups").should("be.visible");

      // Wait for the Church Board row to be rendered
      cy.get("#groups .list-group-item", { timeout: 10000 })
        .contains("Church Board")
        .should("exist");

      // No container overflow check for Scenario 3 — the group-assignments
      // list-group is inside a .card-body (not a fixed wrapper from this PR).
      assertDropdownVisible(
        "#groups .list-group-item [data-bs-toggle='dropdown']",
        `group assignments @ ${label}`,
      );
    });
  });
});

describe("Sidebar submenu keeps its layout when clicked open", () => {
  beforeEach(() => cy.setupAdminSession());

  it("stays in the page flow at full sidebar width", () => {
    // Short enough that the sidebar scrolls, which makes it a clipping ancestor.
    cy.viewport(1440, 600);
    cy.visit("/groups/sundayschool/dashboard");
    cy.contains("#sidebar .nav-link.dropdown-toggle", "Groups")
      .click()
      .should(($toggle) => {
        const menu = $toggle[0].nextElementSibling;
        expect(menu.classList.contains("show"), "menu is open").to.equal(true);
        expect(menu.classList.contains("dropdown-menu-fixed")).to.equal(false);
        expect(menu.offsetWidth, "menu width").to.equal($toggle[0].offsetWidth);
      });
  });
});

describe("Round avatars have no fill behind the image", () => {
  beforeEach(() => cy.setupAdminSession());

  it("keeps the image and its wrapper transparent", () => {
    cy.visit("/groups/sundayschool/class/1");
    cy.get(".avatar img.loaded").first().should("have.css", "background-color", "rgba(0, 0, 0, 0)");
    cy.get(".avatar img.loaded").first().parent().should("have.css", "background-color", "rgba(0, 0, 0, 0)");
  });
});

describe("A loading avatar does not paint the person's name", () => {
  beforeEach(() => cy.setupAdminSession());

  it("hides the alt text until the image arrives", () => {
    cy.intercept("GET", "**/api/person/*/avatar", (req) => {
      req.on("response", (res) => res.setDelay(3000));
    });
    cy.visit("/groups/sundayschool/class/1");
    cy.get(".avatar img[data-image-entity-type]")
      .first()
      .should("have.attr", "alt")
      .and("not.be.empty");
    cy.get(".avatar img[data-image-entity-type]").first().should("have.css", "font-size", "0px");
    cy.get(".avatar img[data-image-entity-type]").first().should("have.css", "content").and("include", "data:image/gif");
  });
});
