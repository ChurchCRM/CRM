/**
 * Member Portal — Pledges tab (/portal/giving/pledges).
 *
 * The cards are server-rendered (giving/partials/pledge-card.html.twig). This
 * bundle opens the add, edit and end dialogs, shows the gifts counted toward a
 * pledge, and sends every change to /api/portal/giving/pledges. After a change
 * the page reloads, so the cards always show what the server computed.
 */
import { formatTimeElements, shortDate } from "../ministries/components/ui";
import { getCsrfToken, type PortalApiResult, sendPortalJSON, t } from "./portal-forms";
import { portalToast } from "./portal-toast";

interface FiscalYear {
  fyId: number;
  label: string;
  startDate: string;
  endDate: string;
}

interface GivingConfig {
  apiBase: string;
  today: string;
  years: FiscalYear[];
  currency: { symbol: string; position: string; thousand: string; decimal: string };
}

interface PledgeLine {
  fundId: number;
  fundName: string;
  amountPerGift: number | null;
}

interface PledgeCard {
  id: number;
  fyId: number;
  owner: string;
  schedule: string;
  start: string;
  end: string | null;
  lines: PledgeLine[];
}

interface Gift {
  fundId: number;
  date: string;
  amount: number;
  method: string;
}

const config = (window.CRM as { portalGiving?: GivingConfig } | undefined)?.portalGiving;

function money(amount: number): string {
  const currency = config?.currency;
  if (!currency) {
    return amount.toFixed(2);
  }
  const [whole, cents] = amount.toFixed(2).split(".");
  const number = `${whole.replace(/\B(?=(\d{3})+(?!\d))/g, currency.thousand)}${currency.decimal}${cents}`;

  return currency.position === "after" ? `${number} ${currency.symbol}` : `${currency.symbol} ${number}`;
}

function isoToDate(iso: string): Date | null {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);
  return match ? new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]))) : null;
}

function addMonths(start: Date, months: number): Date {
  const first = new Date(Date.UTC(start.getUTCFullYear(), start.getUTCMonth() + months, 1));
  const lastDay = new Date(Date.UTC(first.getUTCFullYear(), first.getUTCMonth() + 1, 0)).getUTCDate();
  first.setUTCDate(Math.min(start.getUTCDate(), lastDay));
  return first;
}

/** The same count as PledgeCommitmentService::installmentCount(), so the preview matches what the server saves. */
function giftsBetween(schedule: string, start: Date, end: Date): number {
  if (end < start) {
    return 0;
  }
  if (schedule === "Once") {
    return 1;
  }
  if (schedule === "Weekly") {
    return Math.floor((end.getTime() - start.getTime()) / (7 * 86400000)) + 1;
  }
  const step = schedule === "Quarterly" ? 3 : 1;
  let count = 0;
  for (let months = 0; addMonths(start, months) <= end; months += step) {
    count++;
  }
  return count;
}

function yearFor(iso: string): FiscalYear | undefined {
  return config?.years.find((year) => iso >= year.startDate && iso <= year.endDate);
}

function showError(target: HTMLElement | null, result: PortalApiResult): void {
  if (target) {
    target.textContent = result.data.message || t("Something went wrong. Please try again.");
  }
}

function closeOnCancel(dialog: HTMLDialogElement): void {
  for (const button of dialog.querySelectorAll<HTMLButtonElement>("[data-dialog-close]")) {
    button.addEventListener("click", () => dialog.close());
  }
}

