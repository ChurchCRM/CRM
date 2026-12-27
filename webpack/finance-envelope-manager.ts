// Pack each envelope row into one field so a large church stays under max_input_vars.
const rowInputs = (form: HTMLFormElement): HTMLInputElement[] =>
  Array.from(form.querySelectorAll<HTMLInputElement>("input[data-envelope-row]"));

const enableEnvelopeRows = (form: HTMLFormElement): void => {
  rowInputs(form).forEach((input) => {
    if (!input.hasAttribute("data-envelope-locked")) {
      input.disabled = false;
    }
  });
};

const packEnvelopeForm = (): void => {
  const form = document.getElementById("envelope-form");
  if (!(form instanceof HTMLFormElement)) {
    return;
  }
  form.addEventListener("submit", () => {
    const rows: Array<{ kind: string; id: number; original: string; value: string }> = [];
    rowInputs(form).forEach((input) => {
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
    // The browser has already read the form. Leave the fields usable if this page stays open.
    window.setTimeout(() => enableEnvelopeRows(form), 0);
  });
  window.addEventListener("pageshow", (event) => {
    if (event.persisted) {
      enableEnvelopeRows(form);
    }
  });
};

if (typeof window.CRM?.onLocalesReady === "function") {
  window.CRM.onLocalesReady(packEnvelopeForm);
}
