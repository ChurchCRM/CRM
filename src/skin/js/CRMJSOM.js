/*
 * ChurchCRM JavaScript Object Model Initialization Script
 */

// Ensure jQuery is available — churchcrm.min.js sets window.jQuery globally
if (!window.jQuery) {
  console.warn("[CRMJSOM] jQuery not available at script load time");
}

/**
 * Escape HTML special characters to prevent XSS when inserting user data into DOM
 * GHSA-8r36-fvxj-26qv: Used to sanitize property values before rendering
 * @param {string} text - The text to escape
 * @returns {string} - HTML-escaped text safe for DOM insertion
 */
window.CRM.escapeHtml = (text) => {
  if (text === null || text === undefined) {
    return "";
  }
  const div = document.createElement("div");
  div.textContent = text;
  return div.innerHTML;
};
/**
 * Escape text for safe insertion into HTML attribute values (e.g. title="...", value="...").
 * Extends escapeHtml to also encode double and single quotes so attackers cannot
 * break out of a quoted attribute context.
 * GHSA-369j-c5w2-48m4: attribute-context escaping for dashboard DataTables render callbacks
 * @param {string} text - The text to escape
 * @returns {string} - Text safe for use inside HTML attribute values
 */
window.CRM.escapeAttribute = (text) => {
  if (text === null || text === undefined) {
    return "";
  }
  return window.CRM.escapeHtml(text).replace(/"/g, "&quot;").replace(/'/g, "&#39;");
};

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

window.CRM.groups = {
  get: () =>
    window.CRM.APIRequest({
      path: "groups/",
      method: "GET",
    }),
  getRoles: (GroupID) =>
    window.CRM.APIRequest({
      path: "groups/" + GroupID + "/roles",
      method: "GET",
    }),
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
  addPerson: (GroupID, PersonID, RoleID) => {
    const params = {
      method: "POST",
      path: "groups/" + GroupID + "/addperson/" + PersonID,
    };
    if (RoleID) {
      params.data = JSON.stringify({
        RoleID: RoleID,
      });
    }
    return window.CRM.APIRequest(params);
  },
  removePerson: (GroupID, PersonID) =>
    window.CRM.APIRequest({
      method: "DELETE", // define the type of HTTP verb we want to use (POST for our form)
      path: "groups/" + GroupID + "/removeperson/" + PersonID,
    }),
  addGroup: (callbackM) => {
    window.CRM.promptAction(
      i18next.t("Add a Group Name"),
      (result) => {
        if (!result) {
          return;
        }
        window.CRM.APIRequest({
          method: "POST",
          path: "groups/",
          data: JSON.stringify({ groupName: result }),
        }).done((data) => {
          if (callbackM) {
            callbackM(data);
          }
        });
      },
      { value: i18next.t("Default Name Group") },
    );
  },
};

window.CRM.system = {
  runTimerJobs: () => {
    window.CRM.APIRequest({
      method: "POST",
      path: "background/timerjobs",
      suppressErrorDialog: true,
    });
  },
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
   * Load event counters once on page load (birthdays, anniversaries, events today)
   */
  loadEventCounters: () => {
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
  },

  /**
   * Load open deposit count once on page load
   * Used by Finance menu badge to show real-time count of open deposits
   */
  loadOpenDepositCount: () => {
    const el = document.getElementById("openDeposits");
    if (!el) return; // Finance menu not present for this user
    window.CRM.APIRequest({
      method: "GET",
      path: "deposits/open-count",
      suppressErrorDialog: true,
    }).done((data) => {
      el.innerText = data.count;
    });
  },

  /**
   * Show the number of self-registrations awaiting review on the People menu badge
   * and on the home dashboard card.
   */
  loadSelfRegisterPendingCount: () => {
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
  },

  /**
   * Load active fundraiser count once on page load for menu badge.
   * Replaces session-cached count, ensuring always fresh data.
   */
  /**
   * Topic count for the Support menu, and the topic cards on the feedback page.
   * Any signed-in staff user. Hidden when the count is zero.
   */
  loadCommunityFeedback: () => {
    const badge = document.getElementById("communityFeedbackCount");
    const list = document.getElementById("communityFeedbackList");
    if (!badge && !list) return;
    window.CRM.APIRequest({
      method: "GET",
      path: "community-feedback",
      suppressErrorDialog: true,
    })
      .done((data) => {
        const items = Array.isArray(data.items) ? data.items : [];
        const count = Number(data.count) || items.length;
        if (badge) {
          badge.innerText = String(count);
          badge.classList.toggle("d-none", count === 0);
        }
        if (list) {
          window.CRM.dashboard.renderCommunityFeedback(list, items);
        }
      })
      .fail(() => {
        if (list) {
          window.CRM.dashboard.renderCommunityFeedback(list, []);
        }
      });
  },

  renderCommunityFeedback: (list, items) => {
    list.replaceChildren();
    if (items.length === 0) {
      const col = document.createElement("div");
      col.className = "col-12";
      const card = document.createElement("div");
      card.className = "card";
      const body = document.createElement("div");
      body.className = "card-body";
      const empty = document.createElement("p");
      empty.textContent = list.dataset.empty || "";
      const link = document.createElement("a");
      link.className = "btn btn-outline-primary";
      link.target = "_blank";
      link.rel = "noopener noreferrer";
      link.href = list.dataset.discussionsUrl || "https://github.com/ChurchCRM/CRM/discussions";
      link.textContent = list.dataset.viewAll || "";
      body.append(empty, link);
      card.append(body);
      col.append(card);
      list.append(col);
      return;
    }

    items.forEach((item) => {
      const col = document.createElement("div");
      col.className = "col-12";
      const card = document.createElement("div");
      card.className = "card h-100";
      const body = document.createElement("div");
      body.className = "card-body d-flex flex-column";
      if (item.category) {
        const badge = document.createElement("span");
        badge.className = "badge bg-primary align-self-start mb-2";
        badge.textContent = item.category;
        body.append(badge);
      }
      const title = document.createElement("h3");
      title.className = "card-title";
      title.textContent = item.title || "";
      const summary = document.createElement("p");
      summary.className = "text-body-secondary flex-fill";
      summary.textContent = item.summary || "";
      const link = document.createElement("a");
      link.className = "btn btn-primary mt-auto";
      link.target = "_blank";
      link.rel = "noopener noreferrer";
      link.href = item.discussionUrl || "#";
      link.textContent = list.dataset.voteLabel || "";
      body.append(title, summary, link);
      card.append(body);
      col.append(card);
      list.append(col);
    });
  },

  loadFundraiserCount: () => {
    const el = document.getElementById("activeFundraisers");
    if (!el) return; // Fundraiser menu badge not present for this user (feature disabled or no permission)
    window.CRM.APIRequest({
      method: "GET",
      path: "fundraisers/active-count",
      suppressErrorDialog: true,
    }).done((data) => {
      el.innerText = data.count;
    });
  },
};

// ─────────────────────────────────────────────────────────────────────────────
// Row action menus.
//
// The entity renderers describe item lists for the shared action menu builder.
// ─────────────────────────────────────────────────────────────────────────────
(function setupActionMenuBuilders() {
  /**
   * The Add/Remove-from-Cart item the person and family menus share verbatim.
   * cart.js's delegated `.AddToCart` / `.RemoveFromCart` handlers and its
   * `updateButtonState()` depend on this exact class / data / `.cart-label` shape.
   *
   * @param {number} id
   * @param {"person"|"family"} cartType
   * @param {boolean} inCart
   * @returns {CRMActionMenuItem}
   */
  const cartItem = (id, cartType, inCart) => ({
    type: "button",
    classBeforeType: true,
    className: inCart ? "RemoveFromCart text-danger" : "AddToCart",
    icon: inCart ? "fa-solid fa-box-open" : "fa-solid fa-cart-shopping",
    label: inCart ? i18next.t("Remove from Cart") : i18next.t("Add to Cart"),
    labelClass: "cart-label",
    data: {
      "cart-id": id,
      "cart-type": cartType,
      "label-add": i18next.t("Add to Cart"),
      "label-remove": i18next.t("Remove from Cart"),
    },
  });

  const canEditRecords = () => Boolean(window.CRM.permissions?.editRecords);

  /**
   * Render a standard person action dropdown menu.
   * Standard order: View → Edit → [View Family] → [divider] → Cart → [divider → extra items] → [divider → Delete]
   * @param {number} personId
   * @param {string} personName - Used in delete confirmation
   * @param {Object} [options]
   * @param {boolean} [options.inCart=false] - Whether person is already in cart
   * @param {number} [options.familyId] - When set, adds a "View Family" item after Edit
   * @param {CRMActionMenuItem[]} [options.extraItems] - Page-specific items added after Cart
   * @param {boolean} [options.omitDelete=false] - Leave out Delete, for lists that manage a relationship rather than the person
   * @returns {string} HTML string
   */
  window.CRM.renderPersonActionMenu = (personId, personName, options) => {
    options = options || {};
    const root = window.CRM.root;
    return window.CRM.buildActionMenu([
      options.needsReview &&
        canEditRecords() && {
          type: "button",
          className: "approve-review",
          icon: "fa-solid fa-check",
          label: i18next.t("Approve"),
          data: { "entity-type": "person", "entity-id": personId },
        },
      options.needsReview && canEditRecords() && { type: "divider" },
      {
        type: "link",
        href: `${root}/people/view/${personId}`,
        icon: "fa-solid fa-eye",
        label: i18next.t("View"),
      },
      canEditRecords() && {
        type: "link",
        href: `${root}/PersonEditor.php?PersonID=${personId}`,
        icon: "fa-solid fa-pencil",
        label: i18next.t("Edit"),
      },
      options.familyId && {
        type: "link",
        href: `${root}/people/family/${options.familyId}`,
        icon: "fa-solid fa-users",
        label: i18next.t("View Family"),
      },
      { type: "divider" },
      cartItem(personId, "person", options.inCart || false),
      ...(options.extraItems?.length ? [{ type: "divider" }, ...options.extraItems] : []),
      !options.omitDelete && { type: "divider" },
      !options.omitDelete && {
        type: "button",
        danger: true,
        className: "delete-person",
        icon: "fa-solid fa-trash",
        label: i18next.t("Delete"),
        data: { person_id: personId, person_name: personName || "" },
        disabledReason: window.CRM.personDeleteBlocked?.[personId],
      },
    ]);
  };

  /**
   * Render a standard family action dropdown menu.
   * Standard order: View → Edit → [divider] → Cart → [divider] → Delete
   * @param {number} familyId
   * @param {string} familyName - Used in delete confirmation
   * @param {Object} [options]
   * @param {boolean} [options.inCart=false] - Whether family is already in cart
   * @returns {string} HTML string
   */
  window.CRM.renderFamilyActionMenu = (familyId, familyName, options) => {
    options = options || {};
    const root = window.CRM.root;
    return window.CRM.buildActionMenu([
      options.needsReview &&
        canEditRecords() && {
          type: "button",
          className: "approve-review",
          icon: "fa-solid fa-check",
          label: i18next.t("Approve"),
          data: { "entity-type": "family", "entity-id": familyId },
        },
      options.needsReview && canEditRecords() && { type: "divider" },
      {
        type: "link",
        href: `${root}/people/family/${familyId}`,
        icon: "fa-solid fa-eye",
        label: i18next.t("View"),
      },
      canEditRecords() && {
        type: "link",
        href: `${root}/FamilyEditor.php?FamilyID=${familyId}`,
        icon: "fa-solid fa-pencil",
        label: i18next.t("Edit"),
      },
      { type: "divider" },
      cartItem(familyId, "family", options.inCart || false),
      { type: "divider" },
      {
        type: "button",
        danger: true,
        className: "delete-family",
        icon: "fa-solid fa-trash",
        label: i18next.t("Delete"),
        data: { family_id: familyId, family_name: familyName || "" },
      },
    ]);
  };

  /**
   * Render a standard event action dropdown menu.
   * Standard order: View → Edit → Check-in → [divider] → Activate/Deactivate → [divider] → Delete
   *
   * @param {number} eventId
   * @param {string} eventTitle - Used in delete confirmation
   * @param {Object} [options]
   * @param {boolean} [options.inactive=false] - Current event status (controls Activate vs Deactivate)
   * @returns {string} HTML string
   */
  window.CRM.renderEventActionMenu = (eventId, eventTitle, options) => {
    options = options || {};
    const root = window.CRM.root;
    const inactive = options.inactive || false;
    return window.CRM.buildActionMenu([
      {
        type: "link",
        href: `${root}/event/view/${eventId}`,
        icon: "fa-solid fa-eye",
        label: i18next.t("View"),
      },
      {
        type: "link",
        href: `${root}/event/editor/${eventId}`,
        icon: "fa-solid fa-pencil",
        label: i18next.t("Edit"),
      },
      {
        type: "link",
        href: `${root}/event/checkin/${eventId}`,
        icon: "fa-solid fa-clipboard-check",
        label: i18next.t("Check-in"),
      },
      { type: "divider" },
      inactive
        ? {
            type: "button",
            className: "activate-event",
            icon: "fa-solid fa-circle-check",
            label: i18next.t("Activate"),
            data: { event_id: eventId },
          }
        : {
            type: "button",
            className: "deactivate-event",
            icon: "fa-solid fa-circle-xmark",
            label: i18next.t("Deactivate"),
            data: { event_id: eventId },
          },
      { type: "divider" },
      {
        type: "button",
        danger: true,
        className: "delete-event",
        icon: "fa-solid fa-trash",
        label: i18next.t("Delete"),
        data: { event_id: eventId, event_title: eventTitle || "" },
      },
    ]);
  };
})();

// Global delegated handlers for .delete-event / .activate-event / .deactivate-event
// rendered by renderEventActionMenu in DataTables and PHP templates.
(function setupEventActionHandlers() {
  function register() {
    if (!window.jQuery) return;
    const $ = window.jQuery;

    $(document).on("click", ".delete-event", function (e) {
      e.preventDefault();
      e.stopPropagation();
      const $btn = $(this);
      const eventId = $btn.data("event_id");
      // jQuery's .data() returns the browser-decoded attribute value, so the
      // attribute escaping buildActionMenu() applied is undone here. Re-escape
      // before embedding into the bootbox HTML message to prevent XSS.
      const eventTitle = window.CRM.escapeHtml(String($btn.data("event_title") || ""));
      window.CRM.confirmAction(
        i18next.t("Delete this event?"),
        i18next.t("Deleting an event will also delete all attendance counts. This cannot be undone.") +
          " <b>" +
          eventTitle +
          "</b>",
        () => {
          window.CRM.APIRequest({ method: "DELETE", path: "events/" + eventId }).done(() => {
            location.reload();
          });
        },
        {
          confirmLabel: '<i class="fa-solid fa-trash"></i>' + i18next.t("Delete"),
          cancelLabel: '<i class="fa-solid fa-xmark"></i>' + i18next.t("Cancel"),
        },
      );
    });

    function setEventStatus(eventId, active) {
      window.CRM.APIRequest({
        method: "POST",
        path: "events/" + eventId + "/status",
        data: JSON.stringify({ active: active }),
      }).done(() => {
        location.reload();
      });
    }

    $(document).on("click", ".activate-event", function (e) {
      e.preventDefault();
      e.stopPropagation();
      setEventStatus($(this).data("event_id"), true);
    });

    $(document).on("click", ".deactivate-event", function (e) {
      e.preventDefault();
      e.stopPropagation();
      setEventStatus($(this).data("event_id"), false);
    });
  }
  if (window.CRM && window.CRM.localesLoaded) {
    register();
  } else {
    window.addEventListener("CRM.localesReady", register, { once: true });
  }
})();

// Global delegated handler for .delete-person buttons (rendered in DataTables or PHP templates).
// Set up after locales are ready so i18next.t() is available in the confirmation dialog.
(function setupPersonDeleteHandler() {
  function register() {
    if (!window.jQuery) return;
    window.jQuery(document).on("click", ".delete-person", function (e) {
      e.preventDefault();
      e.stopPropagation();
      const $btn = window.jQuery(this);
      if ($btn.attr("aria-disabled") === "true") {
        window.CRM.alertAction("", window.CRM.escapeHtml(String($btn.attr("title") || "")));
        return;
      }
      const personId = $btn.data("person_id");
      const personName = $btn.data("person_name");
      window.CRM.confirmAction(
        i18next.t("Delete this person?"),
        i18next.t("Do you want to delete this person?  This cannot be undone.") +
          " <b>" +
          window.CRM.escapeHtml(String(personName || "")) +
          "</b>",
        () => {
          window.CRM.APIRequest({ method: "DELETE", path: "person/" + personId }).done(() => {
            window.location.href = window.CRM.root + "/people/list";
          });
        },
        {
          confirmLabel: '<i class="fa-solid fa-trash"></i>' + i18next.t("Delete"),
          cancelLabel: '<i class="fa-solid fa-xmark"></i>' + i18next.t("Cancel"),
        },
      );
    });
  }
  if (window.CRM && window.CRM.localesLoaded) {
    register();
  } else {
    window.addEventListener("CRM.localesReady", register, { once: true });
  }
})();

// Global delegated handler for .delete-family buttons (rendered in DataTables or PHP templates).
// Set up after locales are ready so i18next.t() is available in the confirmation dialog.
(function setupFamilyDeleteHandler() {
  function register() {
    if (!window.jQuery) return;
    window.jQuery(document).on("click", ".delete-family", function (e) {
      e.preventDefault();
      e.stopPropagation();
      const $btn = window.jQuery(this);
      const familyId = $btn.data("family_id");
      const familyName = $btn.data("family_name");
      window.CRM.confirmAction(
        i18next.t("Delete this family?"),
        "<p class='fw-bold'>" +
          window.CRM.escapeHtml(String(familyName || "")) +
          "</p>" +
          i18next.t("This will permanently delete the family record and its notes. This cannot be undone.") +
          "<br><br><label class='form-check'><input type='checkbox' class='form-check-input' id='deleteFamilyMembersToo'> " +
          i18next.t("Also delete family members") +
          "</label>",
        () => {
          const deleteMembers = document.getElementById("deleteFamilyMembersToo")?.checked === true;
          const path = "family/" + familyId + (deleteMembers ? "?deleteMembers=true" : "");
          window.CRM.APIRequest({ method: "DELETE", path: path }).done(() => {
            window.location.href = window.CRM.root + "/people/family";
          });
        },
        {
          confirmLabel: '<i class="fa-solid fa-trash"></i>' + i18next.t("Delete"),
          cancelLabel: '<i class="fa-solid fa-xmark"></i>' + i18next.t("Cancel"),
        },
      );
    });
  }
  if (window.CRM && window.CRM.localesLoaded) {
    register();
  } else {
    window.addEventListener("CRM.localesReady", register, { once: true });
  }
})();

// window.CRM.copyToClipboard is installed by the skin bundle
// (webpack/skin-core.js), which loads before this file
// (src/Include/partials/head-assets.php); its transport is the shared helper
// in webpack/common/copy-to-clipboard.ts.