function initPledgeForm(): (card: PledgeCard | null, nextYear?: FiscalYear) => void {
  const dialog = document.getElementById("portal-pledge-dialog") as HTMLDialogElement | null;
  const form = document.getElementById("portal-pledge-form") as HTMLFormElement | null;
  const lines = document.getElementById("portal-pledge-lines");
  const lineTemplate = document.getElementById("portal-pledge-line") as HTMLTemplateElement | null;
  if (!dialog || !form || !lines || !lineTemplate || !config) {
    return () => {};
  }
  const title = document.getElementById("portal-pledge-title") as HTMLElement;
  const preview = document.getElementById("portal-pledge-preview") as HTMLElement;
  const error = document.getElementById("portal-pledge-error") as HTMLElement;
  const field = <T extends HTMLElement>(name: string) => form.elements.namedItem(name) as T | null;
  let editing: PledgeCard | null = null;
  closeOnCancel(dialog);

  const lineValues = () =>
    Array.from(lines.querySelectorAll<HTMLElement>(".portal-pledge-line")).map((line) => ({
      fund: line.querySelector<HTMLSelectElement>("select")?.value ?? "",
      amount: Number(line.querySelector<HTMLInputElement>("input")?.value),
    }));

  const syncRemoveButtons = () => {
    const rows = lines.querySelectorAll<HTMLElement>(".portal-pledge-line");
    for (const row of rows) {
      row.querySelector<HTMLButtonElement>("[data-line-remove]")?.toggleAttribute("hidden", rows.length === 1);
    }
  };

  const addLine = (fundId?: number, amount?: number | null, fundName?: string) => {
    const row = (lineTemplate.content.firstElementChild as HTMLElement).cloneNode(true) as HTMLElement;
    const select = row.querySelector<HTMLSelectElement>("select") as HTMLSelectElement;
    const taken = new Set(lineValues().map((line) => line.fund));
    if (fundId !== undefined) {
      if (!Array.from(select.options).some((option) => option.value === String(fundId))) {
        select.add(new Option(fundName ?? String(fundId), String(fundId)));
      }
      select.value = String(fundId);
    } else {
      const free = Array.from(select.options).find((option) => !taken.has(option.value));
      if (free) select.value = free.value;
    }
    (row.querySelector("input") as HTMLInputElement).value = amount ? String(amount) : "";
    row.querySelector("[data-line-remove]")?.addEventListener("click", () => {
      row.remove();
      syncRemoveButtons();
      updatePreview();
    });
    lines.append(row);
    syncRemoveButtons();
  };
  document.getElementById("portal-pledge-add-line")?.addEventListener("click", () => {
    addLine();
    updatePreview();
  });

  // A one-time gift has no end date: the field hides, and the server ignores it.
  const syncEndField = () => {
    const once = field<HTMLSelectElement>("schedule")?.value === "Once";
    form.querySelector('[data-field-for="end"]')?.toggleAttribute("hidden", once);
  };

  const updatePreview = () => {
    syncEndField();
    const amounts = lineValues().map((line) => line.amount);
    const perGift = amounts.reduce((sum, amount) => sum + (amount || 0), 0);
    const schedule = field<HTMLSelectElement>("schedule")?.value ?? "";
    const startIso = field<HTMLInputElement>("start")?.value ?? "";
    const year = yearFor(startIso);
    const start = isoToDate(startIso);
    if (!perGift || !start || !year) {
      preview.textContent = startIso && !year ? t("The start date must be in this fiscal year or the next.") : "";
      return;
    }
    const endIso = schedule === "Once" ? startIso : field<HTMLInputElement>("end")?.value || year.endDate;
    const end = isoToDate(endIso) ?? (isoToDate(year.endDate) as Date);
    const gifts = giftsBetween(schedule, start, end);
    const values: Record<string, string> = {
      total: money(perGift * gifts),
      year: year.label,
      gifts: String(gifts),
      amount: money(perGift),
      from: shortDate(startIso),
      to: shortDate(endIso),
    };
    const sentence =
      gifts === 1
        ? t("{{total}} for {{year}}: one gift on {{from}}")
        : t("{{total}} for {{year}}: {{gifts}} gifts of {{amount}}, {{from}} to {{to}}");
    preview.textContent = sentence.replace(/\{\{(\w+)\}\}/g, (_match, key: string) => values[key] ?? "");
  };
  form.addEventListener("input", updatePreview);

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    error.textContent = "";
    const values = {
      funds: lineValues(),
      owner: (form.querySelector<HTMLInputElement>('input[name="owner"]:checked')?.value ?? "me") as string,
      schedule: field<HTMLSelectElement>("schedule")?.value,
      start: field<HTMLInputElement>("start")?.value,
      end:
        field<HTMLSelectElement>("schedule")?.value === "Once" ? null : field<HTMLInputElement>("end")?.value || null,
    };
    const result = editing
      ? await sendPortalJSON("PUT", `${config.apiBase}/${editing.id}`, values, getCsrfToken(form))
      : await sendPortalJSON("POST", config.apiBase, values, getCsrfToken(form));
    if (!result.ok) {
      showError(error, result);
      return;
    }
    portalToast(t("Pledge saved"), "success");
    window.location.reload();
  });

  return (card, nextYear) => {
    editing = nextYear ? null : card;
    form.reset();
    error.textContent = "";
    title.textContent = editing ? t("Edit Pledge") : t("Add a pledge");
    form.querySelector('[data-field-for="owner"]')?.toggleAttribute("hidden", editing !== null);
    lines.replaceChildren();
    if (card) {
      const offered = new Set(
        Array.from(
          (lineTemplate.content.querySelector("select") as HTMLSelectElement).options,
          (option) => option.value,
        ),
      );
      const carried = editing ? card.lines : card.lines.filter((line) => offered.has(String(line.fundId)));
      for (const line of carried) {
        addLine(line.fundId, line.amountPerGift, line.fundName);
      }
      if (carried.length === 0) addLine();
      for (const radio of form.querySelectorAll<HTMLInputElement>('input[name="owner"]')) {
        radio.checked = radio.value === (card.owner === "household" ? "household" : "me");
      }
      (field<HTMLSelectElement>("schedule") as HTMLSelectElement).value = card.schedule;
    } else {
      addLine();
    }
    const start = field<HTMLInputElement>("start") as HTMLInputElement;
    const end = field<HTMLInputElement>("end") as HTMLInputElement;
    if (nextYear) {
      start.value = nextYear.startDate;
    } else if (editing) {
      start.value = editing.start;
      end.value = editing.end ?? "";
    } else {
      start.value = yearFor(config.today) ? config.today : (config.years[1]?.startDate ?? "");
    }
    start.min = config.years[0]?.startDate ?? "";
    start.max = config.years[config.years.length - 1]?.endDate ?? "";
    updatePreview();
    dialog.showModal();
  };
}

