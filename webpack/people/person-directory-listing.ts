import { notifyError, notifySuccess } from "../common/notify";
import { formatTimeElements } from "../ministries/components/ui";
import { escapeHtml } from "../utils/escape-html";

/**
 * The person page's Directory Listing dialog (src/people/views/partials/person-directory-dialog.php),
 * opened from the Actions menu: staff with Edit Records change whether the person is listed and
 * which details show, through POST /api/person/{id}/directory. The dialog sends only what its editor
 * changed since it loaded (each input's defaultChecked), so a choice somebody else made meanwhile,
 * the person's own included, stays. The dialog's status, warning and boxes show the saved state; the
 * timeline gets the note on the next load. Closing the dialog without saving drops its edits.
 */

interface SavedDirectory {
  listed: boolean;
  show: Record<string, boolean>;
  summary: string;
  selfOptOutDate: string;
  selfOptOutDateText: string;
}

interface DirectoryAnswer {
  message?: string;
  directory?: SavedDirectory;
  changed?: boolean;
}

/** The household's details: a save of them names the family the dialog showed. */
const HOUSEHOLD_FIELDS = ["familyAddress", "familyHomePhone", "wedding"];

function t(key: string): string {
  if (typeof i18next === "undefined" || typeof i18next.t !== "function") {
    return key;
  }
  const translated = i18next.t(key);
  return translated === undefined || translated === "" ? key : translated;
}

/** Only the boxes the editor changed since the dialog loaded or last saved. */
function requestBody(modal: HTMLElement, form: HTMLFormElement): Record<string, unknown> {
  const body: Record<string, unknown> = {};
  const listed = form.querySelector<HTMLInputElement>('[name="listed"]');
  if (listed && listed.checked !== listed.defaultChecked) {
    body.listed = listed.checked;
  }
  const show: Record<string, boolean> = {};
  form.querySelectorAll<HTMLInputElement>('input[name^="show-"]').forEach((input) => {
    if (input.checked !== input.defaultChecked) {
      show[input.name.slice("show-".length)] = input.checked;
    }
  });
  if (Object.keys(show).length > 0) {
    body.show = show;
  }
  if (HOUSEHOLD_FIELDS.some((field) => field in show)) {
    body.familyId = Number(modal.dataset.familyId);
  }
  return body;
}

/**
 * The details gray out while the person is not listed and come back when they are; their checked
 * state stays, so listing again restores what was chosen. Returns the resync, for a reset form.
 */
function followListed(form: HTMLFormElement): () => void {
  const listed = form.querySelector<HTMLInputElement>('[name="listed"]');
  const sync = (): void => {
    form.querySelectorAll<HTMLInputElement>('input[name^="show-"]').forEach((input) => {
      input.disabled = !(listed?.checked ?? false);
    });
  };
  listed?.addEventListener("change", sync);
  sync();
  return sync;
}

/** The saved state becomes what the boxes show and what the next save compares with. */
function keepSaved(form: HTMLFormElement, directory: SavedDirectory): void {
  const listed = form.querySelector<HTMLInputElement>('[name="listed"]');
  if (listed) {
    listed.defaultChecked = directory.listed;
    listed.checked = directory.listed;
    listed.dispatchEvent(new Event("change"));
  }
  form.querySelectorAll<HTMLInputElement>('input[name^="show-"]').forEach((input) => {
    const shows = directory.show[input.name.slice("show-".length)];
    if (typeof shows === "boolean") {
      input.defaultChecked = shows;
      input.checked = shows;
    }
  });
}

/** The warning that the person took themselves out, while that choice stands. */
function showSelfOptOut(directory: SavedDirectory): void {
  const warning = document.getElementById("person-directory-self-opt-out");
  const date = warning?.querySelector("time");
  if (!warning || !date) {
    return;
  }
  date.dateTime = directory.selfOptOutDate;
  date.textContent = directory.selfOptOutDateText;
  formatTimeElements(warning);
  warning.classList.toggle("d-none", directory.selfOptOutDate === "");
}

function showSaved(directory: SavedDirectory): void {
  showSelfOptOut(directory);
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
      body: JSON.stringify(requestBody(modal, form)),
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
  keepSaved(form, answer.directory);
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
  const syncListed = followListed(form);
  // Closing without saving (Cancel, Escape, the backdrop) drops the edits: the boxes go back to the
  // saved state, so the next save does not send what the editor walked away from.
  modal.addEventListener("hidden.bs.modal", () => {
    form.reset();
    syncListed();
  });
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
