/**
 * Report option pages: every `<select data-report-select>` becomes a searchable multi-select, and its
 * `data-select-all` / `data-clear-all` buttons (value = the select's id) pick or clear every option.
 * A form with `data-preview-url` posts its filters there and shows the summary in the `#givingPreviewModal`
 * popup instead of reloading; the popup's own form posts the same filters to download the PDF or CSV, so a long
 * family selection never lands in a URL. The selected families travel as one comma-separated `family` value, so
 * PHP's `max_input_vars` cannot cut a large selection. If the request fails the form submits normally.
 * A `<select data-compact-selection>` posts its chosen values the same way, as one comma-separated `selection`.
 */

interface PreviewRecipient {
  key: string;
  name: string;
  inactive: boolean;
  deceased: boolean;
  gifts: number;
  allocations: number;
  total: string;
}

interface PreviewSummary {
  statements: number;
  inactive: number;
  gifts: number;
  allocations: number;
  total: string;
  anonymous?: {
    gifts: number;
    allocations: number;
    total: string;
  };
  csvGifts?: number;
  csvAllocations?: number;
  csvTotal?: string;
  recipients?: PreviewRecipient[];
  undepositedWarning?: string;
}
function enhance(select: HTMLSelectElement): void {
  if (!window.TomSelect) {
    return;
  }
  const picker = new window.TomSelect(select, { plugins: ["remove_button"], maxOptions: null });

  document.querySelectorAll<HTMLElement>(`[data-select-all="${select.id}"]`).forEach((button) => {
    button.addEventListener("click", () => {
      picker.setValue(Array.from(select.options, (option) => option.value));
    });
  });
  document.querySelectorAll<HTMLElement>(`[data-clear-all="${select.id}"]`).forEach((button) => {
    button.addEventListener("click", () => picker.clear());
  });
}

function showPreview(summary: PreviewSummary, filters: URLSearchParams): void {
  const modal = document.getElementById("givingPreviewModal");
  if (!modal) {
    return;
  }
  const has = summary.gifts > 0 || (summary.anonymous?.allocations ?? 0) > 0;
  document.getElementById("modalSummary")?.classList.toggle("d-none", !has);
  document.getElementById("modalEmpty")?.classList.toggle("d-none", has);
  const text = (id: string, value: string): void => {
    const el = document.getElementById(id);
    if (el) {
      el.textContent = value;
    }
  };
  text("modalStatements", String(summary.statements));
  text("modalInactiveCount", String(summary.inactive));
  document.getElementById("modalInactive")?.classList.toggle("d-none", summary.inactive === 0);
  text("modalGifts", String(summary.gifts));
  text("modalAllocations", String(summary.allocations ?? summary.gifts));
  text("modalTotal", summary.total);
  const anon = summary.anonymous;
  const hasAnon = (anon?.allocations ?? 0) > 0;
  document.getElementById("modalAnonymous")?.classList.toggle("d-none", !hasAnon);
  document.getElementById("modalCsvReconcile")?.classList.toggle("d-none", !hasAnon);
  if (hasAnon && anon) {
    text(
      "modalAnonymousText",
      i18next.t("{{total}} ({{gifts}} gifts, {{allocations}} allocations)", {
        total: anon.total,
        gifts: anon.gifts,
        allocations: anon.allocations,
        interpolation: { escapeValue: false },
      }),
    );
    text(
      "modalCsvReconcile",
      i18next.t("CSV Total: {{total}} ({{gifts}} gifts, {{allocations}} allocations)", {
        total: summary.csvTotal ?? summary.total,
        gifts: summary.csvGifts ?? summary.gifts,
        allocations: summary.csvAllocations ?? summary.allocations,
        interpolation: { escapeValue: false },
      }),
    );
  }
  const recipientsWrap = document.getElementById("modalRecipientsWrap");
  const recipientsBody = document.getElementById("modalRecipientsBody");
  const recipients = summary.recipients ?? [];
  recipientsWrap?.classList.toggle("d-none", recipients.length === 0);
  if (recipientsBody) {
    recipientsBody.replaceChildren();
    for (const r of recipients) {
      const tr = document.createElement("tr");
      const nameTd = document.createElement("td");
      nameTd.textContent = r.name;
      if (r.inactive) {
        const badge = document.createElement("span");
        badge.className = "badge bg-secondary-lt text-secondary ms-1";
        badge.textContent = i18next.t("Inactive");
        nameTd.append(badge);
      }
      if (r.deceased) {
        const badge = document.createElement("span");
        badge.className = "badge bg-secondary-lt text-secondary ms-1";
        badge.textContent = i18next.t("Deceased");
        nameTd.append(badge);
      }
      const giftsTd = document.createElement("td");
      giftsTd.className = "text-end";
      giftsTd.textContent = String(r.gifts);
      const allocTd = document.createElement("td");
      allocTd.className = "text-end";
      allocTd.textContent = String(r.allocations);
      const totalTd = document.createElement("td");
      totalTd.className = "text-end";
      totalTd.textContent = r.total;
      tr.append(nameTd, giftsTd, allocTd, totalTd);
      recipientsBody.append(tr);
    }
  }
  // A Deposit Date run leaves out payments on no deposit; say so before generation (#13186).
  const undeposited = summary.undepositedWarning ?? "";
  document.getElementById("modalUndeposited")?.classList.toggle("d-none", undeposited === "");
  text("modalUndepositedText", undeposited);
  const download = document.getElementById("modalDownload");
  if (download) {
    download.classList.toggle("d-none", !has);
    document.getElementById("modalPdf")?.classList.toggle("d-none", summary.statements === 0);
    download.querySelectorAll("input[data-filter]").forEach((input) => input.remove());
    filters.forEach((value, key) => {
      const input = document.createElement("input");
      input.type = "hidden";
      input.name = key;
      input.value = value;
      input.dataset.filter = "1";
      download.prepend(input);
    });
  }
  window.bootstrap.Modal.getOrCreateInstance(modal).show();
}

