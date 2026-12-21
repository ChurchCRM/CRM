/**
 * Member Portal — Profile → Church directory (`profile/directory.html.twig`): saves whether the
 * member is listed through `POST /api/portal/me/directory`.
 */
import { genericFailureMessage, getCsrfToken, postPortalJSON, showPortalToast, t } from "./portal-forms";

interface DirectoryChoice {
  listed: boolean;
  show: Record<string, boolean>;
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
