import { confirmAction } from "./common/confirm-action";
import { initPersonSelect } from "./common/person-select";
import { shrinkToBox } from "./photo-utils";

const category = document.querySelector<HTMLSelectElement>("#expense-categoryId");
const fund = document.querySelector<HTMLSelectElement>("#expense-fundId");

if (category && fund) {
  category.addEventListener("change", () => {
    const defaultFund = category.selectedOptions[0]?.dataset.defaultFund;
    if (defaultFund && defaultFund !== "0") {
      fund.value = defaultFund;
    }
  });
}

for (const approver of document.querySelectorAll<HTMLSelectElement>('select[name="approverId"]')) {
  initPersonSelect(approver, { plugins: ["clear_button"] });
}

/** Shows the fields of a bill or of a request, and submits only those. */
function initRequestSwitch(): void {
  const isRequest = document.querySelector<HTMLInputElement>("#expense-is-request");
  const person = document.querySelector<HTMLSelectElement>("#expense-personId");
  if (!isRequest || !person) return;
  const picker = initPersonSelect(person);
  const donate = document.querySelector<HTMLSelectElement>("#expense-donate");
  const payTo = document.querySelector<HTMLInputElement>("#expense-payTo");

  const sync = () => {
    const kind = isRequest.checked ? "request" : "bill";
    for (const column of document.querySelectorAll<HTMLElement>("[data-expense-kinds]")) {
      const used = column.dataset.expenseKinds?.split(" ").includes(kind) ?? false;
      column.classList.toggle("d-none", !used);
      const control = column.querySelector<HTMLInputElement>("[data-expense-required]");
      if (!control) continue;
      control.disabled = !used;
      control.required = control.dataset.expenseRequired?.split(" ").includes(kind) ?? false;
      column.querySelector("label")?.classList.toggle("required", control.required);
    }
    if (isRequest.checked) picker.enable();
    else picker.disable();
    // A donated request is not paid back, so how to pay them is not asked.
    if (donate && payTo) {
      const keep = isRequest.checked && donate.value === "1";
      payTo.disabled = keep || !isRequest.checked;
      payTo.closest("[data-expense-kinds]")?.classList.toggle("d-none", keep || !isRequest.checked);
    }
  };
  isRequest.addEventListener("change", sync);
  donate?.addEventListener("change", sync);
  sync();
}

if (typeof window.CRM?.onLocalesReady === "function") {
  window.CRM.onLocalesReady(initRequestSwitch);
} else {
  document.addEventListener("DOMContentLoaded", initRequestSwitch);
}

for (const button of document.querySelectorAll<HTMLButtonElement>("[data-delete-expense-category]")) {
  const form = button.form;
  if (!form) continue;
  button.addEventListener("click", (event) => {
    event.preventDefault();
    confirmAction(i18next.t("Delete"), i18next.t("Delete this expense category?"), () => form.requestSubmit(button));
  });
}

for (const button of document.querySelectorAll<HTMLButtonElement>("[data-remove-receipt]")) {
  const form = button.form;
  if (!form) continue;
  button.addEventListener("click", (event) => {
    event.preventDefault();
    confirmAction(i18next.t("Remove"), i18next.t("Remove this receipt?"), () => form.requestSubmit(button));
  });
}

// Photos are shrunk on the device, so a phone photo fits the server's upload limit
// and leaves without its location.
async function prepareReceipts(input: HTMLInputElement): Promise<void> {
  const { maxFiles, maxBytes, maxTotalBytes, limit } = input.dataset;
  const feedback = document.querySelector<HTMLElement>("#expense-receipts-problem");
  const buttons = input.form?.querySelectorAll<HTMLButtonElement>('button[type="submit"]:not(:disabled)') ?? [];
  const kept = new DataTransfer();
  const problems: string[] = [];
  let total = 0;
  const chosen = [...(input.files ?? [])];
  for (const button of buttons) button.disabled = true;
  // A second choice while photos are still shrinking would be overwritten by the first.
  input.disabled = true;

  for (let file of chosen) {
    if (file.type.startsWith("image/")) {
      try {
        const jpeg = await shrinkToBox(file, 1600, 1600, true);
        file = new File([jpeg], file.name.replace(/\.[^.]*$/, "") + ".jpg", { type: "image/jpeg" });
      } catch {
        problems.push(i18next.t("{{name}} could not be opened as a picture.", { name: file.name }));
        continue;
      }
    }
    if (file.size > Number(maxBytes)) {
      problems.push(i18next.t("{{name}} is larger than the limit of {{limit}}.", { name: file.name, limit }));
    } else if (kept.items.length >= Number(maxFiles)) {
      problems.push(i18next.t("An expense can have up to 5 receipts."));
      break;
    } else if (Number(maxTotalBytes) > 0 && total + file.size > Number(maxTotalBytes)) {
      problems.push(
        i18next.t("{{name}} does not fit in one upload. Save, then add it to the expense.", { name: file.name }),
      );
    } else {
      total += file.size;
      kept.items.add(file);
    }
  }

  input.files = kept.files;
  input.classList.toggle("is-invalid", problems.length > 0);
  if (feedback) feedback.textContent = problems.join(" ");
  input.disabled = false;
  for (const button of buttons) button.disabled = false;
}

const receiptInput = document.querySelector<HTMLInputElement>("#expense-receipt-files");
receiptInput?.addEventListener("change", () => prepareReceipts(receiptInput));
