import { notifyError } from "./common/notify";

$(() => {
  const form = document.getElementById("attendance-import-form");
  const summary = document.getElementById("attendance-import-summary");
  const button = document.getElementById("attendance-import-submit");

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    const data = new FormData(form);
    summary.classList.add("d-none");
    button.disabled = true;

    try {
      const response = await fetch(`${window.CRM.root}/admin/api/import/csv/attendance`, {
        method: "POST",
        body: data,
        credentials: "same-origin",
        headers: { Accept: "application/json" },
      });
      const result = await response.json();
      if (!response.ok) {
        notifyError(window.CRM.escapeHtml(result.message || i18next.t("Import failed. Please try again.")));
        return;
      }
      showSummary(result, data.get("eventId"));
    } catch (_e) {
      notifyError(i18next.t("Import failed. Please try again."));
    } finally {
      button.disabled = false;
    }
  });
  form.dataset.ready = "true";

  function showSummary(result, eventId) {
    document.getElementById("summary-checked-in").textContent = result.checkedIn;
    document.getElementById("summary-already").textContent = result.alreadyCheckedIn;
    document.getElementById("summary-not-found").textContent = result.notFound;
    document.getElementById("unmatched-ids").replaceChildren(
      ...result.unmatchedIds.map((id) => {
        const item = document.createElement("code");
        item.textContent = id;
        return item;
      }),
    );
    document.getElementById("unmatched").classList.toggle("d-none", result.notFound === 0);
    document.getElementById("summary-view-event").href = `${window.CRM.root}/event/checkin/${eventId}`;
    summary.classList.remove("d-none");
  }
});