function initEndDialog(): (card: PledgeCard) => void {
  const dialog = document.getElementById("portal-pledge-end-dialog") as HTMLDialogElement | null;
  const form = document.getElementById("portal-pledge-end-form") as HTMLFormElement | null;
  const pledgeForm = document.getElementById("portal-pledge-form") as HTMLFormElement | null;
  if (!dialog || !form || !config) {
    return () => {};
  }
  const error = document.getElementById("portal-pledge-end-error") as HTMLElement;
  const date = form.elements.namedItem("date") as HTMLInputElement;
  let ending: PledgeCard | null = null;
  closeOnCancel(dialog);

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (!ending) return;
    const result = await sendPortalJSON(
      "POST",
      `${config.apiBase}/${ending.id}/end`,
      { date: date.value },
      getCsrfToken(pledgeForm),
    );
    if (!result.ok) {
      showError(error, result);
      return;
    }
    portalToast(t("Pledge ended"), "success");
    window.location.reload();
  });

  return (card) => {
    ending = card;
    error.textContent = "";
    date.min = card.start;
    date.value = config.today < card.start ? card.start : config.today;
    dialog.showModal();
  };
}

function initDeleteDialog(): (card: PledgeCard) => void {
  const dialog = document.getElementById("portal-pledge-delete-dialog") as HTMLDialogElement | null;
  const pledgeForm = document.getElementById("portal-pledge-form") as HTMLFormElement | null;
  if (!dialog || !config) {
    return () => {};
  }
  const error = document.getElementById("portal-pledge-delete-error") as HTMLElement;
  let deleting: PledgeCard | null = null;
  closeOnCancel(dialog);

  document.getElementById("portal-pledge-delete-confirm")?.addEventListener("click", async () => {
    if (!deleting) return;
    const result = await sendPortalJSON("DELETE", `${config.apiBase}/${deleting.id}`, {}, getCsrfToken(pledgeForm));
    if (!result.ok) {
      showError(error, result);
      return;
    }
    portalToast(t("Pledge deleted"), "success");
    window.location.reload();
  });

  return (card) => {
    deleting = card;
    error.textContent = "";
    dialog.showModal();
  };
}

