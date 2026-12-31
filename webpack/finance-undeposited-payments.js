import { buildAPIUrl } from "./api-utils";
import { confirmAction } from "./common/confirm-action";
import { notifyError, notifySuccess } from "./common/notify";
import { escapeHtml } from "./utils/escape-html";

/**
 * Finance → Payments Not on a Deposit (/finance/payment/undeposited): the paged list, the
 * imported-history switch, and adding the ticked payments to an open deposit
 * (POST /api/deposits/{id}/payments, all or none).
 */
/** The church's money format as plain text; currency.format() returns it HTML-escaped. */
function moneyText(cents) {
  const holder = document.createElement("div");
  holder.innerHTML = window.CRM.currency.format(cents / 100);
  return holder.textContent ?? "";
}

function init() {
  const config = window.undepositedPaymentsConfig ?? {};
  const form = document.getElementById("undepositedFilters");
  document.getElementById("undepositedImported")?.addEventListener("change", () => form?.requestSubmit());

  const $table = $("#undepositedPayments");
  if ($table.length === 0) {
    return;
  }
  for (const element of document.querySelectorAll('#undepositedPayments [data-bs-toggle="tooltip"]')) {
    window.bootstrap?.Tooltip?.getOrCreateInstance(element);
  }

  const tableConfig = {
    order: [[1, "asc"]],
    columnDefs: [
      { targets: [0, 6], orderable: false, searchable: false },
      { targets: 0, responsivePriority: 1 },
      { targets: 1, responsivePriority: 2, type: "string" },
      { targets: 5, responsivePriority: 3 },
      { targets: 2, responsivePriority: 4 },
      { targets: 6, responsivePriority: 5 },
    ],
  };
  $.extend(tableConfig, window.CRM.plugin.dataTable);
  // A tick shares the first cell with the control that opens a row's hidden columns on a phone.
  for (const box of document.querySelectorAll("#undepositedPayments .row-select")) {
    box.addEventListener("click", (event) => event.stopPropagation());
  }
  const table = $table.DataTable(tableConfig);

  const bulk = document.getElementById("undepositedBulk");
  const depositSelect = document.getElementById("undepositedDeposit");
  const addButton = document.getElementById("undepositedAdd");
  const addLabel = document.getElementById("undepositedAddLabel");
  const selectAll = document.getElementById("undepositedSelectAll");

  const rowsOf = (selector) => table.rows({ search: "applied" }).nodes().to$().find(selector);
  const selectedRows = () =>
    table
      .rows()
      .nodes()
      .to$()
      .filter((_, row) => row.querySelector(".row-select:checked") !== null);

  function sync() {
    const selected = selectedRows();
    const count = selected.length;
    bulk?.classList.toggle("d-none", count === 0);
    if (addLabel) {
      addLabel.textContent = i18next.t("Add Payments: {{total}}", { total: count });
    }
    if (addButton) {
      addButton.disabled = count === 0 || !depositSelect?.value;
    }
    if (selectAll) {
      const tickable = rowsOf(".row-select").length;
      const ticked = rowsOf(".row-select:checked").length;
      selectAll.checked = tickable > 0 && ticked === tickable;
      selectAll.indeterminate = ticked > 0 && ticked < tickable;
    }
  }

  $table.on("change", ".row-select", sync);
  selectAll?.addEventListener("change", () => {
    rowsOf(".row-select").prop("checked", selectAll.checked);
    sync();
  });
  depositSelect?.addEventListener("change", sync);
  table.on("draw", sync);

  function updateSummary() {
    const cents = table
      .rows()
      .nodes()
      .toArray()
      .reduce((sum, row) => sum + Number(row.dataset.cents), 0);
    $("#undepositedCount").text(table.rows().count());
    $("#undepositedTotal").text(moneyText(cents));
  }

  async function add(depositId, rows) {
    addButton.disabled = true;
    let response;
    let body = {};
    try {
      response = await fetch(buildAPIUrl(`deposits/${depositId}/payments`), {
        method: "POST",
        headers: { "Content-Type": "application/json", "X-CSRF-Token": config.csrfToken ?? "" },
        body: JSON.stringify({ groupKeys: rows.toArray().map((row) => row.dataset.groupKey) }),
      });
      body = await response.json();
    } catch {
      // A failed request or an answer without JSON is reported below.
    }
    if (!response?.ok) {
      notifyError(escapeHtml(body.message || i18next.t("The payments were not added to the deposit.")));
      sync();
      return;
    }
    table.rows(rows).remove().draw(false);
    updateSummary();
    sync();
    notifySuccess(
      escapeHtml(
        i18next.t("Payments added to deposit #{{deposit}}: {{total}}", { deposit: depositId, total: body.added }),
      ),
    );
  }

  addButton?.addEventListener("click", () => {
    const rows = selectedRows();
    const option = depositSelect?.selectedOptions[0];
    if (rows.length === 0 || !option?.value) {
      return;
    }
    let cents = 0;
    rows.each((_, row) => {
      cents += Number(row.dataset.cents);
    });
    const question = i18next.t("Add the selected payments to deposit #{{deposit}} ({{date}}, {{type}})?", {
      deposit: option.value,
      date: option.dataset.date,
      type: option.dataset.type,
      interpolation: { escapeValue: false },
    });
    const amounts = [
      i18next.t("Payments: {{total}}", { total: rows.length }),
      i18next.t("Total: {{amount}}", { amount: moneyText(cents), interpolation: { escapeValue: false } }),
    ].join(" · ");
    confirmAction(
      i18next.t("Add to Deposit"),
      `<p class="mb-2">${escapeHtml(question)}</p><p class="mb-0 fw-bold">${escapeHtml(amounts)}</p>`,
      () => {
        void add(option.value, rows);
      },
      { tone: "primary", confirmLabel: i18next.t("Add"), cancelLabel: i18next.t("Cancel") },
    );
  });

  sync();
}

if (typeof window.CRM?.onLocalesReady === "function") {
  window.CRM.onLocalesReady(init);
} else {
  document.addEventListener("DOMContentLoaded", init);
}
