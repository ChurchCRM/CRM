import { confirmAction } from "./common/confirm-action";
import { initPersonSelect } from "./common/person-select";
import { initReceiptInput } from "./common/receipt-input";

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

initReceiptInput((name) =>
  i18next.t("{{name}} does not fit in one upload. Save, then add it to the expense.", { name }),
);
