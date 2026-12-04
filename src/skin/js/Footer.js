// i18next initialization is now handled by locale-loader.js

// Alias jQuery from global scope — churchcrm.min.js sets window.jQuery in <head>
var $ = window.jQuery;

if (!$) {
  console.warn("[Footer.js] jQuery not available. DOM functions will be deferred.");
}

function runTimerJobs() {
  window.CRM.APIRequest?.({
    method: "POST",
    path: "background/timerjobs",
    suppressErrorDialog: true,
  });
}

function loadEventCounters() {
  const birthdays = document.getElementById("BirthdateNumber");
  const anniversaries = document.getElementById("AnniversaryNumber");
  const events = document.getElementById("EventsNumber");
  if (!birthdays && !anniversaries && !events) return;
  // Pass the browser's local date so the counter matches the calendar's "today" cell.
  // FullCalendar highlights today using the browser local date, not the server timezone.
  const today = new Date().toLocaleDateString("en-CA"); // yields YYYY-MM-DD
  window.CRM.APIRequest({
    method: "GET",
    path: "calendar/events-counters?date=" + today,
    suppressErrorDialog: true,
  }).done((data) => {
    if (birthdays) birthdays.innerText = data.Birthdays;
    if (anniversaries) anniversaries.innerText = data.Anniversaries;
    if (events) events.innerText = data.Events;
  });
}

function loadOpenDepositCount() {
  const el = document.getElementById("openDeposits");
  if (!el) return; // Finance menu not present for this user
  window.CRM.APIRequest({
    method: "GET",
    path: "deposits/open-count",
    suppressErrorDialog: true,
  }).done((data) => {
    el.innerText = data.count;
  });
}

function loadSelfRegisterPendingCount() {
  const badge = document.getElementById("selfRegisterPending");
  const dashboardCount = document.getElementById("selfRegisterDashboardCount");
  if (!badge && !dashboardCount) return;
  window.CRM.APIRequest({
    method: "GET",
    path: "persons/self-register/count",
    suppressErrorDialog: true,
  }).done((data) => {
    if (badge) {
      badge.innerText = data.count;
      badge.classList.toggle("d-none", !data.count);
    }
    if (dashboardCount) dashboardCount.innerText = data.count;
  });
}

function loadFundraiserCount() {
  const el = document.getElementById("activeFundraisers");
  if (!el) return; // Fundraiser menu badge not present for this user (feature disabled or no permission)
  window.CRM.APIRequest({
    method: "GET",
    path: "fundraisers/active-count",
    suppressErrorDialog: true,
  }).done((data) => {
    el.innerText = data.count;
  });
}

