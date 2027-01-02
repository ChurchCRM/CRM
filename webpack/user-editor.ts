/**
 * Admin → User Editor and Role Editor: the person picker, the access preview for the unsaved
 * role selection (GET /admin/api/users/access-preview), and the confirmation
 * before a save removes every role or replaces old permissions.
 */
import { buildAdminAPIUrl } from "./api-utils";
import { confirmAction } from "./common/confirm-action";
import { escapeHtml } from "./utils/escape-html";

interface PreviewRow {
  key: string;
  label: string;
  allowed: boolean;
  note: string | null;
}

interface PreviewGroup {
  group: string;
  rows: PreviewRow[];
}

function t(key: string): string {
  if (typeof i18next === "undefined" || typeof i18next.t !== "function") {
    return key;
  }
  const translated = i18next.t(key);
  return translated === undefined || translated === "" ? key : translated;
}

function selectedValues(form: HTMLFormElement, name: string): string[] {
  return Array.from(form.querySelectorAll<HTMLInputElement>(`input[name="${name}"]`))
    .filter((input) => input.type === "hidden" || input.checked)
    .map((input) => input.value);
}

function renderRow(row: PreviewRow): string {
  const icon = row.allowed ? "fa-check text-success" : "fa-circle-minus text-secondary";
  const note = row.note === null ? "" : `<small class="d-block text-secondary">${escapeHtml(row.note)}</small>`;
  return `<li class="d-flex align-items-start py-1" data-cy="preview-row" data-permission="${escapeHtml(row.key)}" data-allowed="${row.allowed}">
    <i class="fa-solid ${icon} me-2 mt-1"></i><span>${escapeHtml(row.label)}${note}</span>
  </li>`;
}

function renderPreview(groups: PreviewGroup[]): string {
  return groups
    .map(
      (group) => `<div class="mb-3">
  <div class="small fw-bold text-uppercase text-secondary mb-1">${escapeHtml(group.group)}</div>
  <ul class="list-unstyled mb-0">${group.rows.map(renderRow).join("")}</ul>
</div>`,
    )
    .join("");
}

function initPreview(form: HTMLFormElement, accessAreas = false): void {
  const body = document.getElementById("accessPreviewBody");
  if (!body) {
    return;
  }
  let request = 0;
  const refresh = async (): Promise<void> => {
    const params = new URLSearchParams();
    if (accessAreas) {
      params.append("accessAreas", "1");
    }
    const userId = form.dataset.userId ?? "0";
    if (userId !== "0") {
      params.append("userId", userId);
    }
    for (const role of selectedValues(form, "roles[]")) {
      params.append("roles[]", role);
    }
    const current = ++request;
    try {
      const response = await fetch(`${buildAdminAPIUrl("users/access-preview")}?${params.toString()}`, {
        credentials: "same-origin",
      });
      if (!response.ok) {
        throw new Error(String(response.status));
      }
      const data = (await response.json()) as { groups: PreviewGroup[] };
      if (current === request) {
        body.innerHTML = renderPreview(data.groups);
      }
    } catch {
      if (current === request) {
        window.CRM?.notify?.(t("Could not refresh the preview."), { type: "danger" });
      }
    }
  };
  form.addEventListener("change", (event) => {
    const target = event.target as HTMLInputElement;
    if (target.name === "roles[]") {
      void refresh();
    }
  });
}

/** A disabled role can be taken away, and then not given back. */
function initDisabledRoles(form: HTMLFormElement): void {
  for (const box of form.querySelectorAll<HTMLInputElement>("input[data-role-disabled]")) {
    // The browser may restore an earlier untick after a reload.
    box.disabled ||= !box.checked;
    box.addEventListener("change", () => {
      box.disabled = !box.checked;
    });
  }
}

function initSaveConfirm(form: HTMLFormElement): void {
  const held = Number(form.dataset.heldRoles ?? "0");
  const replaces = form.dataset.replaces;
  let confirmed = false;
  form.addEventListener("submit", (event) => {
    const noRole = selectedValues(form, "roles[]").length === 0;
    if (confirmed || !(replaces || (noRole && held > 0))) {
      return;
    }
    event.preventDefault();
    const lines = [
      ...(replaces ? [`${t("These old permissions are turned off and cannot be turned back on:")} ${replaces}`] : []),
      ...(noRole ? [t("This person will keep only what every login can do.")] : []),
    ];
    confirmAction(
      replaces ? t("Move this person to roles?") : t("Remove every role?"),
      lines.map((line) => `<p>${escapeHtml(line)}</p>`).join(""),
      () => {
        confirmed = true;
        form.requestSubmit();
      },
      {
        tone: "warning",
        confirmLabel: replaces ? t("Move to roles") : t("Remove roles"),
        cancelLabel: t("Cancel"),
      },
    );
  });
}

