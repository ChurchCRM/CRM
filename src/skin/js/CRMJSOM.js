/*
 * ChurchCRM JavaScript Object Model Initialization Script
 */

// Ensure jQuery is available — churchcrm.min.js sets window.jQuery globally
if (!window.jQuery) {
  console.warn("[CRMJSOM] jQuery not available at script load time");
}

window.CRM.APIRequest = (options) => {
  // Guard against jQuery not being available
  if (!window.jQuery || typeof window.jQuery.ajax !== "function") {
    console.error("[CRMJSOM.APIRequest] jQuery.ajax not available");
    return Promise.reject(new Error("jQuery not available - cannot make API request"));
  }

  if (!options.method) {
    options.method = "GET";
  }
  options.dataType = "json";
  options.url = window.CRM.root + "/api/" + options.path;
  options.contentType = "application/json";
  options.beforeSend = (jqXHR, settings) => {
    jqXHR.url = settings.url;
  };
  // Only install the default error handler if the caller did not supply one —
  // otherwise the caller's handler was silently discarded.
  if (typeof options.error !== "function") {
    options.error = (jqXHR, textStatus, errorThrown) => {
      window.CRM.system.handlejQAJAXError(jqXHR, textStatus, errorThrown, options.suppressErrorDialog);
    };
  }
  return window.jQuery.ajax(options);
};

/**
 * Admin-only API Request wrapper
 * Used for endpoints in /admin/api/* - does NOT add /api prefix
 * Endpoint paths should be like "upgrade/download-latest-release" which becomes "/admin/api/upgrade/download-latest-release"
 */
window.CRM.AdminAPIRequest = (options) => {
  // Guard against jQuery not being available
  if (!window.jQuery || typeof window.jQuery.ajax !== "function") {
    console.error("[CRMJSOM.AdminAPIRequest] jQuery.ajax not available");
    return Promise.reject(new Error("jQuery not available - cannot make API request"));
  }

  if (!options.method) {
    options.method = "GET";
  }
  options.dataType = "json";
  options.url = window.CRM.root + "/admin/api/" + options.path;
  options.contentType = "application/json";
  options.beforeSend = (jqXHR, settings) => {
    jqXHR.url = settings.url;
  };
  // Only install the default error handler if the caller did not supply one —
  // otherwise the caller's handler was silently discarded.
  if (typeof options.error !== "function") {
    options.error = (jqXHR, textStatus, errorThrown) => {
      window.CRM.system.handlejQAJAXError(jqXHR, textStatus, errorThrown, options.suppressErrorDialog);
    };
  }
  return window.jQuery.ajax(options);
};

window.CRM.VerifyThenLoadAPIContent = async (url, { preview = false } = {}) => {
  // Open the PDF viewer while the initiating gesture may still be active.
  const previewTab = preview ? window.open("", "_blank") : null;
  if (previewTab) previewTab.opener = null;
  let previewOpened = false;

  const fallbackError = i18next.t("There was a problem retrieving the requested object");
  const showError = (message) => {
    if (typeof window.CRM.notify === "function") {
      window.CRM.notify(window.CRM.escapeHtml(message), { type: "danger", delay: 6000 });
    } else {
      const notice = document.createElement("div");
      notice.className = "alert alert-danger";
      notice.setAttribute("role", "alert");
      notice.textContent = message;
      (document.getElementById("main-content") || document.body).prepend(notice);
    }
  };

  try {
    const response = await fetch(url, {
      headers: { Accept: "text/csv, application/pdf, application/x-ofx, application/json" },
    });
    const contentType = response.headers.get("Content-Type")?.split(";")[0].trim().toLowerCase();
    const disposition = response.headers.get("Content-Disposition") ?? "";
    const json = contentType === "application/json" ? await response.json() : null;
    if (!response.ok) {
      showError(typeof json?.message === "string" ? json.message : fallbackError);
      return;
    }

    const encodedFilename = disposition.match(/;\s*filename\*=UTF-8''([^;]+)/i)?.[1];
    const plainFilename = disposition.match(/;\s*filename=(?:"([^"]+)"|([^;]+))/i);
    const filename = encodedFilename ? decodeURIComponent(encodedFilename) : (plainFilename?.[1] ?? plainFilename?.[2]);
    if (!filename) {
      showError(fallbackError);
      return;
    }

    let file;
    if (filename.endsWith(".ofx") && typeof json?.content === "string") {
      file = new Blob([json.content], { type: "application/x-ofx" });
    } else if (["text/csv", "application/x-ofx", "application/pdf"].includes(contentType)) {
      file = await response.blob();
    } else {
      showError(fallbackError);
      return;
    }

    const objectUrl = URL.createObjectURL(file);
    // The browser may start reading the blob after the click handler returns.
    window.setTimeout(() => URL.revokeObjectURL(objectUrl), 60_000);
    if (previewTab && !previewTab.closed && contentType === "application/pdf" && disposition.startsWith("inline")) {
      previewTab.location = objectUrl;
      previewOpened = true;
      return;
    }
    const link = document.createElement("a");
    link.href = objectUrl;
    link.download = filename;
    link.click();
  } catch {
    showError(fallbackError);
  } finally {
    if (previewTab && !previewTab.closed && !previewOpened) previewTab.close();
  }
};

