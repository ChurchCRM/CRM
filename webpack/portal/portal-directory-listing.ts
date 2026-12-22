/**
 * Member Portal — Profile → Church directory (`profile/directory.html.twig`): saves whether the
 * member is listed through `POST /api/portal/me/directory`. The page sends only what the member
 * changed since it loaded (each input's defaultChecked), so a choice staff made meanwhile stays.
 */
import { genericFailureMessage, getCsrfToken, postPortalJSON, showPortalToast, t } from "./portal-forms";

interface DirectoryChoice {
  listed: boolean;
  show: Record<string, boolean>;
}

/** The household's details: a save of them names the family the page showed. */
const HOUSEHOLD_FIELDS = ["familyAddress", "familyHomePhone", "wedding"];

/** Only the boxes the member changed since the page loaded or last saved. */
function requestBody(form: HTMLFormElement): Record<string, unknown> {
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
    body.familyId = Number(form.dataset.familyId);
  }
  return body;
}

/** The saved choice becomes what the boxes show and what the next save compares with. */
function keepSaved(form: HTMLFormElement, directory: DirectoryChoice): void {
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

async function save(form: HTMLFormElement): Promise<void> {
  const result = await postPortalJSON<{ directory?: DirectoryChoice; changed?: boolean }>(
    form.action,
    requestBody(form),
    getCsrfToken(form),
  );
  if (!result.ok || !result.data.directory) {
    showPortalToast("danger", genericFailureMessage(result));
    return;
  }
  keepSaved(form, result.data.directory);
  showPortalToast(
    "success",
    result.data.changed ? t("Your directory choice has been saved.") : t("Nothing had changed, so nothing was saved."),
  );
}

function init(): void {
  const form = document.getElementById("portal-directory-form") as HTMLFormElement | null;
  if (!form) {
    return;
  }
  followListed(form);
  const button = document.getElementById("portal-directory-save") as HTMLButtonElement | null;
  form.addEventListener("submit", (event) => {
    event.preventDefault();
    if (button) {
      button.disabled = true;
    }
    save(form)
      .catch(() => showPortalToast("danger", t("Nothing was saved. Please try again.")))
      .finally(() => {
        if (button) {
          button.disabled = false;
        }
      });
  });
}

if (document.readyState === "loading") {
  document.addEventListener("DOMContentLoaded", init);
} else {
  init();
}
