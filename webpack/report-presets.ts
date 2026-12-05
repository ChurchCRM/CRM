/**
 * Saved report presets. A preset is the set of named controls of one options form;
 * loading it fills the form, and the user runs the report with the form's own buttons.
 */
import { buildAPIUrl } from "./api-utils";
import { confirmAction } from "./common/confirm-action";

type Value = string | string[];
interface Preset {
  id: number;
  name: string;
  options: Record<string, Value>;
}
type Control = HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement;
type EnhancedSelect = HTMLSelectElement & { tomselect?: { setValue: (value: string[] | string) => void } };

const SKIPPED = ["hidden", "submit", "button", "reset", "file", "password"];

const fieldName = (control: Control): string => control.name.replace(/\[\]$/, "");

function controls(form: HTMLFormElement): Control[] {
  return Array.from(form.elements).filter(
    (el): el is Control =>
      (el instanceof HTMLInputElement || el instanceof HTMLSelectElement || el instanceof HTMLTextAreaElement) &&
      el.name !== "" &&
      !SKIPPED.includes(el.type),
  );
}

function read(form: HTMLFormElement): Record<string, Value> {
  const options: Record<string, Value> = {};
  for (const control of controls(form)) {
    const name = fieldName(control);
    if (control instanceof HTMLSelectElement && control.multiple) {
      options[name] = Array.from(control.selectedOptions, (option) => option.value);
    } else if (control instanceof HTMLInputElement && control.type === "radio") {
      if (control.checked) {
        options[name] = control.value;
      }
    } else if (control instanceof HTMLInputElement && control.type === "checkbox") {
      options[name] = control.checked ? control.value : "";
    } else {
      options[name] = control.value;
    }
  }
  return options;
}

function apply(form: HTMLFormElement, options: Record<string, Value>): void {
  for (const control of controls(form)) {
    const value = options[fieldName(control)];
    if (value === undefined) {
      continue;
    }
    if (control instanceof HTMLSelectElement) {
      const values = Array.isArray(value) ? value : [value];
      const enhanced = control as EnhancedSelect;
      if (enhanced.tomselect) {
        enhanced.tomselect.setValue(control.multiple ? values : (values[0] ?? ""));
      } else {
        for (const option of Array.from(control.options)) {
          option.selected = values.includes(option.value);
        }
      }
    } else if (control instanceof HTMLInputElement && (control.type === "radio" || control.type === "checkbox")) {
      control.checked = value === control.value;
    } else {
      control.value = String(value);
    }
    control.dispatchEvent(new Event("change", { bubbles: true }));
  }
  for (const details of Array.from(form.querySelectorAll("details"))) {
    details.open = true;
  }
}

async function request(path: string, init: RequestInit = {}): Promise<{ id?: number; presets: Preset[] }> {
  const response = await fetch(buildAPIUrl(path), {
    credentials: "same-origin",
    headers: { Accept: "application/json", "Content-Type": "application/json" },
    ...init,
  });
  const body = await response.json();
  if (!response.ok) {
    throw new Error(body.message ?? String(response.status));
  }
  return body;
}

function wire(): void {
  const panel = document.getElementById("reportPresets");
  const form = document.getElementById(panel?.dataset.form ?? "") as HTMLFormElement | null;
  if (!panel || !form) {
    return;
  }
  const path = `report-presets/${panel.dataset.report}`;
  const select = document.getElementById("reportPresetSelect") as HTMLSelectElement;
  const name = document.getElementById("reportPresetName") as HTMLInputElement;
  const load = document.getElementById("reportPresetLoad") as HTMLButtonElement;
  const remove = document.getElementById("reportPresetDelete") as HTMLButtonElement;
  const save = document.getElementById("reportPresetSave") as HTMLButtonElement;
  let presets: Preset[] = [];

  const selected = (): Preset | undefined => presets.find((preset) => String(preset.id) === select.value);
  const sync = (): void => {
    load.disabled = remove.disabled = !selected();
  };
  const show = (list: Preset[], id?: number): void => {
    presets = list;
    select.length = 1;
    for (const preset of presets) {
      select.add(new Option(preset.name, String(preset.id)));
    }
    select.value = id === undefined ? "" : String(id);
    sync();
  };
  const fail = (error: Error): void => {
    window.CRM?.notify?.(error.message, { type: "danger" });
  };

  select.addEventListener("change", () => {
    name.value = selected()?.name ?? "";
    sync();
  });
  load.addEventListener("click", () => {
    const preset = selected();
    if (preset) {
      apply(form, preset.options);
      window.CRM?.notify?.(i18next.t("Preset loaded. Check the options, then run the report."), { type: "success" });
    }
  });
  save.addEventListener("click", () => {
    request(path, { method: "POST", body: JSON.stringify({ name: name.value, options: read(form) }) })
      .then((body) => {
        show(body.presets, body.id);
        window.CRM?.notify?.(i18next.t("Preset saved"), { type: "success" });
      })
      .catch(fail);
  });
  remove.addEventListener("click", () => {
    const preset = selected();
    if (!preset) {
      return;
    }
    const label = document.createElement("span");
    label.textContent = preset.name;
    confirmAction(i18next.t("Delete Preset"), label.outerHTML, () => {
      request(`${path}/${preset.id}`, { method: "DELETE" })
        .then((body) => {
          show(body.presets);
          name.value = "";
        })
        .catch(fail);
    });
  });
  name.addEventListener("keydown", (event) => {
    if (event.key === "Enter") {
      event.preventDefault();
      save.click();
    }
  });

  request(path)
    .then((body) => show(body.presets))
    .catch(fail);
}

// The panel's script tag precedes the options form, so wait for the whole page.
function start(): void {
  if (typeof window.CRM?.onLocalesReady === "function") {
    window.CRM.onLocalesReady(wire);
  } else {
    wire();
  }
}

if (document.readyState === "loading") {
  document.addEventListener("DOMContentLoaded", start);
} else {
  start();
}

export {};