let groupSelectionModalCount = 0;

Object.assign(window.CRM.groups, {
  selectTypes: {
    Group: 1,
    Role: 2,
  },
  promptSelection: (selectOptions, selectionCallback) => {
    // Determine the dialog title based on what the caller wants to select
    const isGroupAndRole =
      selectOptions.Type === (window.CRM.groups.selectTypes.Group | window.CRM.groups.selectTypes.Role);
    const isGroupOnly = selectOptions.Type === window.CRM.groups.selectTypes.Group;
    const isRoleOnly = selectOptions.Type === window.CRM.groups.selectTypes.Role;

    if (isRoleOnly && !selectOptions.GroupID) {
      console.error("[CRM.groups.promptSelection] GroupID is required for role-only selection");
      return;
    }

    // Build the modal body HTML
    let bodyHtml = "";
    if (isGroupOnly || isGroupAndRole) {
      bodyHtml +=
        '<div class="mb-3">' +
        '<label class="form-label fw-semibold">' +
        i18next.t("Select Group") +
        "</label>" +
        '<select data-group-select="group" class="form-select"></select>' +
        "</div>";
    }
    if (isRoleOnly || isGroupAndRole) {
      bodyHtml +=
        '<div class="mb-3' +
        (isGroupAndRole ? " d-none" : "") +
        '" data-group-select="role-wrapper">' +
        '<label class="form-label fw-semibold">' +
        i18next.t("Select Role") +
        "</label>" +
        '<select data-group-select="role" class="form-select"></select>' +
        "</div>";
    }

    // Determine dialog title
    let modalTitle = i18next.t("Select Group");
    if (isRoleOnly) modalTitle = i18next.t("Select Role");
    if (isGroupAndRole) modalTitle = i18next.t("Select Group and Role");

    // Create a Bootstrap 5 modal programmatically
    // (avoids bootbox v6 / TomSelect incompatibilities with .init() and dropdownParent)
    const wrapper = document.createElement("div");
    wrapper.id = "crm-group-select-modal-" + ++groupSelectionModalCount;
    wrapper.className = "modal fade";
    wrapper.setAttribute("tabindex", "-1");
    wrapper.setAttribute("aria-modal", "true");
    wrapper.setAttribute("role", "dialog");
    wrapper.innerHTML =
      '<div class="modal-dialog modal-dialog-centered">' +
      '<div class="modal-content">' +
      '<div class="modal-header">' +
      '<h5 class="modal-title">' +
      window.CRM.escapeHtml(modalTitle) +
      "</h5>" +
      '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="' +
      i18next.t("Cancel") +
      '"></button>' +
      "</div>" +
      '<div class="modal-body">' +
      bodyHtml +
      "</div>" +
      '<div class="modal-footer">' +
      '<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">' +
      i18next.t("Cancel") +
      "</button>" +
      '<button type="button" class="btn btn-primary" data-group-select="confirm" disabled>' +
      i18next.t("OK") +
      "</button>" +
      "</div>" +
      "</div></div>";

    document.body.appendChild(wrapper);
    const bsModal = new window.bootstrap.Modal(wrapper, { backdrop: "static" });

    // Clean up DOM when the modal is fully hidden
    const cleanup = () => {
      try {
        if (groupSelectInstance) {
          groupSelectInstance.destroy();
          groupSelectInstance = null;
        }
        if (roleSelectInstance) {
          roleSelectInstance.destroy();
          roleSelectInstance = null;
        }
      } catch (err) {
        console.error("[promptSelection] Error destroying TomSelect instances:", err);
      }
      try {
        bsModal.dispose();
      } catch (err) {
        console.error("[promptSelection] Error disposing modal:", err);
      }
      // Always remove the wrapper, even if cleanup fails
      if (wrapper.parentNode) {
        wrapper.remove();
      }
    };

    wrapper.addEventListener("hidden.bs.modal", cleanup, { once: true });

    const confirmBtn = wrapper.querySelector('[data-group-select="confirm"]');
    const roleWrapper = wrapper.querySelector('[data-group-select="role-wrapper"]');

    let selectedGroupId = null;
    let selectedRoleId = null;
    let groupSelectInstance = null;
    let roleSelectInstance = null;
    let noRolesAvailable = false;
    let request;

    wrapper.addEventListener("hide.bs.modal", () => request?.abort(), { once: true });

    const closeOnLoadFailure = (_xhr, status) => {
      if (status !== "abort") {
        bsModal.hide();
      }
    };

    // Helper: enable/disable the confirm button based on current selection state
    const updateConfirmState = () => {
      if (isGroupOnly) {
        confirmBtn.disabled = !selectedGroupId;
      } else if (isRoleOnly) {
        confirmBtn.disabled = !selectedRoleId;
      } else {
        // Group + Role: require a group; role is optional if the group has no roles
        confirmBtn.disabled = !selectedGroupId;
      }
    };

    // Initialize TomSelect controls once the modal is fully visible.
    // shown.bs.modal fires after the CSS transition so elements are measured correctly.
    wrapper.addEventListener(
      "shown.bs.modal",
      () => {
        if (isGroupOnly || isGroupAndRole) {
          const groupEl = wrapper.querySelector('[data-group-select="group"]');

          // Fetch all groups and populate the TomSelect
          request = window.CRM.groups.get();
          request.fail(closeOnLoadFailure).done((rdata) => {
            const groupOptions = rdata.map((item) => ({
              text: item.Name,
              id: String(item.Id),
            }));

            groupSelectInstance = new TomSelect(groupEl, {
              valueField: "id",
              labelField: "text",
              searchField: "text",
              options: groupOptions,
              placeholder: i18next.t("Search groups..."),
              items: [],
              dropdownParent: "body",
              onChange: (value) => {
                selectedGroupId = value || null;
                updateConfirmState();

                if (!isGroupAndRole) return;

                // Disable confirm while roles are loading to prevent premature submit
                confirmBtn.disabled = true;
                request?.abort();
                roleWrapper.classList.add("d-none");

                // When the user selects a group, load its roles
                const roleEl = wrapper.querySelector('[data-group-select="role"]');
                if (roleEl && roleEl.tomselect) {
                  roleEl.tomselect.destroy();
                  roleSelectInstance = null;
                }
                selectedRoleId = null;

                if (!value) {
                  return;
                }

                request = window.CRM.groups.getRoles(value);
                request.fail(closeOnLoadFailure).done((roles) => {
                  if (!roles || roles.length === 0) {
                    // Group has no roles — hide the role picker and allow confirm
                    confirmBtn.disabled = false;
                    return;
                  }

                  // Auto-select the only role when there is exactly one
                  if (roles.length === 1) {
                    selectedRoleId = String(roles[0].OptionId);
                    confirmBtn.disabled = false;
                    return;
                  }

                  // Multiple roles — show the role picker
                  roleWrapper.classList.remove("d-none");

                  const roleOptions = roles.map((r) => ({
                    // i18next-disable-next-line
                    text: i18next.t(r.OptionName),
                    id: String(r.OptionId),
                  }));
                  selectedRoleId = roleOptions[0].id; // default to first role
                  roleSelectInstance = new TomSelect(roleEl, {
                    valueField: "id",
                    labelField: "text",
                    searchField: "text",
                    options: roleOptions,
                    items: [selectedRoleId],
                    dropdownParent: "body",
                    onChange: (v) => {
                      selectedRoleId = v || null;
                      updateConfirmState();
                    },
                  });
                  confirmBtn.disabled = false;
                });
              },
            });
          });
        }

        if (isRoleOnly) {
          // Role-only: load roles for the pre-supplied GroupID
          const roleEl = wrapper.querySelector('[data-group-select="role"]');
          request = window.CRM.groups.getRoles(selectOptions.GroupID);
          request.fail(closeOnLoadFailure).done((roles) => {
            if (!roles || roles.length === 0) {
              // No roles configured — allow proceed; caller receives RoleID: null
              noRolesAvailable = true;
              confirmBtn.disabled = false;
              return;
            }
            const roleOptions = roles.map((r) => ({
              // i18next-disable-next-line
              text: i18next.t(r.OptionName),
              id: String(r.OptionId),
            }));
            selectedRoleId = roleOptions[0].id;
            roleSelectInstance = new TomSelect(roleEl, {
              valueField: "id",
              labelField: "text",
              searchField: "text",
              options: roleOptions,
              items: [selectedRoleId],
              dropdownParent: "body",
              onChange: (v) => {
                selectedRoleId = v || null;
                updateConfirmState();
              },
            });
            confirmBtn.disabled = false;
          });
        }
      },
      { once: true },
    );

    // Confirm button handler
    confirmBtn.addEventListener("click", () => {
      if (isGroupOnly) {
        if (!selectedGroupId) {
          window.CRM.notify(i18next.t("Please select a group."), { type: "warning", delay: 3000 });
          return;
        }
        bsModal.hide();
        selectionCallback({ GroupID: selectedGroupId });
      } else if (isRoleOnly) {
        if (!selectedRoleId && !noRolesAvailable) {
          window.CRM.notify(i18next.t("Please select a role."), { type: "warning", delay: 3000 });
          return;
        }
        bsModal.hide();
        selectionCallback({ RoleID: selectedRoleId });
      } else {
        // Group + Role
        if (!selectedGroupId) {
          window.CRM.notify(i18next.t("Please select a group."), { type: "warning", delay: 3000 });
          return;
        }
        bsModal.hide();
        selectionCallback({ GroupID: selectedGroupId, RoleID: selectedRoleId });
      }
    });

    bsModal.show();
  },
});

