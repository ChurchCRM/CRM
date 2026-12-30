/**
 * Field helpers shared by the Add Family and Add Person wizards: option lists, date and money
 * display on the review step, and the custom field inputs rendered by
 * src/people/views/partials/wizard-custom-fields.php.
 */

export interface Option {
  id: number;
  name: string;
}

export interface WizardGroup extends Option {
  defaultRoleId: number;
  roles: Option[];
}

/** CustomFieldUtils::wizardFormats() */
export interface WizardFormats {
  date: string;
  dateLocale: string;
  currencySymbol: string;
  currencyPosition: string;
  currencyThousandsSeparator: string;
  currencyDecimalSeparator: string;
  thousandsSeparator: string;
  decimalPoint: string;
  moneyGrouping: number[];
}

export function t(key: string): string {
  if (typeof i18next === "undefined" || typeof i18next.t !== "function") {
    return key;
  }
  const translated = i18next.t(key);
  return translated === undefined || translated === "" ? key : translated;
}

export function fillSelect(
  select: HTMLSelectElement,
  options: Option[],
  blankLabel: string | null,
  selected = 0,
): void {
  select.innerHTML = "";
  if (blankLabel !== null) {
    select.add(new Option(blankLabel, "0"));
  }
  for (const option of options) {
    select.add(new Option(option.name, String(option.id), false, option.id === selected));
  }
}

export function optionName(options: Option[], id: number): string {
  return options.find((o) => o.id === id)?.name ?? "";
}

export function formatDate(iso: string, { date: pattern, dateLocale }: WizardFormats): string {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);
  if (!match) {
    return iso;
  }
  const [, year, month, day] = match;
  const date = new Date(`${iso}T00:00:00Z`);
  let locale = "en-US";
  try {
    [locale = locale] = Intl.getCanonicalLocales(dateLocale);
  } catch {
    // sLanguage accepts any string; a malformed tag must not break the Review step.
  }
  const name = (options: Intl.DateTimeFormatOptions): string =>
    new Intl.DateTimeFormat(locale, { ...options, calendar: "gregory", timeZone: "UTC" }).format(date);
  const tokens: Record<string, string> = {
    Y: year,
    y: year.slice(2),
    m: month,
    n: String(Number(month)),
    d: day,
    j: String(Number(day)),
    M: name({ month: "short" }),
    F: name({ month: "long" }),
    D: name({ weekday: "short" }),
    l: name({ weekday: "long" }),
  };
  return pattern.replace(/\\.|[YymndjMFDl]/g, (token) => (token.startsWith("\\") ? token.slice(1) : tokens[token]));
}

function escapeRegExp(value: string): string {
  return value.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
}

/** Same rules as CustomFieldUtils::parseMoney(), so the review shows the amount save stores. */
export function parseMoney(data: string, thousands: string, decimal: string, grouping: number[] = []): string | null {
  if (/^[+-]?[0-9]+(?:\.[0-9]{1,2})?$/.test(data)) {
    return data;
  }
  const point = decimal === "" ? "." : decimal;
  let grouped = "";
  if (thousands !== "" && thousands !== point) {
    const separator = escapeRegExp(thousands);
    const [last = 3, rest = last] = grouping;
    grouped = `|[0-9]{1,3}(?:${separator}[0-9]{3})+|[0-9]{1,${rest}}(?:${separator}[0-9]{${rest}})*${separator}[0-9]{${last}}`;
  }
  const match = new RegExp(`^([+-]?(?:[0-9]+${grouped}))(?:${escapeRegExp(point)}([0-9]{1,2}))?$`).exec(data);
  if (!match) {
    return null;
  }
  const integer = thousands === "" ? match[1] : match[1].split(thousands).join("");
  return match[2] !== undefined ? `${integer}.${match[2]}` : integer;
}

/** Same grouping as CurrencyFormatter::format(): the configured separators, two fraction digits. */
function formatConfiguredNumber(amount: number, thousands: string, decimal: string): string {
  const [integer, fraction] = amount.toFixed(2).split(".");
  const sign = integer.startsWith("-") ? "-" : "";
  const digits = sign ? integer.slice(1) : integer;
  const grouped = thousands === "" ? digits : digits.replace(/\B(?=(\d{3})+(?!\d))/g, () => thousands);
  return `${sign}${grouped}${decimal}${fraction}`;
}

