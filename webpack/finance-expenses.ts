import { confirmAction } from "./common/confirm-action";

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

for (const button of document.querySelectorAll<HTMLButtonElement>("[data-delete-expense-category]")) {
  const form = button.form;
  if (!form) continue;
  button.addEventListener("click", (event) => {
    event.preventDefault();
    confirmAction(i18next.t("Delete"), i18next.t("Delete this expense category?"), () => form.requestSubmit(button));
  });
}
