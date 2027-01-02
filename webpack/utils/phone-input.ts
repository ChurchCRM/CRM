import { caretAfterDigits, formatPhone, trimDanglingSeparators } from "./phone-format";

const bound = new WeakMap<HTMLInputElement, () => void>();

function maskOf(input: HTMLInputElement): string {
  const config = input.getAttribute("data-phone-mask");
  if (!config) {
    return "";
  }
  try {
    return String(JSON.parse(config).mask ?? "");
  } catch {
    return "";
  }
}

function unbind(input: HTMLInputElement): void {
  bound.get(input)?.();
  bound.delete(input);
}

function bind(input: HTMLInputElement, mask: string): void {
  const onInput = (): void => {
    const value = input.value;
    const caret = input.selectionStart ?? value.length;
    const digitsBeforeCaret = value.slice(0, caret).replace(/\D/g, "").length;
    const atEnd = caret >= value.length;
    const formatted = formatPhone(value, mask);
    if (formatted === value) {
      return;
    }
    input.value = formatted;
    const pos = atEnd ? formatted.length : caretAfterDigits(formatted, digitsBeforeCaret);
    input.setSelectionRange(pos, pos);
  };
  const clean = (): void => {
    input.value = trimDanglingSeparators(input.value);
  };
  const form = input.form;
  input.addEventListener("input", onInput);
  input.addEventListener("blur", clean);
  form?.addEventListener("submit", clean);
  bound.set(input, () => {
    input.removeEventListener("input", onInput);
    input.removeEventListener("blur", clean);
    form?.removeEventListener("submit", clean);
  });
  if (input.value !== "") {
    input.value = formatPhone(input.value, mask);
  }
}

/** A checked "No format" box leaves the number as typed; unchecked formats it with the data-phone-mask format. */
export function togglePhoneMask(checkboxName: string, inputName: string): void {
  const checkbox = document.querySelector<HTMLInputElement>(`input[name="${checkboxName}"]`);
  const input = document.querySelector<HTMLInputElement>(`input[name="${inputName}"]`);
  if (!checkbox || !input) {
    return;
  }
  const update = (): void => {
    unbind(input);
    const mask = maskOf(input);
    if (!checkbox.checked && mask) {
      bind(input, mask);
    }
  };
  update();
  checkbox.addEventListener("change", update);
}

export function initializePhoneMaskToggles(fields: ReadonlyArray<{ checkboxName: string; inputName: string }>): void {
  for (const field of fields) {
    togglePhoneMask(field.checkboxName, field.inputName);
  }
}

/** Pairs NoFormat_X → X and cNoformat-style checkboxes (c1noformat → c1) with their inputs. */
export function initializeAllPhoneMaskToggles(): void {
  const boxes = document.querySelectorAll<HTMLInputElement>(
    'input[type="checkbox"][name^="NoFormat_"], input[type="checkbox"][name$="noformat"]',
  );
  for (const box of boxes) {
    const name = box.name;
    const inputName = (
      /^NoFormat_/i.test(name) ? name.replace(/^NoFormat_/i, "") : name.replace(/noformat$/i, "")
    ).replace(/^_+|_+$/g, "");
    togglePhoneMask(name, inputName);
  }
}

const globalWindow = window as unknown as { CRM?: Record<string, unknown> };
globalWindow.CRM = globalWindow.CRM ?? {};
globalWindow.CRM.formUtils = { togglePhoneMask, initializePhoneMaskToggles, initializeAllPhoneMaskToggles };