// Wait for both DOM ready AND locales loaded before initializing
function initializeApp() {
  // Guard against jQuery not being available
  if (!window.jQuery) {
    console.error("[Footer.js] Cannot initialize app - jQuery not loaded");
    // Retry after a short delay
    setTimeout(initializeApp, 500);
    return;
  }

  // Re-assign $ in case it was loaded after this script
  const $ = window.jQuery;
  (() => {
    var input = document.getElementById("globalSearch");
    var dropdown = document.getElementById("globalSearchDropdown");
    if (!input || !dropdown) return;

    var debounceTimer = null;
    var currentItems = [];
    var highlighted = -1;

    var groupIcons = {
      Persons: "fa-user",
      Families: "fa-house",
      Groups: "fa-users",
      Addresses: "fa-map-pin",
      "Finance Deposits": "fa-building",
      "Finance Payments": "fa-credit-card",
      "Calendar Events": "fa-calendar",
    };

    function showDropdown() {
      dropdown.style.display = "block";
    }
    function hideDropdown() {
      dropdown.style.display = "none";
      highlighted = -1;
    }

    function setHighlight(idx) {
      var items = dropdown.querySelectorAll(".dropdown-item[data-idx]");
      items.forEach((el) => {
        el.classList.remove("active");
      });
      highlighted = Math.max(-1, Math.min(idx, currentItems.length - 1));
      if (highlighted >= 0 && items[highlighted]) {
        items[highlighted].classList.add("active");
        items[highlighted].scrollIntoView({ block: "nearest" });
      }
    }

    function render(groups) {
      currentItems = [];
      var html = "";

      if (!groups || groups.length === 0) {
        html = '<div class="dropdown-item disabled text-secondary">' + i18next.t("No results found") + "</div>";
        dropdown.innerHTML = html;
        showDropdown();
        return;
      }

      groups.forEach((group) => {
        // group.text is "Persons (5)" — strip the count suffix for icon lookup
        var baseName = group.text.split("(")[0].trim();
        var icon = groupIcons[baseName] || "fa-search";
        html +=
          '<div class="dropdown-header d-flex align-items-center">' +
          '<i class="fa-solid ' +
          icon +
          ' me-1"></i> ' +
          window.CRM.escapeHtml(group.text) +
          "</div>";
        (group.children || []).forEach((item) => {
          var idx = currentItems.length;
          currentItems.push(item);
          html +=
            '<a href="' +
            window.CRM.escapeHtml(item.uri) +
            '" class="dropdown-item" data-idx="' +
            idx +
            '">' +
            window.CRM.escapeHtml(item.text) +
            "</a>";
        });
      });

      var term = encodeURIComponent(input.value);
      html +=
        '<div class="dropdown-divider"></div>' +
        '<a href="' +
        window.CRM.root +
        "/v2/search?q=" +
        term +
        '" class="dropdown-item">' +
        '<i class="fa-solid fa-arrow-right me-1"></i>' +
        i18next.t("View all results") +
        "</a>";

      dropdown.innerHTML = html;
      showDropdown();
      highlighted = -1;
    }

    function doSearch(term) {
      if (term.length < 2) {
        hideDropdown();
        return;
      }
      clearTimeout(debounceTimer);
      debounceTimer = setTimeout(() => {
        fetch(window.CRM.root + "/api/search/" + encodeURIComponent(term))
          .then((r) => r.json())
          .then((data) => {
            render(data);
          })
          .catch(() => {
            hideDropdown();
          });
      }, 250);
    }

    input.addEventListener("input", function () {
      doSearch(this.value);
    });

    input.addEventListener("keydown", (e) => {
      if (e.key === "ArrowDown") {
        e.preventDefault();
        setHighlight(highlighted + 1);
      } else if (e.key === "ArrowUp") {
        e.preventDefault();
        setHighlight(highlighted - 1);
      } else if (e.key === "Enter") {
        e.preventDefault();
        if (highlighted >= 0 && currentItems[highlighted]) {
          window.location.href = currentItems[highlighted].uri;
        } else if (input.value.length > 0) {
          window.location.href = window.CRM.root + "/v2/search?q=" + encodeURIComponent(input.value);
        }
      } else if (e.key === "Escape") {
        hideDropdown();
        input.blur();
      }
    });

    input.addEventListener("focus", () => {
      if (input.value.length >= 2) doSearch(input.value);
    });

    document.addEventListener("click", (e) => {
      if (!input.contains(e.target) && !dropdown.contains(e.target)) {
        hideDropdown();
      }
    });

    // "?" shortcut to focus search — must be keydown to prevent the char being typed
    window.addEventListener("keydown", (e) => {
      const tag = document.activeElement?.tagName ?? "";
      const inInput =
        tag === "INPUT" || tag === "TEXTAREA" || tag === "SELECT" || document.activeElement?.isContentEditable;
      if (e.shiftKey && e.key === "?" && !inInput) {
        e.preventDefault();
        input.focus();
      }
    });
  })();

  runTimerJobs();

  $(".date-picker").datepicker({
    format: window.CRM.datePickerformat,
    language: window.CRM.lang,
  });

  $(".maxUploadSize").text(window.CRM.maxUploadSize);

  // Note: Cart event handlers are now in cart.js module
  // The CartManager class handles all cart button buttons and notifications

  // Initialize just-validate for all forms with data-validate attribute
  initializeFormValidation();

  // Pages refresh these after a change. Assigned here because CRMJSOM.js creates the object after this bundle loads.
  if (window.CRM.dashboard) {
    Object.assign(window.CRM.dashboard, { loadEventCounters, loadSelfRegisterPendingCount });
  }

  // Load event counters once on page load (no polling needed - values only change at midnight)
  loadEventCounters();

  // Load open deposit count once on page load (replaces session-cached badge)
  loadOpenDepositCount();
  window.CRM.dashboard?.loadCommunityFeedback();

  loadSelfRegisterPendingCount();

  // Load fundraiser count once on page load (replaces session-cached badge)
  loadFundraiserCount();

  // "Read more" fills the shared right-side panel with the full notice.
  document.querySelectorAll(".js-notification-more").forEach((btn) => {
    btn.addEventListener("click", () => {
      const panel = document.getElementById("notificationDetailPanel");
      if (!panel || !window.bootstrap) {
        return;
      }
      // The navbar clips a panel nested in it; move it to the body first.
      document.body.appendChild(panel);
      document.getElementById("notificationDetailTitle").textContent = btn.dataset.title || "";
      document.getElementById("notificationDetailBody").textContent = btn.dataset.message || "";
      const link = document.getElementById("notificationDetailLink");
      link.hidden = !btn.dataset.url;
      link.href = btn.dataset.url || "#";
      window.bootstrap.Modal.getOrCreateInstance(panel).show();
    });
  });

  // Initialize notification dismissal handlers
  document.querySelectorAll(".js-dismiss-notification").forEach((btn) => {
    btn.addEventListener("click", (e) => {
      const alert = btn.closest("[data-notification-id]");
      const dismissKey = alert?.dataset.dismissKey;
      // In the notification center there is no Bootstrap alert to fade out:
      // remove the item and keep the badge count honest.
      const center = document.getElementById("notificationCenterMenuItem");
      if (center && alert && center.contains(alert)) {
        alert.remove();
        const remaining = center.querySelectorAll("[data-notification-id]").length;
        if (remaining === 0) {
          center.remove();
        } else {
          const badge = document.getElementById("notificationCenterCount");
          if (badge) {
            badge.textContent = remaining;
          }
        }
      }
      if (!dismissKey) {
        return;
      }
      if (alert?.dataset.notificationId === "system-update-available") {
        // This notice is session-only; do not persist its user setting.
        fetch(`${window.CRM.root}/v2/releases/dismiss-update-notice`, {
          method: "POST",
          credentials: "same-origin",
          headers: { "X-CSRF-Token": btn.dataset.csrfToken || "" },
        });
        return;
      }
      window.CRM.APIRequest({
        path: `user/${window.CRM.userId}/setting/${encodeURIComponent(dismissKey)}`,
        method: "POST",
        data: JSON.stringify({ value: "true" }),
      });
    });
  });

  // Initialize FAB buttons with localized labels
  initializeFAB();
}