function wirePreview(form: HTMLFormElement): void {
  const previewUrl = form.dataset.previewUrl;
  if (!previewUrl) {
    return;
  }
  form.addEventListener("submit", (event) => {
    event.preventDefault();
    const filters = new URLSearchParams();
    const families: string[] = [];
    for (const [key, value] of new FormData(form).entries()) {
      if (typeof value !== "string" || key === "preview") {
        continue;
      }
      if (key === "family[]") {
        families.push(value);
      } else {
        filters.append(key, value);
      }
    }
    if (families.length > 0) {
      filters.append("family", families.join(","));
    }
    const button = form.querySelector<HTMLButtonElement>("button[type=submit]");
    if (button) {
      button.disabled = true;
    }
    fetch(previewUrl, {
      method: "POST",
      credentials: "same-origin",
      headers: { Accept: "application/json", "Content-Type": "application/x-www-form-urlencoded" },
      body: filters.toString(),
    })
      .then((response) => {
        if (!response.ok) {
          throw new Error(String(response.status));
        }
        return response.json() as Promise<PreviewSummary>;
      })
      .then((summary) => showPreview(summary, filters))
      .catch(() => form.submit())
      .finally(() => {
        if (button) {
          button.disabled = false;
        }
      });
  });
}

function compactSelection(select: HTMLSelectElement): void {
  const form = select.form;
  const name = select.name;
  if (!form || !name) {
    return;
  }
  const field = document.createElement("input");
  field.type = "hidden";
  field.name = "selection";
  form.addEventListener("submit", () => {
    field.value = Array.from(select.selectedOptions, (option) => option.value).join(",");
    select.removeAttribute("name");
    form.append(field);
  });
  window.addEventListener("pageshow", () => {
    select.name = name;
    field.remove();
  });
}

function wire(): void {
  document.querySelectorAll<HTMLSelectElement>("select[data-compact-selection]").forEach(compactSelection);
  document.querySelectorAll<HTMLSelectElement>("select[data-report-select]").forEach(enhance);
  document.querySelectorAll<HTMLFormElement>("form[data-preview-url]").forEach(wirePreview);
}

if (typeof window.CRM?.onLocalesReady === "function") {
  window.CRM.onLocalesReady(wire);
} else {
  wire();
}

export {};
