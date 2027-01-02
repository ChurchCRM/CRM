/**
 * Date Format Preview Module
 *
 * Provides live preview of PHP date format strings in the Localization & Formats form.
 * Converts PHP date tokens (Y, m, d, g, G, i, a, A, …) to their corresponding
 * values using the current date/time, and renders them as a preview string.
 *
 * Named presets: US (m/d/Y), EU (d/m/Y), ISO (Y-m-d)
 */

/** Named date-format presets shown as quick-pick buttons */
export const DATE_PRESETS: ReadonlyArray<{ label: string; format: string }> = [
  { label: "US (m/d/Y)", format: "m/d/Y" },
  { label: "EU (d/m/Y)", format: "d/m/Y" },
  { label: "ISO (Y-m-d)", format: "Y-m-d" },
];

/** Named datetime presets (for the sDateTimeFormat field) */
export const DATETIME_PRESETS: ReadonlyArray<{ label: string; format: string }> = [
  { label: "US 12h", format: "m/d/Y g:i a" },
  { label: "EU 24h", format: "d/m/Y H:i" },
  { label: "ISO 24h", format: "Y-m-d H:i" },
];

/**
 * Convert a PHP date format string to a rendered date string using the given Date.
 *
 * Supported tokens: Y y m n d j H G h g i s A a D l N w M F
 * Unsupported tokens are passed through literally.
 */
export function formatPhpDate(format: string, date: Date): string {
  const pad = (n: number, w = 2): string => String(n).padStart(w, "0");

  const dayNames = ["Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];
  const dayAbbr = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];
  const monthNames = [
    "January",
    "February",
    "March",
    "April",
    "May",
    "June",
    "July",
    "August",
    "September",
    "October",
    "November",
    "December",
  ];

  const year = date.getFullYear();
  const month = date.getMonth(); // 0-based
  const day = date.getDate();
  const hours = date.getHours();
  const minutes = date.getMinutes();
  const seconds = date.getSeconds();
  const dayOfWeek = date.getDay(); // 0=Sunday

  const hour12 = hours % 12 === 0 ? 12 : hours % 12;

  // ISO day of week: 1=Monday ... 7=Sunday
  const isoDay = dayOfWeek === 0 ? 7 : dayOfWeek;

  const tokens: Record<string, string> = {
    Y: String(year),
    y: String(year).slice(-2),
    m: pad(month + 1),
    n: String(month + 1),
    M: monthNames[month].slice(0, 3),
    F: monthNames[month],
    d: pad(day),
    j: String(day),
    H: pad(hours),
    G: String(hours),
    h: pad(hour12),
    g: String(hour12),
    i: pad(minutes),
    s: pad(seconds),
    A: hours < 12 ? "AM" : "PM",
    a: hours < 12 ? "am" : "pm",
    D: dayAbbr[dayOfWeek],
    l: dayNames[dayOfWeek],
    N: String(isoDay),
    w: String(dayOfWeek),
  };

  let result = "";
  let i = 0;
  while (i < format.length) {
    const ch = format[i];
    if (ch === "\\") {
      // Escaped character — emit next char literally
      i++;
      if (i < format.length) {
        result += format[i];
      }
    } else if (ch in tokens) {
      result += tokens[ch];
    } else {
      result += ch;
    }
    i++;
  }
  return result;
}

/**
 * Attach a live preview span + preset buttons beneath a date-format input.
 *
 * @param inputEl - The <input> element containing the PHP date format string
 * @param presets - Array of preset objects to render as buttons (optional)
 */
