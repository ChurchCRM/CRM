import { buildAPIUrl } from "../api-utils";
import { notifyError } from "../common/notify";
import { escapeHtml } from "../utils/escape-html";

/**
 * The guided Add Family wizard (/people/family/wizard). Collects family details, address, members,
 * group assignments, properties, custom fields and a note, then posts everything once to
 * POST /api/families and opens the new family.
 */

interface Option {
  id: number;
  name: string;
}

interface WizardGroup extends Option {
  defaultRoleId: number;
  roles: Option[];
}

interface WizardConfig {
  familyRoles: Option[];
  classifications: Option[];
  grades: Option[];
  groups: WizardGroup[];
  headRoleId: number;
  spouseRoleId: number;
  childRoleId: number;
  defaults: { city: string; state: string; zip: string; country: string };
  formats: {
    date: string;
    dateLocale: string;
    currencySymbol: string;
    currencyPosition: string;
    currencyThousandsSeparator: string;
    currencyDecimalSeparator: string;
    thousandsSeparator: string;
    decimalPoint: string;
    moneyGrouping: number[];
  };
  csrfToken: string;
}

interface Member {
  key: number;
  element: HTMLElement;
  groups: Map<number, number>;
}

function t(key: string): string {
  if (typeof i18next === "undefined" || typeof i18next.t !== "function") {
    return key;
  }
  const translated = i18next.t(key);
  return translated === undefined || translated === "" ? key : translated;
}

function fillSelect(select: HTMLSelectElement, options: Option[], blankLabel: string | null, selected = 0): void {
  select.innerHTML = "";
  if (blankLabel !== null) {
    select.add(new Option(blankLabel, "0"));
  }
  for (const option of options) {
    select.add(new Option(option.name, String(option.id), false, option.id === selected));
  }
}

