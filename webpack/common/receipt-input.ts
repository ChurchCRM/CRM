import { shrinkToBox } from "../photo-utils";

// Photos are shrunk on the device, so a phone photo fits the server's upload limit
// and leaves without its location.
async function prepareReceipts(input: HTMLInputElement, doesNotFit: (name: string) => string): Promise<void> {
  const { maxFiles, maxBytes, maxTotalBytes, limit } = input.dataset;
  const feedback = document.querySelector<HTMLElement>("#expense-receipts-problem");
  const buttons = input.form?.querySelectorAll<HTMLButtonElement>('button[type="submit"]:not(:disabled)') ?? [];
  const kept = new DataTransfer();
  const problems: string[] = [];
  let total = 0;
  for (const button of buttons) button.disabled = true;

  for (let file of input.files ?? []) {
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
      problems.push(doesNotFit(file.name));
    } else {
      total += file.size;
      kept.items.add(file);
    }
  }

  input.files = kept.files;
  input.classList.toggle("is-invalid", problems.length > 0);
  if (feedback) feedback.textContent = problems.join(" ");
  for (const button of buttons) button.disabled = false;
}

/** Readies the page's receipt field, `#expense-receipt-files`, each time files are chosen. */
export function initReceiptInput(doesNotFit: (name: string) => string): void {
  const input = document.querySelector<HTMLInputElement>("#expense-receipt-files");
  input?.addEventListener("change", () => prepareReceipts(input, doesNotFit));
}
