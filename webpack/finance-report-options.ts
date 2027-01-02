/**
 * Report option pages: every `<select data-report-select>` becomes a searchable multi-select, and its
 * `data-select-all` / `data-clear-all` buttons (value = the select's id) pick or clear every option.
 * A form with `data-preview-url` posts its filters there and shows the summary in the `#givingPreviewModal`
 * popup instead of reloading; the popup's own form posts the same filters to download the PDF or CSV, so a long
 * family selection never lands in a URL. The selected families travel as one comma-separated `family` value, so
 * PHP's `max_input_vars` cannot cut a large selection. If the request fails the form submits normally.
 * A `<select data-compact-selection>` posts its chosen values the same way, as one comma-separated `selection`.
 */

interface ConfirmPayment {
  url: string;
  date: string;
  method: string;
  fund: string;
  amount: string;
}

interface ConfirmList {
  count: number;
  allocations: number;
  anonymous: number;
  total: string;
  text: string;
  statements: { name: string; url: string; total: string; payments: ConfirmPayment[] }[];
}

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
  scope?: string;
  scopeCombined?: boolean;
  anonymous?: {
    gifts: number;
    allocations: number;
    total: string;
  };
  csvGifts?: number;
  csvAllocations?: number;
  csvTotal?: string;
  giftsInKind?: { gifts: number; estimate: string };
  recipients?: PreviewRecipient[];
  undepositedWarning?: string;
  paymentsToConfirm?: Record<string, ConfirmList>;
}

const CONFIRM_ICONS: Record<string, string> = {
  problem: "fa-ban text-danger",
  openDeposit: "fa-credit-card text-warning",
  noDeposit: "fa-circle-question text-warning",
  imported: "fa-file-import text-secondary",
};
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

function element<K extends keyof HTMLElementTagNameMap>(tag: K, className = "", text = ""): HTMLElementTagNameMap[K] {
  const node = document.createElement(tag);
  if (className !== "") {
    node.className = className;
  }
  if (text !== "") {
    node.textContent = text;
  }
  return node;
}

/** The same sections the page renders in _payments-to-confirm.php, built from the preview JSON. */
function confirmSection(category: string, list: ConfirmList, labels: DOMStringMap): HTMLElement {
  const section = element("div", "list-group-item");
  section.dataset.confirm = category;
  const head = element("div", "d-flex align-items-start gap-2");
  head.append(element("i", `fa-solid ${CONFIRM_ICONS[category] ?? "fa-circle-question"} mt-1`));
  const text = element("p", "mb-0", list.text);
  text.dataset.confirmText = "";
  head.append(element("div", "flex-grow-1"));
  head.lastElementChild?.append(text);
  if (category === "noDeposit" && labels.undepositedUrl) {
    const link = element("a", "small", labels.labelUndeposited ?? "");
    link.href = labels.undepositedUrl;
    link.dataset.confirmUndeposited = "";
    head.lastElementChild?.append(link);
  }
  section.append(head);
  if (list.statements.length === 0) {
    return section;
  }
  const open = category === "problem";
  const listId = `modalConfirm${category.charAt(0).toUpperCase()}${category.slice(1)}`;
  if (!open) {
    const toggle = element("button", "btn btn-sm btn-outline-secondary flex-shrink-0", labels.labelReview ?? "");
    toggle.type = "button";
    toggle.dataset.bsToggle = "collapse";
    toggle.dataset.bsTarget = `#${listId}`;
    toggle.setAttribute("aria-expanded", "false");
    toggle.setAttribute("aria-controls", listId);
    head.append(toggle);
  }
  const collapse = element("div", `collapse${open ? " show" : ""} mt-2`);
  collapse.id = listId;
  const table = element("table", "table table-sm table-vcenter mb-0");
  const headRow = element("tr");
  headRow.append(
    element("th", "", labels.labelDate ?? ""),
    element("th", "", labels.labelMethod ?? ""),
    element("th", "", labels.labelFund ?? ""),
    element("th", "text-end", labels.labelAmount ?? ""),
  );
  table.append(element("thead"));
  table.tHead?.append(headRow);
  const body = element("tbody");
  list.statements.forEach((statement) => {
    const name = element("th", "", statement.url ? "" : statement.name);
    if (statement.url) {
      const family = element("a", "", statement.name);
      family.href = statement.url;
      name.append(family);
    }
    name.colSpan = 3;
    name.dataset.confirmStatement = "";
    const subtotal = element("th", "text-end", statement.total);
    subtotal.dataset.confirmStatementTotal = "";
    body.append(element("tr"));
    body.lastElementChild?.append(name, subtotal);
    statement.payments.forEach((payment) => {
      const row = element("tr");
      row.dataset.confirmPayment = "";
      const link = element("a", "", payment.date);
      link.href = payment.url;
      const date = element("td");
      date.append(link);
      row.append(
        date,
        element("td", "", payment.method),
        element("td", "", payment.fund),
        element("td", "text-end", payment.amount),
      );
      body.append(row);
    });
  });
  table.append(body);
  const responsive = element("div", "table-responsive");
  responsive.append(table);
  collapse.append(responsive);
  section.append(collapse);
  return section;
}

