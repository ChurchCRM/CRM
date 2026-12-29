import { buildAPIUrl, getRootPath } from "../api-utils";
import { notifyError } from "../common/notify";
import { escapeHtml } from "../utils/escape-html";
import {
  fillSelect,
  formatDate,
  type Option,
  optionName,
  t,
  WizardCustomFields,
  type WizardFormats,
  type WizardGroup,
} from "./create-wizard-fields";

/**
 * The guided Add Person wizard (/people/person/wizard). Collects name and contact details, an
 * existing family and role, classification, group assignments and custom fields, then posts
 * everything once to POST /api/persons and opens the new person.
 */

interface WizardConfig {
  familyRoles: Option[];
  classifications: Option[];
  grades: Option[];
  groups: WizardGroup[];
  family: { id: number; name: string; label: string } | null;
  formats: WizardFormats;
  csrfToken: string;
}

interface FamilySearchResponse {
  Families?: { Id: number; name: string; displayName: string; isActive: boolean }[];
}

/** `GET /api/families/search/{query}` needs two characters, or a family ID. */
const MIN_FAMILY_QUERY = 2;

class PersonWizard {
  private readonly config: WizardConfig;
  private readonly form: HTMLFormElement;
  private readonly steps: string[];
  private readonly groups = new Map<number, number>();
  private readonly customFields: WizardCustomFields;
  private familyPicker: TomSelectInstance | null = null;
  private familyName = "";
  private familyLabel = "";
  private current = 0;
  private saving = false;

  constructor(config: WizardConfig, form: HTMLFormElement) {
    this.config = config;
    this.form = form;
    this.steps = Array.from(form.querySelectorAll<HTMLElement>("[data-step]")).map((s) => s.dataset.step ?? "");
    this.customFields = new WizardCustomFields(form, config.formats);
  }

