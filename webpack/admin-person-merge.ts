/**
 * Admin → Merge Duplicate People: the two person pickers, the Head of Household
 * acknowledgement that follows the family-role pick, and the confirmed merge
 * (POST /admin/api/person-merge), which lands on the kept person's page.
 */
import { buildAdminAPIUrl } from "./api-utils";
import { confirmAction } from "./common/confirm-action";
import { initAllPersonSelects } from "./common/person-select";
import { escapeHtml } from "./utils/escape-html";

const FAMILY_ROLE_PICK = "familyRole";

function t(key: string, values: Record<string, string> = {}): string {
  const fallback = Object.entries(values).reduce((text, [name, value]) => text.split(`{{${name}}}`).join(value), key);
  if (typeof i18next === "undefined" || typeof i18next.t !== "function") {
    return fallback;
  }
  const translated = i18next.t(key, { ...values, interpolation: { escapeValue: false } });
  return translated === undefined || translated === "" || translated === key ? fallback : translated;
}

function picks(form: HTMLFormElement): Record<string, string> {
  const chosen: Record<string, string> = {};
  for (const row of form.querySelectorAll<HTMLElement>("tr[data-pick-key]")) {
    const selected = row.querySelector<HTMLInputElement>("input[type=radio]:checked");
    if (row.dataset.pickKey && selected?.value === "duplicate") {
      chosen[row.dataset.pickKey] = "duplicate";
    }
  }
  return chosen;
}

/** The families left with no Head of Household for the family-role pick that is selected now. */
function headlessText(form: HTMLFormElement): string {
  const takesDuplicateRole = picks(form)[FAMILY_ROLE_PICK] === "duplicate";
  return (takesDuplicateRole ? form.dataset.headlessDuplicate : form.dataset.headlessWinner) ?? "";
}

function syncHeadOfHousehold(form: HTMLFormElement): void {
  const notice = document.getElementById("merge-no-head");
  const label = document.getElementById("merge-no-head-text");
  const checkbox = document.getElementById("merge-confirm-no-head") as HTMLInputElement | null;
  if (!notice || !label || !checkbox) {
    return;
  }
  const text = headlessText(form);
  label.textContent = text;
  notice.classList.toggle("d-none", text === "");
  if (text === "") {
    checkbox.checked = false;
  }
}

async function merge(form: HTMLFormElement): Promise<void> {
  const button = document.getElementById("merge-confirm") as HTMLButtonElement | null;
  if (button) {
    button.disabled = true;
  }
  const failed = (message?: string) => {
    window.CRM?.notify?.(escapeHtml(message || t("The merge failed. Nothing was changed.")), { type: "danger" });
    if (button) {
      button.disabled = false;
    }
  };

  let response: Response;
  try {
    response = await fetch(buildAdminAPIUrl("person-merge"), {
      method: "POST",
      headers: { "content-type": "application/json", "X-CSRF-Token": form.dataset.csrfToken ?? "" },
      body: JSON.stringify({
        winnerId: Number(form.dataset.winnerId),
        duplicateId: Number(form.dataset.duplicateId),
        picks: picks(form),
        planHash: form.dataset.planHash ?? "",
        confirmNoHead: (document.getElementById("merge-confirm-no-head") as HTMLInputElement | null)?.checked === true,
      }),
    });
  } catch {
    failed();
    return;
  }
  let body: { message?: string; url?: string } = {};
  try {
    body = await response.json();
  } catch {
    // An answer without JSON is reported with the fallback message.
  }
  if (!response.ok || !body.url) {
    failed(body.message);
    return;
  }
  window.location.assign(body.url);
}

function initMergeForm(): void {
  const form = document.getElementById("merge-form") as HTMLFormElement | null;
  if (!form) {
    return;
  }
  form.addEventListener("change", () => syncHeadOfHousehold(form));
  syncHeadOfHousehold(form);

  form.addEventListener("submit", (event) => {
    event.preventDefault();
    const checkbox = document.getElementById("merge-confirm-no-head") as HTMLInputElement | null;
    if (headlessText(form) !== "" && checkbox?.checked !== true) {
      window.CRM?.notify?.(escapeHtml(t("Confirm that the family will have no Head of Household.")), {
        type: "warning",
      });
      checkbox?.focus();
      return;
    }
    const message = t(
      "Merge {{duplicate}} into {{winner}}? Everything moves to {{winner}} and {{duplicate}} is removed. This cannot be undone.",
      { duplicate: form.dataset.duplicateName ?? "", winner: form.dataset.winnerName ?? "" },
    );
    confirmAction(
      t("Merge Records"),
      escapeHtml(message),
      () => {
        void merge(form);
      },
      { tone: "danger", confirmLabel: t("Merge Records"), cancelLabel: t("Cancel") },
    );
  });
}

function init(): void {
  initAllPersonSelects({}, document.getElementById("merge-choose") ?? document);
  initMergeForm();
}

if (typeof window.CRM?.onLocalesReady === "function") {
  window.CRM.onLocalesReady(init);
} else {
  document.addEventListener("DOMContentLoaded", init);
}