function showConfirm(lists: Record<string, ConfirmList>): void {
  const card = document.getElementById("modalConfirm");
  const container = document.getElementById("modalConfirmList");
  if (!card || !container) {
    return;
  }
  const sections = Object.entries(lists)
    .filter(([, list]) => list.count > 0)
    .map(([category, list]) => confirmSection(category, list, card.dataset));
  container.replaceChildren(...sections);
  card.classList.toggle("d-none", sections.length === 0);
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
  const hasGiftsInKind = (summary.giftsInKind?.gifts ?? 0) > 0;
  document.getElementById("modalCsvReconcile")?.classList.toggle("d-none", !hasAnon && !hasGiftsInKind);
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
  }
  if (hasAnon || hasGiftsInKind) {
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
  const modalScope = document.getElementById("modalScope");
  if (modalScope) {
    const scopeText = summary.scope ?? "";
    modalScope.textContent = scopeText;
    modalScope.classList.toggle("d-none", scopeText === "");
    modalScope.classList.toggle("alert-warning", Boolean(summary.scopeCombined));
    modalScope.classList.toggle("alert-info", !summary.scopeCombined);
  }
  const undeposited = summary.undepositedWarning ?? "";
  document.getElementById("modalUndeposited")?.classList.toggle("d-none", undeposited === "");
  text("modalUndepositedText", undeposited);
  showConfirm(summary.paymentsToConfirm ?? {});
  const download = document.getElementById("modalDownload");
  if (download) {
    download.classList.toggle("d-none", !has);
    document.getElementById("modalPdf")?.classList.toggle("d-none", summary.statements === 0);
    download.querySelectorAll("input[data-filter]").forEach((input) => {
      input.remove();
    });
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

function compactGiftReview(form: HTMLFormElement): void {
  form.addEventListener("formdata", ({ formData }) => {
    const groups: Record<string, string> = {};
    const details: Record<string, Record<string, string>> = {};
    for (const [name, value] of [...formData.entries()]) {
      if (typeof value !== "string") {
        continue;
      }
      const group = /^groups\[(\d+)\]$/.exec(name);
      const detail = /^details\[(\d+)\]\[(state|amount|description|evidence)\]$/.exec(name);
      if (group) {
        groups[group[1]] = value;
        formData.delete(name);
      } else if (detail) {
        details[detail[1]] ??= {};
        details[detail[1]][detail[2]] = value;
        formData.delete(name);
      }
    }
    formData.set("giftReviewPayload", JSON.stringify({ groups, details }));
  });
}

function wireScopeNotice(): void {
  const notice = document.getElementById("givingScopeNotice");
  const familySelect = document.getElementById("family") as HTMLSelectElement | null;
  const donorSelect = document.getElementById("personId") as HTMLSelectElement | null;
  if (!notice || !familySelect || !donorSelect) {
    return;
  }
  const update = (): void => {
    const hasFamilies = familySelect.selectedOptions.length > 0;
    const hasDonor = Number(donorSelect.value || "0") > 0;
    const key =
      hasDonor && hasFamilies ? "scopeCombined" : hasDonor ? "scopeDonor" : hasFamilies ? "scopeFamilies" : "scopeAll";
    notice.textContent = notice.dataset[key] ?? "";
    notice.classList.toggle("alert-warning", hasDonor && hasFamilies);
    notice.classList.toggle("alert-info", !(hasDonor && hasFamilies));
  };
  familySelect.addEventListener("change", update);
  donorSelect.addEventListener("change", update);
  update();
}

function wire(): void {
  document.querySelectorAll<HTMLSelectElement>("select[data-compact-selection]").forEach(compactSelection);
  document.querySelectorAll<HTMLSelectElement>("select[data-report-select]").forEach(enhance);
  document.querySelectorAll<HTMLFormElement>("form[data-preview-url]").forEach(wirePreview);
  wireScopeNotice();
}

document.querySelectorAll<HTMLFormElement>("form[data-compact-gift-review]").forEach(compactGiftReview);

if (typeof window.CRM?.onLocalesReady === "function") {
  window.CRM.onLocalesReady(wire);
} else {
  wire();
}

export {};
