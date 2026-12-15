/**
 * Member Portal Giving tab: picking a year shows it. Without script the
 * form's own Show button does the same.
 */
function wireYearPicker(): void {
  const select = document.querySelector<HTMLSelectElement>("#history-year[data-autosubmit]");
  select?.addEventListener("change", () => select.form?.submit());
}

if (document.readyState === "loading") {
  document.addEventListener("DOMContentLoaded", wireYearPicker);
} else {
  wireYearPicker();
}