function formatDate(iso: string, { date: pattern, dateLocale }: WizardConfig["formats"]): string {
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
function parseMoney(data: string, thousands: string, decimal: string, grouping: number[] = []): string | null {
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

function formatMoney(raw: string, formats: WizardConfig["formats"]): string {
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

class FamilyWizard {
  private readonly config: WizardConfig;
  private readonly form: HTMLFormElement;
  private readonly steps: string[];
  private readonly members: Member[] = [];
  private current = 0;
  private nextMemberKey = 0;
  private readonly stateRequestTokens = new Map<string, number>();
  private saving = false;

  constructor(config: WizardConfig, form: HTMLFormElement) {
    this.config = config;
    this.form = form;
    this.steps = Array.from(form.querySelectorAll<HTMLElement>("[data-step]")).map((s) => s.dataset.step ?? "");
  }

  start(): void {
    this.field("family.city").value = this.config.defaults.city;
    this.field("family.state").value = this.config.defaults.state;
    this.field("family.zip").value = this.config.defaults.zip;
    void this.initCountry("wizard-family-country", this.config.defaults.country, this.config.defaults.state);
    void this.initCountry("wizard-second-country", this.config.defaults.country, "");

    this.addMember(this.config.headRoleId);
    this.addMember(this.config.spouseRoleId);

    document.getElementById("wizard-add-member")?.addEventListener("click", () => {
      this.addMember(this.config.childRoleId)
        .element.querySelector<HTMLInputElement>("[data-member-field=firstName]")
        ?.focus();
    });
    document.getElementById("wizard-second-toggle")?.addEventListener("change", (event) => {
      const on = (event.target as HTMLInputElement).checked;
      document.getElementById("wizard-second-address")?.classList.toggle("d-none", !on);
    });
    this.form.querySelectorAll<HTMLInputElement>(".wizard-property-check").forEach((check) => {
      check.addEventListener("change", () => {
        check
          .closest("[data-property-id]")
          ?.querySelector(".wizard-property-value")
          ?.classList.toggle("d-none", !check.checked);
      });
    });
    this.form.querySelectorAll<HTMLInputElement>('[data-custom-type="10"] input').forEach((input) => {
      input.setAttribute("aria-describedby", `${input.id}-error`);
      input.addEventListener("input", () => this.checkMoney(input));
    });
    this.form.addEventListener("submit", (event) => event.preventDefault());
    document.getElementById("wizard-back")?.addEventListener("click", () => this.show(this.current - 1));
    document.getElementById("wizard-next")?.addEventListener("click", () => {
      if (this.checkStep(this.current)) {
        this.show(this.current + 1);
      }
    });
    document.getElementById("wizard-create")?.addEventListener("click", () => void this.submit());
    document.querySelectorAll<HTMLElement>("[data-step-link]").forEach((link) => {
      link.addEventListener("click", (event) => {
        event.preventDefault();
        const target = this.steps.indexOf(link.dataset.stepLink ?? "");
        for (let i = this.current; i < target; i++) {
          if (!this.checkStep(i)) {
            this.show(i);
            return;
          }
        }
        this.show(target);
      });
    });
    this.show(0);
  }

  private field(path: string): HTMLInputElement {
    return this.form.querySelector(`[data-field="${path}"]`) as HTMLInputElement;
  }

  private value(path: string): string {
    const input = this.form.querySelector<HTMLInputElement>(`[data-field="${path}"]`);
    return input ? input.value.trim() : "";
  }

  private checked(path: string): boolean {
    return this.form.querySelector<HTMLInputElement>(`[data-field="${path}"]`)?.checked ?? false;
  }

  private async initCountry(selectId: string, country: string, state: string): Promise<void> {
    const select = document.getElementById(selectId) as HTMLSelectElement | null;
    if (!select) {
      return;
    }
    try {
      const response = await fetch(buildAPIUrl("public/data/countries"));
      const countries = (await response.json()) as { code: string; name: string }[];
      select.add(new Option("", ""));
      for (const c of countries) {
        select.add(new Option(c.name, c.code, false, c.code === country || c.name === country));
      }
    } catch {
      select.add(new Option(country, country, true, true));
    }
    select.addEventListener("change", () => void this.loadStates(select, "", true));
    await this.loadStates(select, state);
  }

  private async loadStates(countrySelect: HTMLSelectElement, state: string, countryChanged = false): Promise<void> {
    const targetId = countrySelect.dataset.stateTarget ?? "";
    const current = document.getElementById(targetId) as HTMLInputElement | HTMLSelectElement | null;
    if (!current) {
      return;
    }
    if (countryChanged) {
      current.value = "";
      current.disabled = true;
    }
    // Only the newest lookup per country picker may touch the DOM.
    const token = (this.stateRequestTokens.get(targetId) ?? 0) + 1;
    this.stateRequestTokens.set(targetId, token);
    const requestedCountry = countrySelect.value;
    let states: Record<string, string> = {};
    if (countrySelect.value !== "") {
      try {
        const response = await fetch(buildAPIUrl(`public/data/countries/${countrySelect.value.toLowerCase()}/states`));
        states = (await response.json()) as Record<string, string>;
      } catch {
        states = {};
      }
    }
    if (this.stateRequestTokens.get(targetId) !== token || countrySelect.value !== requestedCountry) {
      return;
    }
    const keep = state || current.value;
    let replacement: HTMLInputElement | HTMLSelectElement;
    if (Object.keys(states).length > 0) {
      const select = document.createElement("select");
      select.className = "form-select";
      select.add(new Option("", ""));
      for (const [code, name] of Object.entries(states)) {
        select.add(new Option(name, code, false, code === keep || name === keep));
      }
      replacement = select;
    } else {
      const input = document.createElement("input");
      input.type = "text";
      input.className = "form-control";
      input.maxLength = 30;
      input.value = keep;
      replacement = input;
    }
    replacement.id = current.id;
    replacement.dataset.field = current.dataset.field;
    current.replaceWith(replacement);
  }

  private addMember(roleId: number): Member {
    const template = document.getElementById("wizard-member-template") as HTMLTemplateElement;
    const element = (template.content.firstElementChild as HTMLElement).cloneNode(true) as HTMLElement;
    const member: Member = { key: this.nextMemberKey++, element, groups: new Map() };

    element.querySelectorAll<HTMLElement>("[data-member-field]").forEach((input) => {
      const id = `wizard-member-${member.key}-${input.dataset.memberField}`;
      input.id = id;
      const label = input.closest(".mb-3")?.querySelector<HTMLLabelElement>("label.form-label");
      if (label) {
        label.htmlFor = id;
      }
    });
    fillSelect(this.memberSelect(member, "roleId"), this.config.familyRoles, "-", roleId);
    fillSelect(this.memberSelect(member, "classificationId"), this.config.classifications, "-");
    fillSelect(this.memberSelect(member, "gradeId"), this.config.grades, "-");
    if (this.config.grades.length === 0) {
      element.querySelector(".wizard-grade-col")?.classList.add("d-none");
    }
    element.querySelector(".wizard-remove-member")?.addEventListener("click", () => this.removeMember(member));
    this.memberInput(member, "firstName").addEventListener("input", () => this.renumber());

    document.getElementById("wizard-members")?.appendChild(element);
    this.members.push(member);
    this.renumber();
    return member;
  }

  private removeMember(member: Member): void {
    if (this.members.length === 1) {
      notifyError(escapeHtml(t("A family needs at least one member.")));
      return;
    }
    member.element.remove();
    this.members.splice(this.members.indexOf(member), 1);
    this.renumber();
  }

  private renumber(): void {
    this.members.forEach((member, index) => {
      const title = member.element.querySelector(".wizard-member-title");
      if (title) {
        title.textContent = this.memberName(member) || `${t("Member")} ${index + 1}`;
      }
    });
  }

  private memberInput(member: Member, field: string): HTMLInputElement {
    return member.element.querySelector(`[data-member-field="${field}"]`) as HTMLInputElement;
  }

  private memberSelect(member: Member, field: string): HTMLSelectElement {
    return member.element.querySelector(`[data-member-field="${field}"]`) as HTMLSelectElement;
  }

  private memberName(member: Member): string {
    const first = this.memberInput(member, "firstName").value.trim();
    const last = this.memberInput(member, "lastName").value.trim() || this.value("family.name");
    return first ? `${first} ${last}`.trim() : "";
  }

  private namedMembers(): Member[] {
    return this.members.filter((member) => this.memberName(member) !== "");
  }

  private checkStep(index: number): boolean {
    const step = this.steps[index];
    if (step === "family" && this.value("family.name") === "") {
      this.fieldError(this.field("family.name"), t("You must enter a name"));
      return false;
    }
    if (step === "members") {
      if (this.namedMembers().length === 0) {
        this.fieldError(this.memberInput(this.members[0], "firstName"), t("Add at least one family member"));
        return false;
      }
      const invalidEmail = this.members
        .map((m) => this.memberInput(m, "email"))
        .find((input) => !input.checkValidity());
      if (invalidEmail) {
        this.fieldError(invalidEmail, invalidEmail.validationMessage);
        return false;
      }
    }
    if (step === "extras") {
      const invalid = Array.from(this.form.querySelectorAll<HTMLInputElement>('[data-custom-type="10"] input')).filter(
        (input) => !this.checkMoney(input),
      );
      if (invalid.length > 0) {
        this.show(index);
        invalid[0].focus();
        return false;
      }
    }
    return true;
  }

  private checkMoney(input: HTMLInputElement): boolean {
    const raw = input.value.trim();
    const { thousandsSeparator, decimalPoint, moneyGrouping } = this.config.formats;
    const parsed = parseMoney(raw, thousandsSeparator, decimalPoint, moneyGrouping);
    const valid = raw === "" || (parsed !== null && Math.abs(Number(parsed)) <= 99_999_999.99);
    input.classList.toggle("is-invalid", !valid);
    input.setAttribute("aria-invalid", String(!valid));
    const feedback = document.getElementById(`${input.id}-error`);
    feedback?.classList.toggle("d-none", valid);
    feedback?.classList.toggle("d-block", !valid);
    return valid;
  }

  private fieldError(input: HTMLElement, message: string): void {
    input.classList.add("is-invalid");
    input.focus();
    input.addEventListener("input", () => input.classList.remove("is-invalid"), { once: true });
    notifyError(escapeHtml(message));
  }

  private show(index: number): void {
    this.current = Math.max(0, Math.min(index, this.steps.length - 1));
    const step = this.steps[this.current];
    if (step === "groups") {
      this.renderGroups();
    }
    if (step === "review") {
      this.renderReview();
    }
    this.form.querySelectorAll<HTMLElement>("[data-step]").forEach((section) => {
      section.classList.toggle("d-none", section.dataset.step !== step);
    });
    document.querySelectorAll<HTMLElement>("[data-step-nav]").forEach((item) => {
      item.classList.toggle("active", item.dataset.stepNav === step);
    });
    const last = this.current === this.steps.length - 1;
    (document.getElementById("wizard-back") as HTMLButtonElement).disabled = this.current === 0;
    document.getElementById("wizard-next")?.classList.toggle("d-none", last);
    document.getElementById("wizard-create")?.classList.toggle("d-none", !last);
    document.getElementById("family-wizard-steps")?.scrollIntoView({ block: "nearest" });
  }

  private renderGroups(): void {
    const container = document.getElementById("wizard-member-groups");
    if (!container) {
      return;
    }
    container.innerHTML = "";
    for (const member of this.namedMembers()) {
      const block = document.createElement("div");
      block.className = "mb-4";
      block.dataset.memberKey = String(member.key);
      block.innerHTML = `
        <h4 class="mb-2">${escapeHtml(this.memberName(member))}</h4>
        <div class="row g-2 align-items-end">
          <div class="col-12 col-md-5"><select class="form-select wizard-group-select" aria-label="${escapeHtml(t("Group"))}"></select></div>
          <div class="col-8 col-md-4"><select class="form-select wizard-group-role" aria-label="${escapeHtml(t("Role"))}"></select></div>
          <div class="col-4 col-md-3"><button type="button" class="btn btn-outline-primary w-100 wizard-group-add"><i class="fa-solid fa-plus me-1"></i>${escapeHtml(t("Add"))}</button></div>
        </div>
        <div class="d-flex flex-wrap gap-2 mt-2 wizard-group-list"></div>`;
      const groupSelect = block.querySelector(".wizard-group-select") as HTMLSelectElement;
      const roleSelect = block.querySelector(".wizard-group-role") as HTMLSelectElement;
      fillSelect(groupSelect, this.config.groups, t("Select a group"));
      const syncRoles = (): void => {
        const group = this.config.groups.find((g) => g.id === Number(groupSelect.value));
        fillSelect(roleSelect, group?.roles ?? [], null, group?.defaultRoleId ?? 0);
        roleSelect.disabled = group === undefined;
      };
      groupSelect.addEventListener("change", syncRoles);
      syncRoles();
      block.querySelector(".wizard-group-add")?.addEventListener("click", () => {
        const groupId = Number(groupSelect.value);
        if (groupId === 0) {
          return;
        }
        member.groups.set(groupId, Number(roleSelect.value));
        groupSelect.value = "0";
        syncRoles();
        this.renderGroupBadges(member, block);
      });
      this.renderGroupBadges(member, block);
      container.appendChild(block);
    }
  }

  private renderGroupBadges(member: Member, block: HTMLElement): void {
    const list = block.querySelector(".wizard-group-list") as HTMLElement;
    list.innerHTML = "";
    for (const [groupId, roleId] of member.groups) {
      const group = this.config.groups.find((g) => g.id === groupId);
      const role = group?.roles.find((r) => r.id === roleId);
      const badge = document.createElement("span");
      badge.className = "badge bg-blue-lt text-blue wizard-group-badge";
      badge.innerHTML = `${escapeHtml(group?.name ?? "")}${role ? ` · ${escapeHtml(role.name)}` : ""}
        <button type="button" class="btn-close ms-1" aria-label="${escapeHtml(t("Remove"))}"></button>`;
      badge.querySelector("button")?.addEventListener("click", () => {
        member.groups.delete(groupId);
        this.renderGroupBadges(member, block);
      });
      list.appendChild(badge);
    }
  }

  private selectedProperties(): { propertyId: number; value: string; name: string }[] {
    return Array.from(this.form.querySelectorAll<HTMLInputElement>(".wizard-property-check:checked")).map((check) => ({
      propertyId: Number(check.value),
      name: check.dataset.propertyName ?? "",
      value:
        check.closest("[data-property-id]")?.querySelector<HTMLInputElement>(".wizard-property-value")?.value.trim() ??
        "",
    }));
  }

  private customFieldValues(): Record<string, string> {
    const values: Record<string, string> = {};
    this.form.querySelectorAll<HTMLElement>("[data-custom-field]").forEach((wrapper) => {
      const id = wrapper.dataset.customField ?? "";
      const radio = wrapper.querySelector<HTMLInputElement>(`input[type=radio][name="${id}"]:checked`);
      const input = wrapper.querySelector<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>(
        `[name="${id}"]:not([type=radio])`,
      );
      values[id] = radio ? radio.value : (input?.value ?? "");
    });
    return values;
  }

  private countryName(name: string): string {
    const field = this.field(name);
    return field instanceof HTMLSelectElement && field.value
      ? (field.selectedOptions[0]?.text ?? field.value)
      : field.value;
  }

  private customFieldDisplay(wrapper: HTMLElement): string {
    const id = wrapper.dataset.customField ?? "";
    const value = this.customFieldValues()[id] ?? "";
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
      return formatDate(value, this.config.formats);
    }
    if (wrapper.dataset.customType === "10") {
      return formatMoney(value, this.config.formats);
    }
    return value;
  }

  private payload(): Record<string, unknown> {
    const address = (prefix: string): Record<string, string> => ({
      address1: this.value(`${prefix}.address1`),
      address2: this.value(`${prefix}.address2`),
      city: this.value(`${prefix}.city`),
      state: this.value(`${prefix}.state`),
      zip: this.value(`${prefix}.zip`),
      country: this.value(`${prefix}.country`),
    });
    const secondOn = (document.getElementById("wizard-second-toggle") as HTMLInputElement | null)?.checked ?? false;
    return {
      family: {
        name: this.value("family.name"),
        homePhone: this.value("family.homePhone"),
        weddingDate: this.value("family.weddingDate"),
        externalId: this.value("family.externalId"),
        sendNewsletter: this.checked("family.sendNewsletter"),
        ...address("family"),
        secondAddress: secondOn
          ? { ...address("family.secondAddress"), isMailing: this.checked("family.secondAddress.isMailing") }
          : {},
      },
      members: this.members.map((member) => ({
        firstName: this.memberInput(member, "firstName").value.trim(),
        middleName: this.memberInput(member, "middleName").value.trim(),
        lastName: this.memberInput(member, "lastName").value.trim(),
        suffix: this.memberInput(member, "suffix").value.trim(),
        roleId: Number(this.memberInput(member, "roleId").value),
        gender: Number(this.memberInput(member, "gender").value),
        birthDate: this.memberInput(member, "birthDate").value,
        hideAge: this.memberInput(member, "hideAge").checked,
        classificationId: Number(this.memberInput(member, "classificationId").value),
        gradeId: Number(this.memberInput(member, "gradeId").value) || null,
        email: this.memberInput(member, "email").value.trim(),
        cellPhone: this.memberInput(member, "cellPhone").value.trim(),
        groups: this.memberName(member) ? Array.from(member.groups, ([groupId, roleId]) => ({ groupId, roleId })) : [],
      })),
      properties: this.selectedProperties().map(({ propertyId, value }) => ({ propertyId, value })),
      customFields: this.customFieldValues(),
      note: { text: this.value("note.text"), private: this.checked("note.private") },
      addToCart: this.checked("addToCart"),
    };
  }

  private renderReview(): void {
    const review = document.getElementById("wizard-review");
    if (!review) {
      return;
    }
    const optionName = (options: Option[], id: number): string => options.find((o) => o.id === id)?.name ?? "";
    const formatAddress = (prefix: string): string =>
      [
        this.value(`${prefix}.address1`),
        this.value(`${prefix}.address2`),
        [this.value(`${prefix}.city`), this.value(`${prefix}.state`), this.value(`${prefix}.zip`)]
          .filter(Boolean)
          .join(" "),
        this.countryName(`${prefix}.country`),
      ]
        .filter(Boolean)
        .join(", ");
    const address = formatAddress("family");
    const secondOn = (document.getElementById("wizard-second-toggle") as HTMLInputElement | null)?.checked ?? false;
    const secondPresent =
      secondOn &&
      (this.value("family.secondAddress.address1") !== "" || this.value("family.secondAddress.city") !== "");
    const secondAddress = secondPresent ? formatAddress("family.secondAddress") : "";
    const secondIsMailing = secondAddress !== "" && this.checked("family.secondAddress.isMailing");
    const addressRow = (label: string, value: string, mailing: boolean): string =>
      value
        ? `<dt class="col-5 col-md-3">${escapeHtml(label)}</dt><dd class="col-7 col-md-9">${escapeHtml(value)}${
            mailing ? ` <span class="badge bg-blue-lt text-blue ms-1">${escapeHtml(t("Mailing Address"))}</span>` : ""
          }</dd>`
        : "";
    const row = (label: string, value: string): string =>
      value
        ? `<dt class="col-5 col-md-3">${escapeHtml(label)}</dt><dd class="col-7 col-md-9">${escapeHtml(value)}</dd>`
        : "";

    const members = this.namedMembers()
      .map((member) => {
        const role = optionName(this.config.familyRoles, Number(this.memberInput(member, "roleId").value));
        const groups = Array.from(member.groups, ([groupId, roleId]) => {
          const group = this.config.groups.find((g) => g.id === groupId);
          const roleName = optionName(group?.roles ?? [], roleId);
          return roleName ? `${group?.name ?? ""} · ${roleName}` : (group?.name ?? "");
        }).join(", ");
        return `<li class="list-group-item"><strong>${escapeHtml(this.memberName(member))}</strong>
          ${role ? `<span class="badge bg-secondary-lt text-secondary ms-1">${escapeHtml(role)}</span>` : ""}
          ${groups ? `<div class="small text-secondary"><i class="fa-solid fa-user-group me-1"></i>${escapeHtml(groups)}</div>` : ""}</li>`;
      })
      .join("");

    const properties = this.selectedProperties()
      .map((p) => (p.value ? `${p.name}: ${p.value}` : p.name))
      .join(", ");
    const customFields = Array.from(this.form.querySelectorAll<HTMLElement>("[data-custom-field]"))
      .map((wrapper) => {
        const value = this.customFieldDisplay(wrapper);
        return value ? `${wrapper.dataset.customLabel}: ${value}` : "";
      })
      .filter(Boolean)
      .join(", ");

    review.innerHTML = `
      <dl class="row mb-3">
        ${row(t("Family Name"), this.value("family.name"))}
        ${row(t("Home Phone"), this.value("family.homePhone"))}
        ${row(t("Wedding Date"), formatDate(this.value("family.weddingDate"), this.config.formats))}
        ${addressRow(t("Address"), address, !secondIsMailing)}
        ${addressRow(t("Second Address"), secondAddress, secondIsMailing)}
        ${row(t("Properties"), properties)}
        ${row(t("Custom Fields"), customFields)}
        ${row(t("Note"), this.value("note.text"))}
      </dl>
      <h4>${escapeHtml(t("Members"))}</h4>
      <ul class="list-group" id="wizard-review-members">${members}</ul>`;
  }

  private async submit(): Promise<void> {
    if (this.saving) {
      return;
    }
    for (let i = 0; i < this.steps.length; i++) {
      if (!this.checkStep(i)) {
        this.show(i);
        return;
      }
    }
    this.saving = true;
    const button = document.getElementById("wizard-create") as HTMLButtonElement;
    button.disabled = true;
    const errorBox = document.getElementById("family-wizard-errors") as HTMLElement;
    errorBox.classList.add("d-none");

    let body: { message?: string; errors?: Record<string, string>; family?: { url?: string } } = {};
    let ok = false;
    try {
      const response = await fetch(buildAPIUrl("families"), {
        method: "POST",
        headers: { "Content-Type": "application/json", "X-CSRF-Token": this.config.csrfToken },
        body: JSON.stringify(this.payload()),
      });
      ok = response.ok;
      body = await response.json().catch(() => ({}));
    } catch {
      ok = false;
    }

    if (ok && body.family?.url) {
      window.location.assign(body.family.url);
      return;
    }

    this.saving = false;
    button.disabled = false;
    const errors = Object.values(body.errors ?? {});
    errorBox.innerHTML = `<strong>${escapeHtml(body.message || t("The family could not be created."))}</strong>${
      errors.length ? `<ul class="mb-0">${errors.map((e) => `<li>${escapeHtml(e)}</li>`).join("")}</ul>` : ""
    }`;
    errorBox.classList.remove("d-none");
    const firstPath = Object.keys(body.errors ?? {})[0] ?? "";
    const stepFor = firstPath.startsWith("members.")
      ? firstPath.endsWith(".groups")
        ? "groups"
        : "members"
      : firstPath.startsWith("family.") && /address|city|state|zip|country/i.test(firstPath)
        ? "address"
        : firstPath.startsWith("family.")
          ? "family"
          : firstPath
            ? "extras"
            : "review";
    this.show(Math.max(0, this.steps.indexOf(stepFor)));
    errorBox.scrollIntoView({ block: "nearest" });
  }
}

function init(): void {
  const form = document.getElementById("family-wizard-form") as HTMLFormElement | null;
  const config = window.CRM?.familyWizard as WizardConfig | undefined;
  if (form && config) {
    new FamilyWizard(config, form).start();
  }
}

if (typeof window.CRM?.onLocalesReady === "function") {
  window.CRM.onLocalesReady(init);
} else {
  document.addEventListener("DOMContentLoaded", init);
}