// Helper function to run initialization code after locales are loaded
// Usage: window.CRM.onLocalesReady(function() { /* your init code */ });
window.CRM = window.CRM || {};
window.CRM.onLocalesReady = (callback) => {
  if (window.CRM.localesLoaded) {
    callback();
  } else {
    window.addEventListener("CRM.localesReady", callback, { once: true });
  }
};

// Wait for both DOM and locales to be ready
// Guard against jQuery not being available yet
if (window.jQuery && typeof window.jQuery === "function") {
  window.jQuery(document).ready(() => {
    window.CRM.onLocalesReady(initializeApp);
  });
} else {
  // Fallback if jQuery is not available: use DOM ready event
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", () => {
      window.CRM.onLocalesReady(initializeApp);
    });
  } else {
    // DOM already loaded
    window.CRM.onLocalesReady(initializeApp);
  }
}

function showGlobalMessage(message, callOutClass) {
  window.CRM.notify(message, {
    delay: 5000,
    type: callOutClass,
  });
}

window.showGlobalMessage = showGlobalMessage;

// Footer.php renders #crm-global-message when a page sets $sGlobalMessage.
function showServerGlobalMessage() {
  const el = document.getElementById("crm-global-message");
  if (el?.dataset.message) {
    showGlobalMessage(el.dataset.message, el.dataset.type);
  }
}

if (document.readyState === "loading") {
  document.addEventListener("DOMContentLoaded", showServerGlobalMessage);
} else {
  showServerGlobalMessage();
}

/**
 * Initialize form validation for all forms with data-validate attribute
 * Uses just-validate library with Bootstrap 4 styling
 */
