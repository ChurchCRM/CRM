import { buildAPIUrl, getRootPath, notifyAPIError } from "../api-utils";
import { confirmAction } from "../common/confirm-action";
import { escapeHtml } from "../utils/escape-html";

const t = (key: string, values: Record<string, unknown> = {}): string =>
  i18next.t(key, { ...values, interpolation: { escapeValue: false } });

function placeRequest(method: string, id: number | null, body?: object): Promise<Response> {
  return fetch(buildAPIUrl(id === null ? "locations" : `locations/${id}`), {
    method,
    credentials: "same-origin",
    headers: { "Content-Type": "application/json" },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
}

async function send(method: string, id: number | null, body: object | undefined, fallback: string): Promise<boolean> {
  const response = await placeRequest(method, id, body).catch(() => null);
  if (response?.ok) {
    return true;
  }
  await notifyAPIError(response, fallback);
  return false;
}

function initList(table: HTMLTableElement): void {
  $(table).DataTable({ order: [], ...(window.CRM?.plugin?.dataTable ?? {}) });

  table.addEventListener("click", (event) => {
    const button = (event.target as HTMLElement).closest<HTMLButtonElement>("button[data-place-id]");
    if (!button) {
      return;
    }
    const id = Number(button.dataset.placeId);
    if (button.classList.contains("place-set-active")) {
      send("PUT", id, { IsActive: button.dataset.active === "1" }, t("Save failed")).then((saved) => {
        if (saved) {
          window.location.reload();
        }
      });
    } else if (button.classList.contains("place-delete")) {
      confirmAction(
        t("Delete Place"),
        t("Delete {{name}}? This cannot be undone.", {
          name: escapeHtml(button.dataset.placeName),
        }),
        () => {
          send("DELETE", id, undefined, t("Delete failed")).then((deleted) => {
            if (deleted) {
              window.location.reload();
            }
          });
        },
        { tone: "danger", confirmLabel: t("Delete") },
      );
    }
  });
}

function initEditor(form: HTMLFormElement): void {
  const id = Number(form.dataset.placeId) || null;
  form.addEventListener("submit", (event) => {
    event.preventDefault();
    if (!form.reportValidity()) {
      return;
    }
    const field = (name: string) => form.elements.namedItem(name) as HTMLInputElement;
    const body = {
      ...Object.fromEntries(
        ["Name", "Address", "City", "State", "Zip", "Country", "Phone", "Email", "Timezone"].map((name) => [
          name,
          field(name).value.trim(),
        ]),
      ),
      ShowAddress: field("ShowAddress").checked,
      IsActive: field("IsActive").checked,
    };
    const save = form.querySelector<HTMLButtonElement>("#placeSave");
    if (save) {
      save.disabled = true;
    }
    send(id === null ? "POST" : "PUT", id, body, t("Save failed")).then((saved) => {
      if (saved) {
        window.location.href = `${getRootPath()}/locations/`;
      } else if (save) {
        save.disabled = false;
      }
    });
  });
}

function init(): void {
  const table = document.getElementById("placesTable");
  if (table instanceof HTMLTableElement) {
    initList(table);
  }
  const form = document.getElementById("placeForm");
  if (form instanceof HTMLFormElement) {
    initEditor(form);
  }
}

if (typeof window.CRM?.onLocalesReady === "function") {
  window.CRM.onLocalesReady(init);
} else {
  document.addEventListener("DOMContentLoaded", init);
}
