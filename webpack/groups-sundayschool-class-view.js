/**
 * Sunday School Class View — webpack entry
 * Handles DataTable initialization, the roster column picker and class actions.
 */

import { notifyAPIError } from "./api-utils";
import { confirmAction } from "./common/confirm-action";

const HIDDEN_COLUMNS_SETTING = "ui.sundayschool.class.hidden";

document.addEventListener("DOMContentLoaded", () => {
  // Read the column positions before DataTables detaches the hidden headers.
  const columnIndexes = new Map(
    Array.from(document.querySelectorAll("#sundayschool thead th")).flatMap((th, index) =>
      th.dataset.column ? [[th.dataset.column, index]] : [],
    ),
  );
  const columnToggles = Array.from(document.querySelectorAll(".ss-column-toggle"));
  const hiddenColumnKeys = () => columnToggles.filter((toggle) => !toggle.checked).map((toggle) => toggle.value);

  const dataTable = $(".data-table").DataTable({
    columnDefs: [{ targets: hiddenColumnKeys().map((key) => columnIndexes.get(key)), visible: false }],
    ...window.CRM.plugin.dataTable,
    // column().visible() ignores Responsive, so columns collapsed on a narrow screen still export.
    buttons: window.CRM.plugin.dataTable.buttons.map((button) => ({
      ...button,
      exportOptions: {
        ...button.exportOptions,
        columns: (index, _data, header) => dataTable.column(index).visible() && !header.classList.contains("no-export"),
      },
    })),
  });

  columnToggles.forEach((toggle) => {
    toggle.addEventListener("change", () => {
      dataTable.column(columnIndexes.get(toggle.value)).visible(toggle.checked);
      window.CRM.APIRequest({
        method: "POST",
        path: `user/${window.CRM.userId}/setting/${HIDDEN_COLUMNS_SETTING}`,
        data: JSON.stringify({ value: hiddenColumnKeys().join(",") }),
        suppressErrorDialog: true,
      }).fail((jqXHR) => {
        notifyAPIError(jqXHR, i18next.t("Failed to save settings"));
      });
    });
  });

  // Remove student from class
  $(document).on("click", ".remove-from-class", function () {
    const $btn = $(this);
    const groupId = $btn.data("group-id");
    const personId = $btn.data("person-id");
    const personName = String($btn.data("person-name") || "");

    confirmAction(
      "",
      i18next.t("Remove {{personName}} from this class?", { personName }),
      () => {
        $.ajax({
          method: "DELETE",
          url: `${window.CRM.root}/api/groups/${groupId}/removeperson/${personId}`,
        })
          .done(() => {
            window.CRM.notify(i18next.t("Person removed from class."), { type: "success", delay: 3000 });
            dataTable.row($btn.closest("tr")).remove().draw();
          })
          .fail((jqXHR) => {
            notifyAPIError(jqXHR, i18next.t("Failed to remove from class. Please try again."));
          });
      },
      { tone: "warning", confirmLabel: i18next.t("Remove"), cancelLabel: i18next.t("Cancel") },
    );
  });

  // ─── Quick Create Today's Event button ───────────────────────────────
  // One-click creates a Sunday School event for today, auto-linking the
  // current class group so a Kiosk can pull the roster. Backed by
  // POST /api/events/quick-create which is idempotent (returns existing
  // event if one already exists for the same type+date).
  $(document).on("click", "#quickCreateTodaysEventBtn", function () {
    const $btn = $(this);
    const groupId = parseInt($btn.data("group-id"), 10);
    if (!groupId) return;

    $btn
      .prop("disabled", true)
      .html(`<span class="spinner-border spinner-border-sm me-1"></span>${i18next.t("Creating...")}`);

    window.CRM.APIRequest({
      method: "POST",
      path: "events/quick-create",
      data: JSON.stringify({ groupId: groupId }),
      suppressErrorDialog: true,
    })
      .done((resp) => {
        const eventId = resp?.eventId;
        const wasCreated = resp?.created;
        if (!eventId) {
          window.CRM.notify(i18next.t("Failed to create event. Please try again."), {
            type: "danger",
            delay: 5000,
          });
          $btn
            .prop("disabled", false)
            .html(`<i class="fa-solid fa-plus me-1"></i>${i18next.t("Create Today's Event")}`);
          return;
        }
        window.CRM.notify(
          wasCreated
            ? i18next.t("Event created. Redirecting to check-in...")
            : i18next.t("Event already exists. Redirecting to check-in..."),
          { type: "success", delay: 2500 },
        );
        // Land directly on the check-in page so the volunteer can take attendance
        setTimeout(() => {
          window.location.href = `${window.CRM.root}/event/checkin/${eventId}`;
        }, 600);
      })
      .fail((jqXHR) => {
        notifyAPIError(jqXHR, i18next.t("Failed to create event."));
        $btn.prop("disabled", false).html(`<i class="fa-solid fa-plus me-1"></i>${i18next.t("Create Today's Event")}`);
      });
  });
});