export function attachDatePreview(
  inputEl: HTMLInputElement,
  presets: ReadonlyArray<{ label: string; format: string }> = DATE_PRESETS,
): void {
  const wrapper = document.createElement("div");
  wrapper.className = "date-format-preview-wrapper mt-1";

  // Preview text span
  const previewSpan = document.createElement("small");
  previewSpan.className = "form-text text-body-secondary date-format-preview";
  wrapper.appendChild(previewSpan);

  // Preset button row
  if (presets.length > 0) {
    const btnRow = document.createElement("div");
    btnRow.className = "mt-1 d-flex flex-wrap gap-1";
    btnRow.setAttribute("aria-label", "Date format presets");

    for (const preset of presets) {
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "btn btn-outline-secondary btn-sm date-preset-btn";
      btn.textContent = preset.label;
      btn.dataset.format = preset.format;
      btn.setAttribute("aria-label", `Set format to ${preset.format}`);

      btn.addEventListener("click", () => {
        inputEl.value = preset.format;
        // Dispatch input event so preview updates
        inputEl.dispatchEvent(new Event("input", { bubbles: true }));
        // Dispatch change so form dirty-tracking picks it up
        inputEl.dispatchEvent(new Event("change", { bubbles: true }));
      });

      btnRow.appendChild(btn);
    }

    wrapper.appendChild(btnRow);
  }

  // Insert wrapper immediately after the input (or its wrapping element)
  inputEl.insertAdjacentElement("afterend", wrapper);

  function updatePreview(): void {
    const fmt = inputEl.value.trim();
    if (!fmt) {
      previewSpan.textContent = "";
      return;
    }
    previewSpan.textContent = `Preview: ${formatPhpDate(fmt, new Date())}`;
  }

  inputEl.addEventListener("input", updatePreview);
  // Run immediately to show preview for pre-populated values
  updatePreview();
}

/**
 * Render a phone-format mask using sample digits.
 *
 * ChurchCRM phone formats use `9` as a digit placeholder (e.g. "(999) 999-9999").
 * Each `9` is replaced with a digit from a fixed sample sequence so the preview
 * shows a realistic example. All other characters pass through literally.
 */
export function formatPhonePreview(format: string): string {
  if (!format) {
    return "";
  }
  // Long enough to cover the widest mask (phone + extension)
  const sampleDigits = "5551234567890123456789";
  let idx = 0;
  let result = "";
  for (const ch of format) {
    if (ch === "9") {
      result += sampleDigits[idx % sampleDigits.length];
      idx++;
    } else {
      result += ch;
    }
  }
  return result;
}

/**
 * Location-friendly phone-format presets (use `9` as a digit placeholder).
 * ChurchCRM serves churches worldwide, so offer common non-US masks too.
 */
export interface PhonePreset {
  label: string;
  format: string;
  /** ISO 3166-1 codes of the countries this format suits. */
  countries?: ReadonlyArray<string>;
}

export const PHONE_PRESETS: ReadonlyArray<PhonePreset> = [
  { label: "US / Canada", format: "(999) 999-9999", countries: ["US", "CA"] },
  { label: "UK", format: "99999 999999", countries: ["GB"] },
  { label: "Intl (E.164)", format: "+99 999 999 9999" },
  { label: "France", format: "99 99 99 99 99", countries: ["FR"] },
  { label: "Germany", format: "9999 9999999", countries: ["DE"] },
  { label: "Australia", format: "9999 999 999", countries: ["AU"] },
  { label: "Norway", format: "99 99 99 99", countries: ["NO"] },
  { label: "Mexico", format: "99 9999 9999", countries: ["MX"] },
  { label: "Russia", format: "+9 (999) 999 99 99", countries: ["RU"] },
];

/** Phone presets that include an extension component */
export const PHONE_EXT_PRESETS: ReadonlyArray<PhonePreset> = [
  { label: "US / Canada", format: "(999) 999-9999 x99999", countries: ["US", "CA"] },
  { label: "UK", format: "99999 999999 x9999", countries: ["GB"] },
  { label: "Intl (E.164)", format: "+99 999 999 9999 x9999" },
  { label: "Norway", format: "99 99 99 99 x9999", countries: ["NO"] },
  { label: "Mexico", format: "99 9999 9999 x9999", countries: ["MX"] },
  { label: "Russia", format: "+9 (999) 999 99 99 x9999", countries: ["RU"] },
];

/** Presets for the church's country first, the rest in their listed order. */
export function orderPresets(presets: ReadonlyArray<PhonePreset>, churchCountry: string | undefined): PhonePreset[] {
  const code = (churchCountry ?? "").toUpperCase();
  const mine = presets.filter((p) => code !== "" && p.countries?.includes(code));
  return [...mine, ...presets.filter((p) => !mine.includes(p))];
}

/**
 * Preset label in the current locale. Labels are the English text; the ones
 * that carry a translation are looked up by literal key so the locale
 * extraction sees the term (the older labels are still English-only). Runs
 * while a button renders, after the locale strings are loaded (see
 * initPhonePresets).
 */
function presetLabel(label: string): string {
  if (typeof i18next !== "undefined") {
    if (label === "Russia") {
      return i18next.t("Russia");
    }
    if (label === "Norway") {
      return i18next.t("Norway");
    }
    if (label === "Mexico") {
      return i18next.t("Mexico");
    }
  }
  return label;
}

