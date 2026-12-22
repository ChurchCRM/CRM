import { confirmAction } from "./common/confirm-action";
import { escapeHtml } from "./utils/escape-html";

window.CRM.onLocalesReady(() => {
  const selectAll = document.getElementById("eventSelectAll");
  const deleteButton = document.getElementById("eventBulkDelete");
  const counter = document.getElementById("eventSelectedCount");
  if (!selectAll || !deleteButton || !counter) return;

  const boxes = () => Array.from(document.querySelectorAll(".event-select"));
  const selectedIds = () =>
    boxes()
      .filter((box) => box.checked)
      .map((box) => Number(box.value));

  const refresh = () => {
    const all = boxes();
    const count = selectedIds().length;
    deleteButton.disabled = count === 0;
    counter.textContent = count === 0 ? "" : i18next.t("{{count}} selected", { count });
    selectAll.checked = all.length > 0 && count === all.length;
    selectAll.indeterminate = count > 0 && count < all.length;
  };

  selectAll.addEventListener("change", () => {
    boxes().forEach((box) => {
      box.checked = selectAll.checked;
    });
    refresh();
  });
  document.addEventListener("change", (e) => {
    if (e.target.closest(".event-select")) refresh();
  });

  const summaryHtml = (impact) => {
    const rows = impact.events
      .map((row) => {
        const note = row.refusal
          ? `<div class="text-danger small">${escapeHtml(row.refusal)}</div>`
          : `<span class="badge bg-secondary-lt ms-2">${i18next.t("{{count}} attendance records", { count: row.attendance })}</span>`;
        return `<li>${escapeHtml(row.title)}${note}</li>`;
      })
      .join("");
    return `<ul class="mb-3">${rows}</ul>`;
  };

  deleteButton.addEventListener("click", () => {
    const ids = selectedIds();
    if (ids.length === 0) return;

    window.CRM.APIRequest({ method: "POST", path: "events/delete-preview", data: JSON.stringify({ ids }) }).done(
      (impact) => {
        if (impact.refusedCount > 0) {
          window.CRM.alertAction(
            i18next.t("These events cannot be deleted"),
            `${summaryHtml(impact)}${i18next.t("Deselect the events that are refused, then try again. Nothing was deleted.")}`,
          );
          return;
        }

        confirmAction(
          i18next.t("Delete {{count}} events?", { count: impact.events.length }),
          `${summaryHtml(impact)}<p class="mb-0">${i18next.t("This also deletes {{count}} attendance records. This cannot be undone.", { count: impact.attendanceTotal })}</p>`,
          () => {
            window.CRM.APIRequest({ method: "POST", path: "events/bulk-delete", data: JSON.stringify({ ids }) }).done(
              () => {
                window.location.reload();
              },
            );
          },
          {
            confirmLabel: `<i class="fa-solid fa-trash"></i> ${i18next.t("Delete")}`,
            cancelLabel: `<i class="fa-solid fa-xmark"></i> ${i18next.t("Cancel")}`,
          },
        );
      },
    );
  });

  refresh();
});
