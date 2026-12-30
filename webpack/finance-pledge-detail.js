import { confirmAction, promptAction } from "./common/confirm-action";

const CLEARED_KEY = "churchcrm_payment_problem_cleared";

window.CRM.onLocalesReady(() => {
  const ROOT = window.CRM.root;
  const config = window.CRM.pledgeDetail;

  try {
    if (window.sessionStorage.getItem(CLEARED_KEY) === config.groupKey) {
      window.sessionStorage.removeItem(CLEARED_KEY);
      window.CRM.notify(window.CRM.escapeHtml(i18next.t("Problem flag cleared")), { type: "success", delay: 4000 });
    }
  } catch {
    // Storage blocked: the page itself shows the flag is gone.
  }

  const clearProblemBtn = document.getElementById("clearProblemBtn");
  if (clearProblemBtn) {
    clearProblemBtn.addEventListener("click", () => {
      promptAction(
        i18next.t("Clear the problem flag?"),
        async (value) => {
          const note = value.trim();
          if (!note) {
            window.CRM.notify(
              window.CRM.escapeHtml(i18next.t("Enter what you checked before clearing the problem flag.")),
              {
                type: "warning",
                delay: 5000,
              },
            );
            return;
          }
          try {
            const res = await fetch(`${ROOT}/api/payments/${encodeURIComponent(config.groupKey)}/problem/clear`, {
              method: "POST",
              headers: { "Content-Type": "application/json", "X-CSRF-Token": config.csrfToken },
              body: JSON.stringify({ note }),
            });
            if (res.ok) {
              try {
                window.sessionStorage.setItem(CLEARED_KEY, config.groupKey);
              } catch {
                // Storage blocked: the reload still shows the payment without the flag.
              }
              window.location.reload();
              return;
            }
            const data = await res.json().catch(() => ({}));
            const msg = data.message || data.error || i18next.t("Unknown error");
            window.CRM.notify(window.CRM.escapeHtml(msg), { type: "danger", delay: 6000 });
          } catch {
            window.CRM.notify(window.CRM.escapeHtml(i18next.t("Network error, please try again")), {
              type: "danger",
              delay: 4000,
            });
          }
        },
        {
          inputType: "text",
          message: `<p>${window.CRM.escapeHtml(
            i18next.t(
              "The flag will no longer keep this payment off the giving statement, the CSV and the Member Portal.",
            ),
          )}</p><p class="fw-bold mb-0">${window.CRM.escapeHtml(i18next.t("What did you check?"))}</p>`,
          required: true,
          maxlength: config.maxNoteLength,
          pattern: ".*\\S.*",
          confirmLabel: i18next.t("Clear flag"),
          cancelLabel: i18next.t("Cancel"),
        },
      );
    });
  }

  const deleteBtn = document.getElementById("deletePledgeBtn");
  if (deleteBtn) {
    deleteBtn.addEventListener("click", function () {
      const groupKey = this.dataset.groupKey;
      const confirmMsg = config.isPledge
        ? i18next.t("Are you sure you want to permanently delete this pledge record?")
        : i18next.t("Are you sure you want to permanently delete this payment record?");
      confirmAction(i18next.t("Delete"), confirmMsg, async () => {
        try {
          const res = await fetch(ROOT + "/api/payments/" + encodeURIComponent(groupKey), {
            method: "DELETE",
          });
          if (res.ok) {
            window.CRM.notify(window.CRM.escapeHtml(i18next.t("Deleted successfully")), {
              type: "success",
              delay: 4000,
            });
            setTimeout(() => {
              window.location.href = ROOT + "/finance/";
            }, 800);
          } else {
            const data = await res.json().catch(() => ({}));
            const msg = (data && (data.error || data.message)) || i18next.t("Delete failed");
            window.CRM.notify(window.CRM.escapeHtml(msg), { type: "danger", delay: 4000 });
          }
        } catch (err) {
          window.CRM.notify(window.CRM.escapeHtml(i18next.t("Network error, please try again")), {
            type: "danger",
            delay: 4000,
          });
        }
      });
    });
  }
});