function initializeFormValidation() {
  document.querySelectorAll("form[data-validate]").forEach((form) => {
    const validator = new window.JustValidate(form, {
      errorFieldCssClass: "is-invalid",
      successFieldCssClass: "is-valid",
      errorLabelCssClass: "invalid-feedback",
      focusInvalidField: true,
      lockForm: true,
    });

    // Auto-add validation rules based on HTML5 attributes
    form.querySelectorAll("input, select, textarea").forEach((field) => {
      const rules = [];

      if (field.hasAttribute("required")) {
        rules.push({
          rule: "required",
          errorMessage: i18next.t("This field is required"),
        });
      }

      if (field.type === "email") {
        rules.push({
          rule: "email",
          errorMessage: i18next.t("Please enter a valid email address"),
        });
      }

      if (field.type === "url") {
        rules.push({
          rule: "customRegexp",
          value: /^https?:\/\/.+/,
          errorMessage: i18next.t("Please enter a valid URL"),
        });
      }

      if (field.hasAttribute("pattern")) {
        rules.push({
          rule: "customRegexp",
          value: new RegExp(field.getAttribute("pattern")),
          errorMessage: field.getAttribute("title") || i18next.t("Invalid format"),
        });
      }

      if (field.hasAttribute("minlength")) {
        rules.push({
          rule: "minLength",
          value: parseInt(field.getAttribute("minlength")),
          errorMessage: i18next.t("Minimum length is") + " " + field.getAttribute("minlength"),
        });
      }

      if (field.hasAttribute("maxlength")) {
        rules.push({
          rule: "maxLength",
          value: parseInt(field.getAttribute("maxlength")),
          errorMessage: i18next.t("Maximum length is") + " " + field.getAttribute("maxlength"),
        });
      }

      if (rules.length > 0 && field.name) {
        rules.forEach((rule) => {
          validator.addField(field.id ? "#" + field.id : '[name="' + field.name + '"]', [rule]);
        });
      }
    });
  });
}

/**
 * Initialize Floating Action Buttons (FAB)
 * - Sets localized labels
 * - Handles scroll behavior to hide buttons on scroll
 * - Auto-hides after 5 seconds
 * - Hides global FAB if page-specific FAB exists
 */
function initializeFAB() {
  const fabContainer = $("#fab-container");
  const fabButtons = fabContainer.find(".fab-button");
  const fabPersonLabel = $("#fab-person-label");
  const fabFamilyLabel = $("#fab-family-label");

  // The menu opens above the sticky top bar, so bring it into view
  $("#menu-toggle").on("click", () => {
    window.scrollTo({ top: 0, behavior: "smooth" });
  });

  // Hide global FAB buttons if a page-specific FAB exists
  if (
    $("#fab-person-view").length > 0 ||
    $("#fab-person-editor").length > 0 ||
    $("#fab-family-editor").length > 0 ||
    $("#fab-family-view").length > 0
  ) {
    fabButtons.hide();
    return;
  }

  // Set localized labels
  fabPersonLabel.text(i18next.t("Add New Person"));
  fabFamilyLabel.text(i18next.t("Add New Family"));

  // Auto-hide FAB action buttons after 5 seconds (menu toggle stays visible)
  setTimeout(() => {
    fabButtons.addClass("fab-hidden");
  }, 5000);

  // Hide FAB action buttons on scroll past 50px (menu toggle stays visible)
  $(window).on("scroll", function () {
    const currentScroll = $(this).scrollTop();

    if (currentScroll > 50) {
      fabButtons.addClass("fab-hidden");
    }
  });
}

// CSP-safe replacements for inline handlers (the policy blocks inline attributes).
document.addEventListener("change", function (e) {
  var el = e.target;
  if (el.matches && el.matches("select[data-auto-submit]") && el.form) {
    (el.getAttribute("data-clear") || "").split(",").forEach(function (n) {
      if (n && el.form.elements[n]) {
        el.form.elements[n].value = "";
      }
    });
    el.form.submit();
  }
});
document.addEventListener("click", function (e) {
  if (e.target.closest && e.target.closest("[data-print]")) {
    window.print();
  }
});