function confirmSubmit(
  form: HTMLFormElement,
  title: string,
  message: string,
  tone: "danger" | "warning",
  confirmLabel: string,
): void {
  let confirmed = false;
  form.addEventListener("submit", (event) => {
    if (confirmed) {
      return;
    }
    event.preventDefault();
    confirmAction(
      title,
      escapeHtml(message),
      () => {
        confirmed = true;
        form.requestSubmit();
      },
      { tone, confirmLabel, cancelLabel: t("Cancel") },
    );
  });
}

function initMoveToRoles(form: HTMLFormElement): void {
  const all = document.getElementById("moveAll") as HTMLInputElement;
  const boxes = Array.from(form.querySelectorAll<HTMLInputElement>('input[name="users[]"]'));
  const syncAll = (): void => {
    const count = boxes.filter((box) => box.checked).length;
    all.checked = count > 0 && count === boxes.length;
    all.indeterminate = count > 0 && count < boxes.length;
  };
  all.addEventListener("change", () => {
    for (const box of boxes) {
      box.checked = all.checked;
    }
  });
  form.addEventListener("change", syncAll);
  // The browser may restore ticks after a reload.
  syncAll();

  let confirmed = false;
  form.addEventListener("submit", (event) => {
    const names = boxes.filter((box) => box.checked).map((box) => box.dataset.name ?? "");
    if (confirmed || names.length === 0) {
      return;
    }
    event.preventDefault();
    confirmAction(
      t("Move these people to roles?"),
      `<ul class="mb-3">${names.map((name) => `<li>${escapeHtml(name)}</li>`).join("")}</ul>${escapeHtml(
        t("They get the suggested roles. Their old permissions are turned off and cannot be turned back on."),
      )}`,
      () => {
        confirmed = true;
        form.requestSubmit();
      },
      { tone: "warning", confirmLabel: t("Move to roles"), cancelLabel: t("Cancel") },
    );
  });
}

function initUseRolesOnly(button: HTMLElement): void {
  button.addEventListener("click", () =>
    confirmAction(
      t("Use only roles?"),
      escapeHtml(t("Old permissions stop working for everyone. You cannot go back.")),
      async () => {
        const response = await fetch(buildAdminAPIUrl("system/config/sAuthorizationMode"), {
          method: "POST",
          credentials: "same-origin",
          headers: { "Content-Type": "application/json", "X-CSRF-Token": button.dataset.csrfToken ?? "" },
          body: JSON.stringify({ value: "roles-only" }),
        });
        if (response.ok) {
          window.location.reload();
          return;
        }
        const { message } = (await response.json().catch(() => ({}))) as { message?: string };
        window.CRM?.notify?.(message ?? t("Could not save."), { type: "danger" });
      },
      { tone: "warning", confirmLabel: t("Use only roles"), cancelLabel: t("Cancel") },
    ),
  );
}

function init(): void {
  const personSelect = document.getElementById("personSelect") as HTMLSelectElement | null;
  if (personSelect && !personSelect.tomselect) {
    new window.TomSelect(personSelect);
  }
  const form = document.getElementById("userEditorForm") as HTMLFormElement | null;
  if (form) {
    initPreview(form);
    initDisabledRoles(form);
    initSaveConfirm(form);
  }
  const roleForm = document.getElementById("roleEditorForm") as HTMLFormElement | null;
  if (roleForm) {
    initPreview(roleForm, true);
  }
  const moveForm = document.getElementById("moveToRolesForm") as HTMLFormElement | null;
  if (moveForm) {
    initMoveToRoles(moveForm);
  }
  const deleteForm = document.getElementById("roleDeleteForm") as HTMLFormElement | null;
  if (deleteForm) {
    confirmSubmit(deleteForm, t("Delete this role?"), t("This cannot be undone."), "danger", t("Delete Role"));
  }
  for (const form of document.querySelectorAll<HTMLFormElement>("form.js-disable-role")) {
    confirmSubmit(
      form,
      t("Disable this role?"),
      t("Nobody can be given it, and people who have it get nothing from it until you enable it again."),
      "warning",
      t("Disable"),
    );
  }
  const rolesOnly = document.getElementById("useRolesOnly");
  if (rolesOnly) {
    initUseRolesOnly(rolesOnly);
  }
  const ownerForm = document.getElementById("makeOwnerForm") as HTMLFormElement | null;
  if (ownerForm) {
    confirmSubmit(
      ownerForm,
      t("Make this person the Owner?"),
      t("The Owner can do everything, and only the Owner can hand this over later."),
      "warning",
      t("Make Owner"),
    );
  }
}

if (typeof window.CRM?.onLocalesReady === "function") {
  window.CRM.onLocalesReady(init);
} else {
  document.addEventListener("DOMContentLoaded", init);
}