export function formatMoney(raw: string, formats: WizardFormats): string {
  const trimmed = raw.trim();
  if (trimmed === "") {
    return "";
  }
  // Save parses with the locale separators; also accept the configured display
  // separators so an amount typed as it is shown elsewhere reviews correctly.
  const canonical =
    parseMoney(trimmed, formats.thousandsSeparator, formats.decimalPoint, formats.moneyGrouping) ??
    parseMoney(trimmed, formats.currencyThousandsSeparator, formats.currencyDecimalSeparator);
  if (canonical === null) {
    return raw;
  }
  const amount = Number(canonical);
  if (!Number.isFinite(amount)) {
    return raw;
  }
  const number = formatConfiguredNumber(amount, formats.currencyThousandsSeparator, formats.currencyDecimalSeparator);
  return formats.currencyPosition === "after"
    ? `${number} ${formats.currencySymbol}`
    : `${formats.currencySymbol}${number}`;
}

/** The custom field inputs inside one wizard form. */
export class WizardCustomFields {
  private readonly root: HTMLElement;
  private readonly formats: WizardFormats;

  constructor(root: HTMLElement, formats: WizardFormats) {
    this.root = root;
    this.formats = formats;
    this.moneyInputs().forEach((input) => {
      input.setAttribute("aria-describedby", `${input.id}-error`);
      input.addEventListener("input", () => this.checkMoney(input));
    });
  }

  /** The first money input that does not parse, after marking every invalid one. */
  firstInvalidMoney(): HTMLInputElement | undefined {
    return this.moneyInputs().filter((input) => !this.checkMoney(input))[0];
  }

  values(): Record<string, string> {
    const values: Record<string, string> = {};
    this.wrappers().forEach((wrapper) => {
      const id = wrapper.dataset.customField ?? "";
      const radio = wrapper.querySelector<HTMLInputElement>(`input[type=radio][name="${id}"]:checked`);
      const input = wrapper.querySelector<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>(
        `[name="${id}"]:not([type=radio])`,
      );
      values[id] = radio ? radio.value : (input?.value ?? "");
    });
    return values;
  }

  /** "Label: value" for each filled field, as the review step shows them. */
  summary(): string {
    const values = this.values();
    return this.wrappers()
      .map((wrapper) => {
        const value = this.display(wrapper, values[wrapper.dataset.customField ?? ""] ?? "");
        return value ? `${wrapper.dataset.customLabel}: ${value}` : "";
      })
      .filter(Boolean)
      .join(", ");
  }

  private wrappers(): HTMLElement[] {
    return Array.from(this.root.querySelectorAll<HTMLElement>("[data-custom-field]"));
  }

  private moneyInputs(): HTMLInputElement[] {
    return Array.from(this.root.querySelectorAll<HTMLInputElement>('[data-custom-type="10"] input'));
  }

  private checkMoney(input: HTMLInputElement): boolean {
    const raw = input.value.trim();
    const parsed = parseMoney(
      raw,
      this.formats.thousandsSeparator,
      this.formats.decimalPoint,
      this.formats.moneyGrouping,
    );
    const valid = raw === "" || (parsed !== null && Math.abs(Number(parsed)) <= 99_999_999.99);
    input.classList.toggle("is-invalid", !valid);
    input.setAttribute("aria-invalid", String(!valid));
    const feedback = document.getElementById(`${input.id}-error`);
    feedback?.classList.toggle("d-none", valid);
    feedback?.classList.toggle("d-block", !valid);
    return valid;
  }

  private display(wrapper: HTMLElement, value: string): string {
    const id = wrapper.dataset.customField ?? "";
    const radio = wrapper.querySelector<HTMLInputElement>(`input[type=radio][name="${id}"]:checked`);
    if (radio) {
      return radio.value === ""
        ? ""
        : (wrapper.querySelector(`label[for="${radio.id}"]`)?.textContent?.trim() ?? value);
    }
    const select = wrapper.querySelector<HTMLSelectElement>(`select[name="${id}"]`);
    if (select) {
      return value === "" || value === "0" || value === "none" ? "" : (select.selectedOptions[0]?.text ?? value);
    }
    const input = wrapper.querySelector<HTMLInputElement>(`input[name="${id}"]:not([type=radio])`);
    if (input?.type === "date") {
      return formatDate(value, this.formats);
    }
    if (wrapper.dataset.customType === "10") {
      return formatMoney(value, this.formats);
    }
    return value;
  }
}
