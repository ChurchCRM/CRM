/**
 * Admin → Merge Duplicate Families: the two family pickers and the confirmed merge
 * (POST /admin/api/family-merge), which lands on the kept family's page.
 */
import { buildAdminAPIUrl } from "./api-utils";
import { confirmAction } from "./common/confirm-action";
import { escapeHtml } from "./utils/escape-html";

/** `GET /api/families/search/{query}` needs two characters, or a family ID or envelope number. */
const MIN_QUERY_LENGTH = 2;

interface FamilySearchResponse {
  Families?: { Id: number; displayName: string }[];
}

function t(key: string, values: Record<string, string> = {}): string {
  const fallback = Object.entries(values).reduce((text, [name, value]) => text.split(`{{${name}}}`).join(value), key);
  if (typeof i18next === "undefined" || typeof i18next.t !== "function") {
    return fallback;
  }
  const translated = i18next.t(key, { ...values, interpolation: { escapeValue: false } });
  return translated === undefined || translated === "" || translated === key ? fallback : translated;
}

function initFamilySelects(root: ParentNode): void {
  for (const el of root.querySelectorAll<HTMLSelectElement>(".family-search")) {
    if (el.tomselect) {
      continue;
    }
    new window.TomSelect(el, {
      valueField: "id",
      labelField: "text",
      searchField: [],
      dropdownParent: "body",
      maxOptions: null,
      placeholder: el.dataset.placeholder,
      load: (query: string, callback: (results?: { id: string; text: string }[]) => void) => {
        if (query.length < MIN_QUERY_LENGTH && !/^\d+$/.test(query)) {
          callback();
          return;
        }
        fetch(`${window.CRM?.root ?? ""}/api/families/search/${encodeURIComponent(query)}`)
          .then((res) => res.json())
          .then((data: FamilySearchResponse) => {
            callback(
              (data.Families ?? []).map((family) => ({
                id: String(family.Id),
                text: `${family.displayName} (#${family.Id})`,
              })),
            );
          })
          .catch(() => {
            callback();
          });
      },
    });
  }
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

async function merge(form: HTMLFormElement): Promise<void> {
  const button = document.getElementById("family-merge-confirm") as HTMLButtonElement | null;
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
    response = await fetch(buildAdminAPIUrl("family-merge"), {
      method: "POST",
      headers: { "content-type": "application/json", "X-CSRF-Token": form.dataset.csrfToken ?? "" },
      body: JSON.stringify({
        winnerId: Number(form.dataset.winnerId),
        duplicateId: Number(form.dataset.duplicateId),
        picks: picks(form),
        planHash: form.dataset.planHash ?? "",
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
  const form = document.getElementById("family-merge-form") as HTMLFormElement | null;
  if (!form) {
    return;
  }
  form.addEventListener("submit", (event) => {
    event.preventDefault();
    const message = t(
      "Merge the {{duplicate}} family into the {{winner}} family? Its members and history move to {{winner}} and the {{duplicate}} family is removed. This cannot be undone.",
      { duplicate: form.dataset.duplicateName ?? "", winner: form.dataset.winnerName ?? "" },
    );
    confirmAction(
      t("Merge Families"),
      escapeHtml(message),
      () => {
        void merge(form);
      },
      { tone: "danger", confirmLabel: t("Merge Families"), cancelLabel: t("Cancel") },
    );
  });
}

function init(): void {
  initFamilySelects(document.getElementById("family-merge-choose") ?? document);
  initMergeForm();
}

if (typeof window.CRM?.onLocalesReady === "function") {
  window.CRM.onLocalesReady(init);
} else {
  document.addEventListener("DOMContentLoaded", init);
}