/** Changes a button's text and keeps its icon. */
function setButtonLabel(button: HTMLButtonElement, label: string): void {
  const text = button.querySelector("span");
  if (text) {
    text.textContent = label;
  } else {
    button.textContent = label;
  }
}

function methodLabel(method: string): string {
  const labels: Record<string, string> = {
    CHECK: t("Check Payment"),
    CASH: t("Cash"),
    CREDITCARD: t("Credit Card"),
    BANKDRAFT: t("Bank Draft"),
    TRANSFER: t("Bank Transfer"),
    NONCASH: t("Gift in kind"),
  };
  return labels[method] ?? method;
}

async function toggleGifts(cardElement: HTMLElement, button: HTMLButtonElement, card: PledgeCard): Promise<void> {
  const list = cardElement.querySelector<HTMLUListElement>(".portal-pledge-gifts");
  if (!list || !config) return;
  if (!list.hidden) {
    list.hidden = true;
    button.setAttribute("aria-expanded", "false");
    setButtonLabel(button, t("Show gifts"));
    return;
  }
  const response = await fetch(`${config.apiBase}/${card.id}/gifts`, { credentials: "same-origin" });
  const data = (await response.json().catch(() => ({}))) as { gifts?: Gift[] };
  list.replaceChildren();
  const gifts = data.gifts ?? [];
  if (gifts.length === 0) {
    const empty = document.createElement("li");
    empty.textContent = t("No gifts recorded toward this pledge yet.");
    list.append(empty);
  }
  for (const gift of gifts) {
    const item = document.createElement("li");
    const when = document.createElement("span");
    const fund = card.lines.length > 1 ? card.lines.find((line) => line.fundId === gift.fundId)?.fundName : "";
    when.textContent = [shortDate(gift.date), fund, methodLabel(gift.method)].filter(Boolean).join(" · ");
    const amount = document.createElement("span");
    // A gift of property carries no value in My Giving, as on the statement.
    amount.textContent = gift.method === "NONCASH" ? "" : money(gift.amount);
    item.append(when, amount);
    list.append(item);
  }
  list.hidden = false;
  button.setAttribute("aria-expanded", "true");
  setButtonLabel(button, t("Hide gifts"));
}

function init(): void {
  if (!config) return;
  formatTimeElements();
  const openForm = initPledgeForm();
  const openEnd = initEndDialog();
  const openDelete = initDeleteDialog();
  const nextYear = config.years[1];

  document.getElementById("portal-pledge-add")?.addEventListener("click", () => openForm(null));

  for (const cardElement of document.querySelectorAll<HTMLElement>(".portal-pledge")) {
    const card = JSON.parse(cardElement.dataset.pledge ?? "{}") as PledgeCard;
    cardElement.addEventListener("click", (event) => {
      const button = (event.target as HTMLElement).closest<HTMLButtonElement>("[data-pledge-action]");
      if (!button) return;
      switch (button.dataset.pledgeAction) {
        case "gifts":
          void toggleGifts(cardElement, button, card);
          break;
        case "edit":
          openForm(card);
          break;
        case "end":
          openEnd(card);
          break;
        case "delete":
          openDelete(card);
          break;
        case "again":
          openForm(card, nextYear);
          break;
      }
    });
  }
}

if (document.readyState === "loading") {
  document.addEventListener("DOMContentLoaded", init);
} else {
  init();
}
