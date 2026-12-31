/**
 * Related Families card on the family view: link another family with a
 * relationship type, or remove a link. Both reload the page so the card and
 * its count come from the server.
 */
import { buildAPIUrl } from "../api-utils";
import { confirmAction } from "../common/confirm-action";
import { notifyError } from "../common/notify";
import { escapeHtml } from "../utils/escape-html";

/** `GET /api/families/search/{query}` needs two characters, or a family ID. */
const MIN_QUERY_LENGTH = 2;

interface FamilySearchResponse {
  Families?: { Id: number; displayName: string }[];
}

async function send(path: string, method: string, body?: unknown): Promise<string | null> {
  try {
    const response = await fetch(buildAPIUrl(path), {
      method,
      headers: { "Content-Type": "application/json" },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
    if (response.ok) {
      return null;
    }
    const data = await response.json().catch(() => ({}));
    return typeof data?.message === "string" && data.message !== "" ? data.message : "";
  } catch {
    return "";
  }
}

function initFamilyPicker(
  select: HTMLSelectElement,
  familyId: number,
  onChange: (value: string) => void,
  next: HTMLElement,
): TomSelectInstance {
  return new window.TomSelect(select, {
    onChange,
    // The focused picker wraps a long family name onto a second line; leaving it
    // right away keeps Save from shifting under the pointer on the next click.
    onItemAdd: () => next.focus(),
    valueField: "id",
    labelField: "text",
    searchField: [],
    dropdownParent: "body",
    maxOptions: null,
    placeholder: select.dataset.placeholder,
    load: (query: string, callback: (results?: { id: string; text: string }[]) => void) => {
      if (query.length < MIN_QUERY_LENGTH && !/^\d+$/.test(query)) {
        callback();
        return;
      }
      fetch(buildAPIUrl(`families/search/${encodeURIComponent(query)}`))
        .then((res) => res.json())
        .then((data: FamilySearchResponse) => {
          callback(
            (data.Families ?? [])
              .filter((family) => family.Id !== familyId)
              .map((family) => ({ id: String(family.Id), text: `${family.displayName} (#${family.Id})` })),
          );
        })
        .catch(() => callback());
    },
  });
}

function initAddForm(familyId: number, fallbackError: string): void {
  const form = document.getElementById("add-related-family-form") as HTMLFormElement | null;
  const select = document.getElementById("related-family-select") as HTMLSelectElement | null;
  const type = document.getElementById("related-family-type") as HTMLSelectElement | null;
  const error = document.getElementById("related-family-error");
  const save = document.getElementById("save-related-family-btn") as HTMLButtonElement | null;
  if (!form || !select || !type || !error || !save) {
    return;
  }
  const picker = initFamilyPicker(
    select,
    familyId,
    (value) => {
      save.disabled = value === "";
    },
    type,
  );
  const showError = (message: string) => {
    error.textContent = message;
    error.classList.toggle("d-none", message === "");
  };

  document.getElementById("add-related-family-modal")?.addEventListener("shown.bs.modal", () => {
    const nextOfKin = document.getElementById("related-family-next-of-kin") as HTMLInputElement | null;
    if (nextOfKin) {
      nextOfKin.checked = false;
    }
    picker.focus();
  });

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    const relatedFamilyId = Number(picker.getValue());
    if (!relatedFamilyId) {
      return;
    }
    showError("");
    save.disabled = true;
    const nextOfKin =
      (document.getElementById("related-family-next-of-kin") as HTMLInputElement | null)?.checked === true;
    const failure = await send(`family/${familyId}/relationships`, "POST", {
      relatedFamilyId,
      type: type.value,
      nextOfKin,
    });
    if (failure === null) {
      window.location.reload();
      return;
    }
    save.disabled = false;
    showError(failure || fallbackError);
  });
}

function initNextOfKinButtons(card: HTMLElement, familyId: number, fallbackError: string): void {
  for (const button of card.querySelectorAll<HTMLButtonElement>(".next-of-kin-toggle")) {
    button.addEventListener("click", async () => {
      const nextOfKin = button.dataset.nextOfKin !== "1";
      button.disabled = true;
      const failure = await send(`family/${familyId}/relationships/${button.dataset.relationshipId}`, "PATCH", {
        nextOfKin,
      });
      if (failure === null) {
        window.location.reload();
        return;
      }
      button.disabled = false;
      notifyError(escapeHtml(failure || fallbackError));
    });
  }
}

function initRemoveButtons(card: HTMLElement, familyId: number, fallbackError: string): void {
  for (const button of card.querySelectorAll<HTMLButtonElement>(".remove-related-family-btn")) {
    button.addEventListener("click", () => {
      confirmAction(
        card.dataset.confirmTitle ?? "",
        button.dataset.confirmMessage ?? "",
        async () => {
          const failure = await send(`family/${familyId}/relationships/${button.dataset.relationshipId}`, "DELETE");
          if (failure === null) {
            window.location.reload();
            return;
          }
          notifyError(escapeHtml(failure || fallbackError));
        },
        { tone: "danger", confirmLabel: card.dataset.confirmLabel },
      );
    });
  }
}

export function initFamilyRelationships(): void {
  const card = document.getElementById("related-families-card");
  if (!card) {
    return;
  }
  const familyId = Number(card.dataset.familyId);
  const fallbackError = card.dataset.errorMessage ?? "";
  initAddForm(familyId, fallbackError);
  initNextOfKinButtons(card, familyId, fallbackError);
  initRemoveButtons(card, familyId, fallbackError);
}