  start(): void {
    fillSelect(this.select("roleId"), this.config.familyRoles, "-");
    fillSelect(this.select("classificationId"), this.config.classifications, "-");
    fillSelect(this.select("gradeId"), this.config.grades, "-");
    if (this.config.grades.length === 0) {
      document.getElementById("wizard-grade-col")?.classList.add("d-none");
    }
    this.initFamilyPicker();
    this.initGroups();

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
            return;
          }
        }
        this.show(target);
      });
    });
    this.show(0);
  }

  private input(field: string): HTMLInputElement {
    return this.form.querySelector(`[data-field="${field}"]`) as HTMLInputElement;
  }

  private select(field: string): HTMLSelectElement {
    return this.form.querySelector(`[data-field="${field}"]`) as HTMLSelectElement;
  }

  private value(field: string): string {
    return this.input(field).value.trim();
  }

  private familyId(): number {
    return Number(this.familyPicker?.getValue() || this.select("familyId").value) || 0;
  }

  private initFamilyPicker(): void {
    const select = this.select("familyId");
    const family = this.config.family;
    if (family) {
      const option = new Option(family.label, String(family.id), true, true);
      option.dataset.name = family.name;
      option.dataset.data = JSON.stringify({ id: String(family.id), text: family.label, name: family.name });
      select.add(option);
    }
    if (typeof window.TomSelect === "function") {
      this.familyPicker = new window.TomSelect(select, {
        valueField: "id",
        labelField: "text",
        searchField: [],
        maxOptions: null,
        allowEmptyOption: true,
        placeholder: select.dataset.placeholder,
        onChange: () => this.familyChanged(),
        load: (query: string, callback: (results?: { id: string; text: string }[]) => void) => {
          if (query.length < MIN_FAMILY_QUERY && !/^\d+$/.test(query)) {
            callback();
            return;
          }
          fetch(buildAPIUrl(`families/search/${encodeURIComponent(query)}`))
            .then((res) => res.json())
            .then((data: FamilySearchResponse) => {
              callback(
                (data.Families ?? []).map((f) => ({
                  id: String(f.Id),
                  text: `${f.displayName} (#${f.Id})${f.isActive ? "" : ` (${t("Inactive")})`}`,
                  name: f.name,
                })),
              );
            })
            .catch(() => callback());
        },
        plugins: ["clear_button"],
      });
    } else {
      select.addEventListener("change", () => this.familyChanged());
    }
    this.familyChanged();
  }

  private familyChanged(): void {
    const id = this.familyId();
    const role = this.select("roleId");
    role.disabled = id === 0;
    if (id === 0) {
      role.value = "0";
    }
    const option = this.familyPicker?.options[String(id)];
    const selected = this.select("familyId").selectedOptions[0];
    this.familyLabel = id === 0 ? "" : String(option?.text ?? selected?.text ?? "");
    this.familyName = id === 0 ? "" : String(option?.name ?? selected?.dataset.name ?? "");
    document.getElementById("wizard-person-lastName-hint")?.classList.toggle("d-none", id === 0);
  }

  private initGroups(): void {
    const groupSelect = document.getElementById("wizard-group-select") as HTMLSelectElement | null;
    const roleSelect = document.getElementById("wizard-group-role") as HTMLSelectElement | null;
    if (!groupSelect || !roleSelect) {
      return;
    }
    fillSelect(groupSelect, this.config.groups, t("Select a group"));
    const syncRoles = (): void => {
      const group = this.config.groups.find((g) => g.id === Number(groupSelect.value));
      fillSelect(roleSelect, group?.roles ?? [], null, group?.defaultRoleId ?? 0);
      roleSelect.disabled = group === undefined;
    };
    groupSelect.addEventListener("change", syncRoles);
    syncRoles();
    document.getElementById("wizard-group-add")?.addEventListener("click", () => {
      const groupId = Number(groupSelect.value);
      if (groupId === 0) {
        return;
      }
      this.groups.set(groupId, Number(roleSelect.value));
      groupSelect.value = "0";
      syncRoles();
      this.renderGroupBadges();
    });
  }

  private groupLabel(groupId: number, roleId: number): string {
    const group = this.config.groups.find((g) => g.id === groupId);
    const roleName = optionName(group?.roles ?? [], roleId);
    return roleName ? `${group?.name ?? ""} · ${roleName}` : (group?.name ?? "");
  }

  private renderGroupBadges(): void {
    const list = document.getElementById("wizard-group-list");
    if (!list) {
      return;
    }
    list.innerHTML = "";
    for (const [groupId, roleId] of this.groups) {
      const badge = document.createElement("span");
      badge.className = "badge bg-blue-lt text-blue wizard-group-badge";
      badge.innerHTML = `${escapeHtml(this.groupLabel(groupId, roleId))}
        <button type="button" class="btn-close ms-1" aria-label="${escapeHtml(t("Remove"))}"></button>`;
      badge.querySelector("button")?.addEventListener("click", () => {
        this.groups.delete(groupId);
        this.renderGroupBadges();
      });
      list.appendChild(badge);
    }
  }

  /** Checks one step; on a problem, shows the step that holds it and focuses the field. */
  private checkStep(index: number): boolean {
    const step = this.steps[index];
    if (step === "person") {
      if (this.value("firstName") === "") {
        this.fieldError("person", this.input("firstName"), t("First name must be entered"));
        return false;
      }
      const email = this.input("email");
      if (!email.checkValidity()) {
        this.fieldError("person", email, email.validationMessage);
        return false;
      }
    }
    // The last name can come from the family, so it is checked once the family is chosen.
    if (step === "family" && this.value("lastName") === "" && this.familyId() === 0) {
      this.fieldError("person", this.input("lastName"), t("Enter a last name."));
      return false;
    }
    if (step === "custom") {
      const invalid = this.customFields.firstInvalidMoney();
      if (invalid) {
        this.show(index);
        invalid.focus();
        return false;
      }
    }
    return true;
  }

  private fieldError(step: string, input: HTMLElement, message: string): void {
    this.show(this.steps.indexOf(step));
    input.classList.add("is-invalid");
    input.focus();
    input.addEventListener("input", () => input.classList.remove("is-invalid"), { once: true });
    notifyError(escapeHtml(message));
  }

  private show(index: number): void {
    this.current = Math.max(0, Math.min(index, this.steps.length - 1));
    const step = this.steps[this.current];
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
    document.getElementById("person-wizard-steps")?.scrollIntoView({ block: "nearest" });
  }

  private fullName(): string {
    return [
      this.value("firstName"),
      this.value("middleName"),
      this.value("lastName") || this.familyName,
      this.value("suffix"),
    ]
      .filter(Boolean)
      .join(" ");
  }

  private payload(): Record<string, unknown> {
    return {
      person: {
        firstName: this.value("firstName"),
        middleName: this.value("middleName"),
        lastName: this.value("lastName"),
        suffix: this.value("suffix"),
        gender: Number(this.select("gender").value),
        birthDate: this.value("birthDate"),
        hideAge: this.input("hideAge").checked,
        email: this.value("email"),
        cellPhone: this.value("cellPhone"),
        homePhone: this.value("homePhone"),
        familyId: this.familyId(),
        roleId: Number(this.select("roleId").value),
        classificationId: Number(this.select("classificationId").value),
        gradeId: Number(this.select("gradeId").value) || null,
        groups: Array.from(this.groups, ([groupId, roleId]) => ({
          groupId,
          roleId,
          roleName: optionName(this.config.groups.find((g) => g.id === groupId)?.roles ?? [], roleId) || undefined,
        })),
      },
      customFields: this.customFields.values(),
    };
  }

  private renderReview(): void {
    const review = document.getElementById("wizard-review");
    if (!review) {
      return;
    }
    const row = (label: string, value: string): string =>
      value
        ? `<dt class="col-5 col-md-3">${escapeHtml(label)}</dt><dd class="col-7 col-md-9">${escapeHtml(value)}</dd>`
        : "";
    const gender = Number(this.select("gender").value);
    const family = this.familyId() === 0 ? "" : this.familyLabel;
    const role = family ? optionName(this.config.familyRoles, Number(this.select("roleId").value)) : "";
    const groups = Array.from(this.groups, ([groupId, roleId]) => this.groupLabel(groupId, roleId)).join(", ");

    review.innerHTML = `
      <dl class="row mb-0">
        ${row(t("Name"), this.fullName())}
        ${row(t("Gender"), gender === 1 ? t("Male") : gender === 2 ? t("Female") : "")}
        ${row(t("Birth Date"), formatDate(this.value("birthDate"), this.config.formats))}
        ${row(t("Email"), this.value("email"))}
        ${row(t("Mobile Phone"), this.value("cellPhone"))}
        ${row(t("Home Phone"), this.value("homePhone"))}
        ${row(t("Family"), family)}
        ${row(t("Family Role"), role)}
        ${row(t("Classification"), optionName(this.config.classifications, Number(this.select("classificationId").value)))}
        ${row(t("Grade"), optionName(this.config.grades, Number(this.select("gradeId").value)))}
        ${row(t("Groups"), groups)}
        ${row(t("Custom Fields"), this.customFields.summary())}
      </dl>`;
  }

  private async submit(): Promise<void> {
    if (this.saving) {
      return;
    }
    for (let i = 0; i < this.steps.length; i++) {
      if (!this.checkStep(i)) {
        return;
      }
    }
    this.saving = true;
    const button = document.getElementById("wizard-create") as HTMLButtonElement;
    button.disabled = true;
    const errorBox = document.getElementById("person-wizard-errors") as HTMLElement;
    errorBox.classList.add("d-none");

    let body: { message?: string; errors?: Record<string, string>; person?: { url?: string } } = {};
    let status = 0;
    try {
      const response = await fetch(buildAPIUrl("persons"), {
        method: "POST",
        headers: { "Content-Type": "application/json", "X-CSRF-Token": this.config.csrfToken },
        body: JSON.stringify(this.payload()),
      });
      status = response.status;
      body = await response.json().catch(() => ({}));
    } catch {
      status = 0;
    }

    const ok = status >= 200 && status < 300;
    if (ok && body.person?.url) {
      window.location.assign(body.person.url);
      return;
    }

    // Without a clear refusal the person may already be saved, so Create stays off.
    if (status === 0 || ok || status >= 500) {
      this.showUnknownOutcome(errorBox);
      return;
    }

    this.saving = false;
    button.disabled = false;
    const errors = Object.values(body.errors ?? {});
    errorBox.innerHTML = `<strong>${escapeHtml(body.message || t("The person could not be created."))}</strong>${
      errors.length ? `<ul class="mb-0">${errors.map((e) => `<li>${escapeHtml(e)}</li>`).join("")}</ul>` : ""
    }`;
    errorBox.classList.remove("d-none");
    const firstPath = Object.keys(body.errors ?? {})[0] ?? "";
    const stepFor = firstPath.startsWith("customFields.")
      ? "custom"
      : /^person\.(familyId|roleId)$/.test(firstPath)
        ? "family"
        : /^person\.(classificationId|gradeId)$/.test(firstPath)
          ? "classification"
          : firstPath === "person.groups"
            ? "groups"
            : firstPath
              ? "person"
              : "review";
    this.show(Math.max(0, this.steps.indexOf(stepFor)));
    errorBox.scrollIntoView({ block: "nearest" });
  }

  private showUnknownOutcome(errorBox: HTMLElement): void {
    errorBox.innerHTML = `<strong>${escapeHtml(t("The server did not confirm whether this person was saved."))}</strong>
      <div>${escapeHtml(t("Look for them in the people list before you try again."))}
      <a class="alert-link" href="${escapeHtml(`${getRootPath()}/people/list`)}" target="_blank" rel="noopener">${escapeHtml(t("Open the people list"))}</a></div>`;
    errorBox.classList.remove("d-none");
    errorBox.scrollIntoView({ block: "nearest" });
  }
}

function init(): void {
  const form = document.getElementById("person-wizard-form") as HTMLFormElement | null;
  const config = window.CRM?.personWizard as WizardConfig | undefined;
  if (form && config) {
    new PersonWizard(config, form).start();
  }
}

if (typeof window.CRM?.onLocalesReady === "function") {
  window.CRM.onLocalesReady(init);
} else {
  document.addEventListener("DOMContentLoaded", init);
}