/**
 * Render a row of preset buttons beneath an input. Clicking a button sets the
 * input value and dispatches input + change so previews and dirty-tracking
 * update. Lighter than attachDatePreview (no inline preview span).
 */
export function attachPresetButtons(inputEl: HTMLInputElement, presets: ReadonlyArray<PhonePreset>): void {
  const btnRow = document.createElement("div");
  btnRow.className = "mt-1 d-flex flex-wrap gap-1";
  btnRow.setAttribute("aria-label", "Format presets");

  for (const preset of presets) {
    const btn = document.createElement("button");
    btn.type = "button";
    btn.className = "btn btn-outline-secondary btn-sm";
    btn.textContent = presetLabel(preset.label);
    btn.dataset.format = preset.format;
    btn.setAttribute("aria-label", `Set format to ${preset.format}`);
    btn.addEventListener("click", () => {
      inputEl.value = preset.format;
      inputEl.dispatchEvent(new Event("input", { bubbles: true }));
      inputEl.dispatchEvent(new Event("change", { bubbles: true }));
    });
    btnRow.appendChild(btn);
  }

  inputEl.insertAdjacentElement("afterend", btnRow);
}

/**
 * Attach location-friendly phone-format presets to the phone format inputs
 * on the Localization page.
 */
export function initPhonePresets(): void {
  const render = (): void => {
    const churchCountry = document.getElementById("section-phone")?.dataset.churchCountry;
    for (const id of ["sPhoneFormat", "sPhoneFormatCell"]) {
      const el = document.getElementById(id) as HTMLInputElement | null;
      if (el) {
        attachPresetButtons(el, orderPresets(PHONE_PRESETS, churchCountry));
      }
    }
    const ext = document.getElementById("sPhoneFormatWithExt") as HTMLInputElement | null;
    if (ext) {
      attachPresetButtons(ext, orderPresets(PHONE_EXT_PRESETS, churchCountry));
    }
  };

  // The labels are translated as the buttons render, so wait for the locale
  // strings; onLocalesReady calls back at once when they are already loaded.
  if (typeof window.CRM?.onLocalesReady === "function") {
    window.CRM.onLocalesReady(render);
  } else {
    render();
  }
}

/**
 * Wire up the consolidated "Display Preview" summary on the Localization page.
 *
 * Every element with class `.format-preview-value` declares a `data-source`
 * (the id of the format input it mirrors) and a `data-kind` of
 * "date" | "phone". When the source input is empty, the input's
 * placeholder (the documented default) is previewed instead.
 *
 * Call this once from localization.js after DOMContentLoaded.
 */
export function initFormatSummaryPreview(): void {
  function render(el: HTMLElement, src: HTMLInputElement): void {
    const kind = el.dataset.kind || "date";
    const fmt = (src.value.trim() || src.placeholder || "").trim();
    if (!fmt) {
      el.textContent = "—";
      return;
    }
    if (kind === "phone") {
      el.textContent = formatPhonePreview(fmt);
    } else {
      el.textContent = formatPhpDate(fmt, new Date());
    }
  }

  const previews = document.querySelectorAll<HTMLElement>(".format-preview-value");
  for (const el of previews) {
    const sourceId = el.dataset.source;
    if (!sourceId) {
      continue;
    }
    const src = document.getElementById(sourceId) as HTMLInputElement | null;
    if (!src) {
      continue;
    }
    const update = (): void => render(el, src);
    src.addEventListener("input", update);
    src.addEventListener("change", update);
    update();
  }
}

/**
 * Wire up live date previews for all date-format inputs on the Localization page.
 * Call this once from localization.js after DOMContentLoaded.
 */
export function initDateFormatPreviews(): void {
  // Date format fields (use DATE_PRESETS)
  const dateFields: string[] = ["sDateFormatLong", "sDateFormatNoYear", "sDatePickerFormat"];

  // DateTime fields (use DATETIME_PRESETS)
  const datetimeFields: string[] = ["sDateTimeFormat", "sDateFilenameFormat"];

  for (const id of dateFields) {
    const el = document.getElementById(id) as HTMLInputElement | null;
    if (el) {
      attachDatePreview(el, DATE_PRESETS);
    }
  }

  for (const id of datetimeFields) {
    const el = document.getElementById(id) as HTMLInputElement | null;
    if (el) {
      attachDatePreview(el, DATETIME_PRESETS);
    }
  }
}
