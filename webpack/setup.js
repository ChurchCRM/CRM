require("./setup.css");

const { confirmAction } = require("./common/confirm-action");
const $ = require("jquery");
window.$ = $;
window.jQuery = $;

const bootstrap = require("bootstrap");
window.bootstrap = bootstrap;
window.bootbox = require("bootbox");

// Helper: get or create a Bootstrap 5 Modal instance
function getModal(id) {
  return bootstrap.Modal.getOrCreateInstance(document.getElementById(id));
}

const i18next = require("i18next");
window.i18next = i18next;
const renderedLanguage = document.documentElement.lang;
i18next.init({
  lng: renderedLanguage,
  resources: {},
  nsSeparator: false,
  keySeparator: false,
  pluralSeparator: false,
  contextSeparator: false,
  fallbackLng: false,
  interpolation: { escapeValue: false },
  initAsync: false,
});

const moment = require("moment");
window.moment = moment;

(() => {
  // Get root path from global CRM config and ensure it's properly formatted
  let rootPath = window.CRM?.root ? window.CRM.root : "";

  console.log("Setup.js - Original rootPath from window.CRM.root:", window.CRM?.root);

  // Ensure rootPath doesn't end with slash (we'll add it in URLs)
  rootPath = rootPath.replace(/\/$/, "");

  // Ensure rootPath starts with slash for absolute URLs (unless it's empty for root install)
  if (rootPath && !rootPath.startsWith("/")) {
    rootPath = `/${rootPath}`;
  }

  console.log("Setup.js - Processed rootPath:", rootPath);
  console.log("Setup.js - Will use URL:", `${rootPath}/setup/SystemPrerequisiteCheck`);

  const renderedLocale = renderedLanguage.replaceAll("-", "_");
  // The checks answer in the language the page is rendered in.
  const checkUrl = (check) => `${rootPath}/setup/${check}?${new URLSearchParams({ locale: renderedLocale })}`;

  // Setup state
  const state = {
    prerequisites: {},
    checksComplete: false, // Track if all checks are done
    validatedNavigation: null, // Track validated navigation to prevent loops
  };

  const GROUP_CONFIG = {
    php: {
      table: "#php-extensions",
      status: "#php-extensions-status",
      collapse: "#php-extensions-collapse",
    },
    filesystem: {
      table: "#filesystem-checks",
      status: "#filesystem-status",
      collapse: "#filesystem-collapse",
    },
    locale: {
      table: "#locale-checks",
      status: "#locale-status",
      collapse: "#locale-collapse",
    },
    integrity: {
      table: "#integrity-checks",
      status: "#integrity-status",
      collapse: "#integrity-collapse",
      warning: true,
    },
    orphaned: {
      table: "#orphaned-checks",
      status: "#orphaned-status",
      collapse: "#orphaned-collapse",
      section: "#orphaned-files-section",
      warning: true,
    },
  };

  function updateStatusBanner(status, title, detail) {
    const $banner = $("#status-banner");
    $banner.removeClass("status-checking status-success status-warning status-error");
    $banner.addClass(`status-${status}`);

    let icon = "";
    switch (status) {
      case "success":
        icon = '<i class="fa-solid fa-circle-check"></i>';
        break;
      case "warning":
        icon = '<i class="fa-solid fa-exclamation-triangle"></i>';
        break;
      case "error":
        icon = '<i class="fa-solid fa-circle-xmark"></i>';
        break;
      default:
        icon = '<i class="fa-solid fa-spinner fa-spin"></i>';
    }

    $banner.find(".status-icon").html(icon);
    $banner.find(".status-text strong").text(title);
    $banner.find(".status-detail").text(detail);
  }

  function updatePrerequisitesUI() {
    if (!state.checksComplete) {
      return;
    }
    const checks = Object.entries(state.prerequisites);
    const failed = checks.filter(([, { status }]) => status !== true && status !== "warning");
    const hostFailure = failed.some(([key]) => /^(php|filesystem|locale)-/.test(key));
    if (failed.length === 0) {
      const hasWarnings = checks.some(([, { status }]) => status === "warning");
      updateStatusBanner(
        hasWarnings ? "warning" : "success",
        i18next.t("Ready"),
        hasWarnings ? i18next.t("Warnings") : "",
      );
    } else if (hostFailure) {
      updateStatusBanner(
        "error",
        i18next.t("Your web host needs to fix something"),
        i18next.t("Send them the list below."),
      );
      bootstrap.Collapse.getOrCreateInstance(document.getElementById("server-details"), { toggle: false }).show();
    } else {
      updateStatusBanner(
        "warning",
        i18next.t("Ready"),
        i18next.t("Some ChurchCRM files are missing or changed. Upload ChurchCRM again if a page does not load."),
      );
    }
  }

  function renderPrerequisite(prerequisite, group = "php") {
    const config = GROUP_CONFIG[group];
    if (!config) {
      return;
    }

    const statusConfig = {
      true: { class: "text-success", html: "&check;" },
      pending: {
        class: "text-warning",
        html: '<i class="fa-solid fa-spinner fa-spin"></i>',
      },
      false: { class: "text-danger", html: "&#x2717;" },
      soft: { class: "text-warning", html: "&#9888;" },
    };

    let normalizedStatus = "pending";
    let storedValue = prerequisite.Satisfied;
    if (prerequisite.Satisfied === true || prerequisite.Satisfied === 1 || prerequisite.Satisfied === "1") {
      normalizedStatus = true;
      storedValue = true;
    } else if (prerequisite.Satisfied === false || prerequisite.Satisfied === 0 || prerequisite.Satisfied === "0") {
      normalizedStatus = false;
      storedValue = false;
    }

    const isSoftMiss = normalizedStatus === false && prerequisite.Soft === true;
    if (isSoftMiss) {
      storedValue = "warning";
    }
    const td = isSoftMiss
      ? statusConfig.soft
      : normalizedStatus === true
        ? statusConfig.true
        : normalizedStatus === false
          ? statusConfig.false
          : statusConfig.pending;

    // The name is translated, so rows and the failed-check report are keyed by the fixed id.
    const rowId = `${group}-${prerequisite.Id}`;

    state.prerequisites[rowId] = { id: prerequisite.Id, name: prerequisite.Name, status: storedValue };

    const statusCell = isSoftMiss
      ? buildStatusCell(td, prerequisite.WarningMessage).prepend($("<span>", { text: `${i18next.t("Warning")} ` }))
      : normalizedStatus === false && prerequisite.WarningMessage
        ? buildStatusCell(td, prerequisite.WarningMessage)
        : $("<td>", td);

    const $prerequisiteRow = $("<tr>", { id: rowId })
      .append($("<td>", { text: prerequisite.Name }))
      .append(statusCell);

    const $existing = $(`#${rowId}`);
    if ($existing.length) {
      $existing.replaceWith($prerequisiteRow);
    } else {
      $(config.table).append($prerequisiteRow);
    }

    // Update group status after rendering
    updateGroupStatus(group);
  }

  function toggleCollapse(group, action) {
    const groupConfig = GROUP_CONFIG[group];
    if (!groupConfig?.collapse) {
      return;
    }
    const $target = $(groupConfig.collapse);
    if ($target.length && typeof $target.collapse === "function") {
      $target.collapse(action);
    }
  }

  function buildStatusCell(statusInfo, message) {
    const cell = $("<td>").addClass(statusInfo.class);
    cell.html(statusInfo.html);
    if (message) {
      cell.append($("<div>").addClass("mt-2 text-muted small").text(message));
    }

    return cell;
  }

  function appendIntegrityDetails(tableSelector, baseRowId, payload) {
    const detailRowId = `${baseRowId}-details`;
    $(`#${detailRowId}`).remove();

    if (!payload || !Array.isArray(payload.files) || payload.files.length === 0) {
      return;
    }

    const missing = fileList(payload.missingFiles);
    const changed = fileList(payload.changedFiles);
    const combined = missing.length + changed.length > 0 ? [] : fileList(payload.files);
    if (missing.length + changed.length + combined.length === 0) {
      return;
    }

    const detailRow = $("<tr>", { id: detailRowId, class: "integrity-details-row" });
    const detailCell = $("<td>", { colspan: 2 });
    const maxFiles = 8;
    const addList = (heading, items) => {
      if (items.length === 0) {
        return;
      }
      detailCell.append($("<div>").addClass("integrity-details-header").text(`${heading} (${items.length})`));
      const list = $("<ul>").addClass("integrity-files-list");
      items.slice(0, maxFiles).forEach((fileName) => {
        list.append($("<li>").text(fileName));
      });
      if (items.length > maxFiles) {
        list.append(
          $("<li>")
            .addClass("integrity-files-more")
            .text(i18next.t("and {{count}} more", { count: items.length - maxFiles })),
        );
      }
      detailCell.append(list);
    };
    addList(i18next.t("These files were not uploaded"), missing);
    addList(i18next.t("These files do not match the release"), changed);
    addList(i18next.t("Files to review"), combined);
    detailRow.append(detailCell);
    $(tableSelector).append(detailRow);
  }

  function fileList(files) {
    if (!Array.isArray(files)) {
      return [];
    }
    return files.filter((file) => typeof file === "string" && file.trim().length > 0).map((file) => file.trim());
  }

  function renderOrphanedFiles(payload) {
    const config = GROUP_CONFIG.orphaned;
    if (!config) {
      return;
    }

    // Check for orphaned files
    const hasOrphanedFiles = Array.isArray(payload.orphanedFiles) && payload.orphanedFiles.length > 0;

    if (!hasOrphanedFiles) {
      $(config.section).hide();
      return;
    }

    // Show the orphaned files section
    $(config.section).show();

    const orphanedItems = payload.orphanedFiles
      .filter((file) => typeof file === "string" && file.trim().length > 0)
      .map((file) => file.trim());

    if (orphanedItems.length === 0) {
      $(config.section).hide();
      return;
    }

    // Update status badge
    $(config.status).html(`<span class="badge bg-danger-lt text-danger">${orphanedItems.length}</span>`);

    // Render orphaned files list
    const $table = $(config.table);
    $table.empty();

    orphanedItems.forEach((fileName) => {
      const $row = $("<tr>").append($("<td>").addClass("text-danger").text(fileName));
      $table.append($row);
    });

    // Auto-expand the collapse
    $(config.collapse).collapse("show");
  }

  function updateGroupStatus(group) {
    const config = GROUP_CONFIG[group];
    if (!config) {
      return;
    }

    const $rows = $(`${config.table} tr`);
    const $status = $(config.status);
    if ($rows.length === 0) {
      $status.html('<i class="fa-solid fa-spinner fa-spin text-muted"></i>');
      return;
    }

    let allPassed = true;
    let anyPending = false;
    let anyWarning = false;

    $rows.each(function () {
      const statusCell = $(this).find("td:last");
      if (statusCell.hasClass("text-danger")) {
        allPassed = false;
      } else if (statusCell.hasClass("text-warning") && statusCell.find(".fa-spinner").length === 0) {
        anyWarning = true;
      } else if (statusCell.find(".fa-spinner").length > 0) {
        anyPending = true;
      }
    });

    if (anyPending) {
      $status.html('<i class="fa-solid fa-spinner fa-spin text-muted"></i>');
      toggleCollapse(group, "show");
    } else if (allPassed && anyWarning) {
      $status.html('<i class="fa-solid fa-exclamation-triangle text-warning"></i>');
      toggleCollapse(group, "show");
    } else if (allPassed) {
      $status.html('<i class="fa-solid fa-check-circle text-success"></i>');
      toggleCollapse(group, "hide");
    } else {
      $status.html(
        config.warning
          ? '<i class="fa-solid fa-exclamation-triangle text-warning"></i>'
          : '<i class="fa-solid fa-exclamation-circle text-danger"></i>',
      );
      toggleCollapse(group, "show");
    }
  }

  function checkIntegrity() {
    const statusConfig = {
      true: { class: "text-success", html: "&check;" },
      pending: {
        class: "text-warning",
        html: '<i class="fa-solid fa-spinner fa-spin"></i>',
      },
      false: { class: "text-danger", html: "&#x2717;" },
    };

    const groupKey = "integrity";
    const config = GROUP_CONFIG[groupKey];
    const rowId = `${groupKey}-ChurchCRMFileIntegrityCheck`;

    // Show pending state
    const pendingRow = $("<tr>", { id: rowId })
      .append($("<td>", { text: i18next.t("Release check") }))
      .append($("<td>", statusConfig.pending));
    $(`#${rowId}`).remove();
    $(config.table).append(pendingRow);
    const check = { id: "release-check", name: i18next.t("Release check"), status: "pending" };
    state.prerequisites[rowId] = check;
    updateGroupStatus(groupKey);

    $.ajax({
      url: checkUrl("SystemIntegrityCheck"),
      method: "GET",
    })
      .done((data) => {
        const status = data && typeof data === "object" && data.status ? String(data.status).toLowerCase() : "";
        const satisfied = status === "success";
        const statusInfo = satisfied ? statusConfig.true : statusConfig.false;
        const message =
          data && typeof data === "object" && data.message
            ? data.message
            : satisfied
              ? i18next.t("Integrity check passed")
              : i18next.t("Integrity check failed");

        const resultRow = $("<tr>", {
          id: rowId,
        })
          .append($("<td>", { text: i18next.t("Release check") }))
          .append(buildStatusCell(statusInfo, message));

        $(`#${rowId}`).replaceWith(resultRow);
        check.status = satisfied;

        appendIntegrityDetails(config.table, rowId, data);

        // Render orphaned files in separate section
        renderOrphanedFiles(data);
      })
      .fail(() => {
        const resultRow = $("<tr>", {
          id: rowId,
        })
          .append($("<td>", { text: i18next.t("Release check") }))
          .append(
            buildStatusCell(
              statusConfig.false,
              i18next.t("ChurchCRM could not check its files. Ask your web host to look at the server error log."),
            ),
          );

        $(`#${rowId}`).replaceWith(resultRow);
        check.status = false;
        appendIntegrityDetails(config.table, rowId, null);
      })
      .always(() => {
        state.checksComplete = true;
        updateInstallButton();
        updatePrerequisitesUI();
        updateGroupStatus(groupKey);
      });
  }

  function checkPrerequisites() {
    state.prerequisites = {};
    state.checksComplete = false;

    Object.keys(GROUP_CONFIG).forEach((key) => {
      const config = GROUP_CONFIG[key];
      $(config.table).empty();
      $(config.status).html('<i class="fa-solid fa-spinner fa-spin text-muted"></i>');
    });

    $.ajax({
      url: checkUrl("SystemPrerequisiteCheck"),
      method: "GET",
      contentType: "application/json",
    })
      .done((data) => {
        $.each(data, (_index, prerequisite) => {
          renderPrerequisite(prerequisite, "php");
        });
        checkFilesystem();
      })
      .fail(() => {
        renderPrerequisite(
          {
            Id: "check-unavailable",
            Name: i18next.t("ChurchCRM could not check the server software"),
            Satisfied: false,
          },
          "php",
        );
        checkFilesystem();
      });
  }

  function checkFilesystem() {
    $.ajax({
      url: checkUrl("SystemFilesystemCheck"),
      method: "GET",
      contentType: "application/json",
    })
      .done((data) => {
        $.each(data, (_index, prerequisite) => {
          renderPrerequisite(prerequisite, "filesystem");
        });
        checkLocales();
      })
      .fail(() => {
        renderPrerequisite(
          {
            Id: "check-unavailable",
            Name: i18next.t("ChurchCRM could not check folder permissions"),
            Satisfied: false,
          },
          "filesystem",
        );
        checkLocales();
      });
  }

  function checkLocales() {
    const language = document.getElementById("LOCALE").selectedOptions[0];
    const name = language.textContent.trim();
    const reportUnavailable = () => {
      renderPrerequisite(
        {
          Id: "selected-language",
          Name: name,
          Satisfied: false,
          WarningMessage: i18next.t(
            "ChurchCRM could not check which languages the server supports. Ask your web host to check the server error log.",
          ),
        },
        "locale",
      );
    };

    $.ajax({
      url: checkUrl("SystemLocaleCheck"),
      method: "GET",
      contentType: "application/json",
    })
      .done((data) => {
        if (data?.systemLocaleDetected !== true || !Array.isArray(data.supportedLocales)) {
          reportUnavailable();
          return;
        }
        renderPrerequisite(
          {
            Id: "selected-language",
            Name: name,
            Satisfied: data.supportedLocales.some(
              (locale) => locale.locale === language.value && locale.systemAvailable === true,
            ),
            WarningMessage: i18next.t(
              "The server does not support this language. Ask your web host to install it, or choose another language.",
            ),
          },
          "locale",
        );
      })
      .fail(reportUnavailable)
      .always(checkIntegrity);
  }

  const SETUP_VALUE_FIELDS = [
    "DB_SERVER_NAME",
    "DB_SERVER_PORT",
    "DB_NAME",
    "DB_USER",
    "DB_PASSWORD",
    "URL",
    "ROOT_PATH",
    "OWNER_FIRST_NAME",
    "OWNER_EMAIL",
    "OWNER_PASSWORD",
    "OWNER_PASSWORD_CONFIRM",
  ];
  // Passwords never ride along on the language reload: the server drops them from
  // the re-rendered form, the same as the database password.
  const PASSWORD_FIELDS = ["DB_PASSWORD", "OWNER_PASSWORD", "OWNER_PASSWORD_CONFIRM"];
  const installButton = document.getElementById("submit-setup");
  const installLabel = installButton?.textContent.trim();

  // One install request at a time: field edits cannot re-enable Install while one is in flight.
  let installInFlight = false;
  let setupAlreadyComplete = false;

  function updateInstallButton() {
    installButton.disabled = !state.checksComplete || installInFlight || setupAlreadyComplete;
  }

  function setInstalling(installing) {
    installInFlight = installing;
    updateInstallButton();
    document.getElementById("LOCALE").disabled = installing;
    installButton.textContent = installing ? installButton.dataset.connectingLabel : installLabel;
  }

  const FIELDS_FOR_FAILURE = {
    database_host_unreachable: ["DB_SERVER_NAME", "DB_SERVER_PORT"],
    database_login_rejected: ["DB_USER", "DB_PASSWORD"],
    database_not_found: ["DB_NAME"],
    database_access_denied: ["DB_NAME", "DB_USER"],
    database_unreachable: ["DB_SERVER_NAME", "DB_SERVER_PORT", "DB_NAME", "DB_USER", "DB_PASSWORD"],
  };

  function showSetupProblem(message, showHelp = true) {
    const box = document.getElementById("db-connection-result");
    box.textContent = message;
    box.classList.remove("d-none");
    document.getElementById("db-connection-help").classList.toggle("d-none", !showHelp);
    box.scrollIntoView({ behavior: "smooth", block: "center" });
  }

  // The answer belonged to the values that were submitted; editing them clears it.
  function clearSetupProblem() {
    if (setupAlreadyComplete) return;

    document.getElementById("db-connection-result").classList.add("d-none");
    document.getElementById("db-connection-help").classList.add("d-none");
    for (const field of document.querySelectorAll("#setup-form .is-invalid")) {
      field.classList.remove("is-invalid");
    }
    for (const feedback of document.querySelectorAll("#setup-form .invalid-feedback.d-block")) {
      feedback.classList.remove("d-block");
    }
  }

  // Outline each field the server rejected, open the web address fields if one is there, and list the fixes.
  function showFieldErrors(errors) {
    for (const [id, message] of Object.entries(errors)) {
      const field = document.getElementById(id);
      const feedback = field?.closest(".mb-3, .mb-0")?.querySelector(".invalid-feedback");
      field?.classList.add("is-invalid");
      if (feedback) {
        feedback.textContent = message;
        feedback.classList.add("d-block");
      }
    }
    if (errors.URL || errors.ROOT_PATH) {
      bootstrap.Collapse.getOrCreateInstance(document.getElementById("advanced-settings-collapse"), {
        toggle: false,
      }).show();
    }
    document.getElementById(Object.keys(errors)[0])?.focus();
  }

  function showSetupAlreadyComplete() {
    setupAlreadyComplete = true;
    updateInstallButton();
    showSetupProblem(
      i18next.t("Setup is already complete. Nothing was installed. Sign in with your existing account."),
      false,
    );
    const box = document.getElementById("db-connection-result");
    const link = document.createElement("a");
    link.href = `${rootPath}/session/begin`;
    link.className = "btn btn-primary ms-2";
    link.textContent = i18next.t("Go to sign in");
    box.append(" ", link);
  }

  function submitSetupData(failedChecks) {
    const formData = {};
    for (const [key, value] of new FormData(document.getElementById("setup-form")).entries()) {
      formData[key] = value || "";
    }
    if (failedChecks.length > 0) {
      formData.FAILED_SYSTEM_CHECKS = failedChecks;
    }

    setInstalling(true);
    $.ajax({
      url: `${rootPath}/setup/`,
      method: "POST",
      data: JSON.stringify(formData),
      contentType: "application/json",
    })
      .done((response) => {
        setInstalling(false);
        if (response === null || typeof response !== "object") {
          showSetupProblem(
            i18next.t(
              "ChurchCRM could not finish the install. Try again, or ask your web host to check the server error log.",
            ),
          );
          return;
        }
        if (response?.correct === false) {
          if (response.reason === "database_below_minimum") {
            showSetupProblem(response.message);
            renderPrerequisite({
              Id: "database-version",
              Name: i18next.t("Database version"),
              Satisfied: false,
              WarningMessage: response.message,
            });
            bootstrap.Collapse.getOrCreateInstance(document.getElementById("server-details"), {
              toggle: false,
            }).show();
            return;
          }
          showSetupProblem(
            response.message ||
              i18next.t(
                "ChurchCRM could not connect to the database. Check the server address and port first, then the user name and password, then the database name. Your web host can confirm each one.",
              ),
          );
          for (const id of FIELDS_FOR_FAILURE[response.reason] ?? []) {
            document.getElementById(id)?.classList.add("is-invalid");
          }
          return;
        }
        if (response?.errors) {
          showFieldErrors(response.errors);
          return;
        }

        installInFlight = true;
        updateInstallButton();
        if (response?.databaseWarning) {
          document.getElementById("db-version-message").textContent = response.databaseWarning;
          document.getElementById("db-version-warning").classList.remove("d-none");
        }
        // An existing database keeps its own logins.
        const existingDatabase = response?.isFreshInstall === false;
        document.getElementById("setup-owner-note")?.classList.toggle("d-none", existingDatabase);
        document.getElementById("setup-existing-db-note")?.classList.toggle("d-none", !existingDatabase);
        if (response?.htaccessWarning) {
          document.getElementById("htaccess-message").textContent = response.htaccessWarning;
          document.getElementById("htaccess-files").replaceChildren(
            ...(response.htaccessFailures ?? []).map((file) => {
              const item = document.createElement("li");
              const code = document.createElement("code");
              code.textContent = file;
              item.append(code);
              return item;
            }),
          );
          document.getElementById("htaccess-warning").classList.remove("d-none");
          document.getElementById("setup-complete-title").classList.add("d-none");
          document.getElementById("setup-incomplete-title").classList.remove("d-none");
          document.getElementById("setup-init-guidance").classList.add("d-none");
          document.getElementById("setup-status-icon").className = "fa-solid fa-triangle-exclamation text-warning";
        }
        $("#continue-to-login")
          .off("click")
          .on("click", () => {
            location.replace(`${rootPath}/session/begin`);
          });
        getModal("setupModal").show();
      })
      .fail((xhr) => {
        setInstalling(false);
        if (xhr.responseJSON?.errors) {
          showFieldErrors(xhr.responseJSON.errors);
          return;
        }
        if (xhr.responseJSON?.reason === "setup_already_complete") {
          showSetupAlreadyComplete();
          return;
        }
        if (xhr.responseJSON?.reason === "setup_token_invalid") {
          showSetupProblem(xhr.responseJSON.message, false);
          return;
        }
        showSetupProblem(
          i18next.t(
            "ChurchCRM could not finish the install. Try again, or ask your web host to check the server error log.",
          ),
        );
      });
  }

  document.addEventListener("DOMContentLoaded", () => {
    const form = document.getElementById("setup-form");
    if (!form) return;

    document.getElementById("LOCALE").addEventListener("change", () => {
      const passwords = PASSWORD_FIELDS.map((id) => document.getElementById(id));
      for (const field of passwords) {
        field.disabled = true;
      }
      try {
        form.submit();
      } finally {
        for (const field of passwords) {
          field.disabled = false;
        }
      }
    });

    window.addEventListener("pageshow", () => {
      for (const id of PASSWORD_FIELDS) {
        document.getElementById(id).disabled = false;
      }
    });

    for (const id of [...SETUP_VALUE_FIELDS, "LOCALE"]) {
      document.getElementById(id).addEventListener("input", clearSetupProblem);
    }

    const passwordToggle = document.getElementById("toggle-db-password");
    const showPasswordLabel = passwordToggle.textContent;
    passwordToggle.addEventListener("click", () => {
      const field = document.getElementById("DB_PASSWORD");
      const showing = field.type === "text";
      field.type = showing ? "password" : "text";
      passwordToggle.textContent = showing ? showPasswordLabel : passwordToggle.dataset.hideLabel;
      passwordToggle.setAttribute("aria-pressed", String(!showing));
    });

    document.getElementById("URL").addEventListener("input", (event) => {
      document.getElementById("setup-url-display").textContent = event.target.value;
    });

    // Install, or Enter in any field, sends the form here; only the language selector reloads the page.
    const fieldMessages = JSON.parse(form.dataset.fieldMessages);
    form.addEventListener("submit", (event) => {
      event.preventDefault();
      const confirmation = ".setup-check-confirmation";
      if (installButton.disabled || document.querySelector(confirmation)) {
        return;
      }
      // The browser checks the rules the markup states; the server still checks everything.
      // Browsers apply minlength only to text a person typed, not to autofilled or scripted values.
      const isValid = (field) => field.checkValidity() && (field.value === "" || field.value.length >= field.minLength);
      const invalid = SETUP_VALUE_FIELDS.filter((id) => !isValid(document.getElementById(id)));
      if (invalid.length > 0) {
        showFieldErrors(Object.fromEntries(invalid.map((id) => [id, fieldMessages[id]])));
        return;
      }
      if (document.getElementById("OWNER_PASSWORD").value !== document.getElementById("OWNER_PASSWORD_CONFIRM").value) {
        showFieldErrors({ OWNER_PASSWORD_CONFIRM: fieldMessages.OWNER_PASSWORD_CONFIRM });
        return;
      }
      const failed = Object.values(state.prerequisites).filter(({ status }) => status !== true && status !== "warning");
      const failedChecks = failed.map(({ id }) => id);
      if (failedChecks.length === 0) {
        submitSetupData(failedChecks);
        return;
      }

      const failedList = $("<ul>", { class: "mb-0" });
      for (const { name } of failed) {
        failedList.append($("<li>", { text: name }));
      }
      const message = $("<div>")
        .append($("<p>", { text: i18next.t("These server checks failed. Do you want to install ChurchCRM anyway?") }))
        .append(failedList);
      confirmAction(
        i18next.t("Install ChurchCRM"),
        message.html(),
        () => $(confirmation).one("hidden.bs.modal", () => submitSetupData(failedChecks)),
        {
          tone: "warning",
          className: confirmation.slice(1),
          confirmLabel: i18next.t("Continue Anyway"),
          cancelLabel: i18next.t("Cancel"),
        },
      );
    });

    if (renderedLocale === "en_US") {
      checkPrerequisites();
    } else {
      $.getJSON(`${rootPath}/locale/i18n/${renderedLocale}.json`)
        .done((translations) => i18next.addResourceBundle(renderedLanguage, "translation", translations))
        .always(checkPrerequisites);
    }
  });
})();
