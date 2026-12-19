// Pack each envelope row into one field so a large church stays under max_input_vars.
const packEnvelopeForm = (): void => {
  const form = document.getElementById("envelope-form");
  if (!(form instanceof HTMLFormElement)) {
    return;
  }
  form.addEventListener("submit", () => {
    const rows: Array<{ kind: string; id: number; original: string; value: string }> = [];
    form.querySelectorAll<HTMLInputElement>("input[data-envelope-row]").forEach((input) => {
      if (input.disabled) {
        return;
      }
      rows.push({
        kind: input.dataset.kind ?? "",
        id: Number(input.dataset.id ?? "0"),
        original: input.dataset.original ?? "0",
        value: input.value,
      });
      input.disabled = true;
    });
    const payload = document.getElementById("envelope-payload");
    if (payload instanceof HTMLInputElement) {
      payload.value = JSON.stringify({ complete: true, rows });
    }
  });
};

if (typeof window.CRM?.onLocalesReady === "function") {
  window.CRM.onLocalesReady(packEnvelopeForm);
}
