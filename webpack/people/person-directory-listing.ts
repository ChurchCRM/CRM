import { notifyError, notifySuccess } from "../common/notify";
import { escapeHtml } from "../utils/escape-html";

/**
 * The person page's Directory Listing dialog (src/people/views/partials/person-directory-dialog.php),
 * opened from the Actions menu: staff with Edit Records change whether the person is listed and
 * which details show, through POST /api/person/{id}/directory. The dialog's status shows the saved
 * state; the timeline gets the note on the next load.
 */

interface DirectoryAnswer {
  message?: string;
  directory?: { listed: boolean; summary: string };
  changed?: boolean;
}

function t(key: string): string {
  if (typeof i18next === "undefined" || typeof i18next.t !== "function") {
    return key;
  }
  const translated = i18next.t(key);
  return translated === undefined || translated === "" ? key : translated;
}

function requestBody(form: HTMLFormElement): Record<string, unknown> {
  const show: Record<string, boolean> = {};
  form.querySelectorAll<HTMLInputElement>('input[name^="show-"]').forEach((input) => {
    show[input.name.slice("show-".length)] = input.checked;
  });
  return { listed: form.querySelector<HTMLInputElement>('[name="listed"]')?.checked ?? false, show };
}

/**
 * The details gray out while the person is not listed and come back when they are; their checked
 * state stays, so listing again restores what was chosen.
 */
function followListed(form: HTMLFormElement): void {
  const listed = form.querySelector<HTMLInputElement>('[name="listed"]');
  const sync = (): void => {
    form.querySelectorAll<HTMLInputElement>('input[name^="show-"]').forEach((input) => {
      input.disabled = !(listed?.checked ?? false);
    });
  };
  listed?.addEventListener("change", sync);
  sync();
}

function showSaved(directory: { listed: boolean; summary: string }): void {
  const status = document.getElementById("person-directory-status");
  if (!status) {
    return;
  }
  status.textContent = directory.summary;
  status.dataset.listed = directory.listed ? "1" : "0";
  status.classList.toggle("bg-green-lt", directory.listed);
  status.classList.toggle("text-green", directory.listed);
  status.classList.toggle("bg-secondary-lt", !directory.listed);
  status.classList.toggle("text-secondary", !directory.listed);
}

async function save(modal: HTMLElement, form: HTMLFormElement): Promise<boolean> {
  const failed = t("The directory setting was not saved.");
  let answer: DirectoryAnswer = {};
  let ok = false;
  try {
    const response = await fetch(`${window.CRM?.root ?? ""}/api/person/${modal.dataset.personId}/directory`, {
      method: "POST",
      headers: { "content-type": "application/json", "X-CSRF-Token": modal.dataset.csrfToken ?? "" },
      body: JSON.stringify(requestBody(form)),
    });
    ok = response.ok;
    answer = await response.json();
  } catch {
    // Reported below with the fallback message.
  }
  if (!ok || !answer.directory) {
    notifyError(escapeHtml(answer.message || failed));
    return false;
  }
  showSaved(answer.directory);
  notifySuccess(
    escapeHtml(
      answer.changed ? t("The directory setting has been saved.") : t("Nothing had changed, so nothing was saved."),
    ),
  );
  return true;
}

export function initDirectoryListing(): void {
  const form = document.getElementById("person-directory-form") as HTMLFormElement | null;
  const modal = document.getElementById("person-directory-modal");
  if (!form || !modal) {
    return;
  }
  followListed(form);
  const saveButton = document.getElementById("person-directory-save") as HTMLButtonElement | null;
  // Bootstrap ignores hide() while the dialog is still opening, so a quick save waits for it to open.
  let opening = false;
  modal.addEventListener("show.bs.modal", () => {
    opening = true;
  });
  modal.addEventListener("shown.bs.modal", () => {
    opening = false;
  });
  const close = (): void => {
    if (opening) {
      modal.addEventListener("shown.bs.modal", close, { once: true });
      return;
    }
    window.bootstrap.Modal.getOrCreateInstance(modal).hide();
  };
  form.addEventListener("submit", (event) => {
    event.preventDefault();
    if (saveButton) {
      saveButton.disabled = true;
    }
    void save(modal, form).then((saved) => {
      if (saveButton) {
        saveButton.disabled = false;
      }
      if (saved) {
        close();
      }
    });
  });
}