window.CRM.system = {
  handlejQAJAXError: (jqXHR, textStatus, errorThrown, suppressErrorDialog) => {
    if (jqXHR.status === 401 && !window.CRM.keepPageOnSignOut) {
      window.location = window.CRM.root + "/session/begin";
      return;
    }
    if (textStatus === "abort" || suppressErrorDialog) {
      return;
    }
    let parsedResponse = null;
    try {
      parsedResponse = JSON.parse(jqXHR.responseText);
    } catch (_err) {
      parsedResponse = null;
    }
    const message =
      (parsedResponse && (parsedResponse.message || parsedResponse.error || parsedResponse.msg)) ||
      `${textStatus || i18next.t("Error")} ${errorThrown || ""}`.trim() ||
      i18next.t("Unknown error");
    if (window.CRM && typeof window.CRM.notify === "function") {
      window.CRM.notify(message, { type: "danger", delay: 6000 });
    }
  },
};

window.CRM.dashboard = {
  /**
   * Topic count for the nav badge. The feedback page renders its own list.
   * Any signed-in staff user. Hidden when the count is zero.
   */
  loadCommunityFeedback: () => {
    const badge = document.getElementById("communityFeedbackCount");
    if (!badge || document.getElementById("communityFeedbackList")) {
      return;
    }
    window.CRM.APIRequest({
      method: "GET",
      path: "community-feedback",
      suppressErrorDialog: true,
    }).done((data) => {
      const items = Array.isArray(data.items) ? data.items : [];
      const count = Number(data.count) || items.length;
      badge.innerText = String(count);
      badge.classList.toggle("d-none", count === 0);
    });
  },
};

// window.CRM.copyToClipboard is installed by the skin bundle
// (webpack/skin-core.js), which loads before this file
// (src/Include/partials/head-assets.php); its transport is the shared helper
// in webpack/common/copy-to-clipboard.ts.
