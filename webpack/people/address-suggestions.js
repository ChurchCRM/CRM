/**
 * Accept and Dismiss for geocoding address suggestions: the banner on a family
 * or person page, and the review list at /people/address-suggestions.
 */
import { fetchAPIJSON } from "../api-utils";
import { confirmAction } from "../common/confirm-action";

const t = (key, opts) => (window.i18next ? window.i18next.t(key, opts) : key);

const resolve = (item, action, token) =>
  fetchAPIJSON(`address-suggestions/${item.dataset.addressSuggestion}/${action}`, {
    method: "POST",
    headers: { "Content-Type": "application/json", "X-CSRF-Token": token },
  });

const failed = () => window.CRM.notify(t("The address suggestion could not be saved"), { type: "danger" });

function initBanner(banner) {
  banner.addEventListener("click", (event) => {
    const button = event.target.closest("[data-suggestion-action]");
    if (!button) return;

    const action = button.dataset.suggestionAction;
    const buttons = banner.querySelectorAll("[data-suggestion-action]");
    for (const b of buttons) b.disabled = true;

    resolve(banner, action, banner.dataset.csrfToken)
      .then(() => (action === "accept" ? window.location.reload() : banner.remove()))
      .catch(() => {
        for (const b of buttons) b.disabled = false;
        failed();
      });
  });
}

function initList(list) {
  const selectAll = document.getElementById("addressSuggestionSelectAll");
  const acceptSelected = document.getElementById("addressSuggestionAcceptSelected");
  const rows = () => [...list.querySelectorAll("[data-address-suggestion]")];
  const selected = () => rows().filter((row) => row.querySelector("[data-suggestion-select]").checked);

  const refresh = () => {
    const total = rows().length;
    if (acceptSelected) acceptSelected.disabled = selected().length === 0;
    if (selectAll) selectAll.checked = total > 0 && selected().length === total;
    if (total === 0) {
      list.querySelector("[data-suggestion-toolbar]")?.remove();
      document.getElementById("addressSuggestionEmpty").classList.remove("d-none");
    }
  };

  const resolveRow = (row, action) =>
    resolve(row, action, list.dataset.csrfToken).then(() => {
      row.remove();
      refresh();
    });

  list.addEventListener("change", (event) => {
    if (event.target === selectAll) {
      for (const row of rows()) row.querySelector("[data-suggestion-select]").checked = selectAll.checked;
    }
    refresh();
  });

  list.addEventListener("click", (event) => {
    const button = event.target.closest("[data-suggestion-action]");
    if (!button) return;

    button.disabled = true;
    resolveRow(button.closest("[data-address-suggestion]"), button.dataset.suggestionAction).catch(() => {
      button.disabled = false;
      failed();
    });
  });

  acceptSelected?.addEventListener("click", () => {
    const batch = selected();
    confirmAction(
      t("Accept Selected"),
      t("Update {{total}} addresses with the suggested values?", { total: batch.length }),
      async () => {
        acceptSelected.disabled = true;
        let errors = 0;
        // One at a time: each accept saves a record and its timeline note.
        for (const row of batch) {
          await resolveRow(row, "accept").catch(() => errors++);
        }
        refresh();
        if (errors > 0) failed();
      },
      { tone: "primary", confirmLabel: t("Accept"), cancelLabel: t("Cancel") },
    );
  });
}

const banner = document.getElementById("addressSuggestionBanner");
if (banner) initBanner(banner);

const list = document.getElementById("addressSuggestionList");
if (list) initList(list);
