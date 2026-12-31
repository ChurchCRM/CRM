/**
 * Assign or remove one person property for everyone in the cart.
 * Page buttons live on the cart view; the navbar cart menu is rebuilt by cart.js,
 * so the same actions are added back whenever that menu shows a filled cart.
 */

import { buildAPIUrl } from "./api-utils";
import { notifyError, notifySuccess, notifyWarning } from "./common/notify";

type CartPropertyMode = "assign" | "remove";

interface PersonPropertyOption {
  id: number;
  name: string;
  prompt: string;
}

let dialogOpen = false;
let submitting = false;

const escapeText = (value: string): string => window.CRM?.escapeHtml?.(value) ?? value;

const escapeAttr = (value: string): string => window.CRM?.escapeAttribute?.(value) ?? value;

const readProperties = (rows: unknown[]): PersonPropertyOption[] =>
  rows
    .map((row) => {
      if (!row || typeof row !== "object") {
        return null;
      }
      const record = row as Record<string, unknown>;
      const id = Number(record.ProId ?? record.pro_ID ?? 0);
      const name = String(record.ProName ?? record.pro_Name ?? "");
      const prompt = String(record.ProPrompt ?? record.pro_Prompt ?? "");
      if (!Number.isInteger(id) || id <= 0 || name === "") {
        return null;
      }
      return { id, name, prompt };
    })
    .filter((property): property is PersonPropertyOption => property !== null)
    .sort((left, right) => left.name.localeCompare(right.name));

const loadPersonProperties = async (): Promise<PersonPropertyOption[]> => {
  const response = await fetch(buildAPIUrl("people/properties/person"), {
    headers: { Accept: "application/json" },
  });
  if (!response.ok) {
    throw new Error(String(response.status));
  }
  const body: unknown = await response.json();
  return Array.isArray(body) ? readProperties(body) : [];
};

const readPayload = async (response: Response): Promise<Record<string, unknown>> => {
  try {
    const body: unknown = await response.json();
    if (body && typeof body === "object" && !Array.isArray(body)) {
      return body as Record<string, unknown>;
    }
  } catch {
    // A non-JSON error page still needs the fallback toast.
  }
  return {};
};

const postCartProperty = async (path: string, body: Record<string, unknown>, fallback: string): Promise<void> => {
  let response: Response;
  try {
    response = await fetch(buildAPIUrl(path), {
      method: "POST",
      headers: {
        "Content-Type": "application/json",
        Accept: "application/json",
        "X-CSRF-Token": document.getElementById("cart-dropdown-menu")?.dataset.csrfToken ?? "",
      },
      body: JSON.stringify(body),
    });
  } catch {
    notifyError(fallback);
    return;
  }

  const payload = await readPayload(response);
  const message = typeof payload.message === "string" && payload.message !== "" ? payload.message : fallback;
  if (!response.ok) {
    notifyError(message);
    return;
  }

  const updated = typeof payload.assigned === "number" ? payload.assigned : payload.removed;
  if (updated === 0) {
    notifyWarning(message);
    return;
  }
  notifySuccess(message);
};

const dialogMessage = (mode: CartPropertyMode, properties: PersonPropertyOption[]): string => {
  const options = properties
    .map(
      (property) =>
        `<option value="${property.id}" data-prompt="${escapeAttr(property.prompt)}">${escapeText(i18next.t(property.name))}</option>`,
    )
    .join("");
  const valueField =
    mode === "assign"
      ? `<div id="cart-property-value-wrap" class="mb-0 d-none">
          <label class="form-label" for="cart-property-value" id="cart-property-value-label"></label>
          <input id="cart-property-value" class="form-control" type="text" autocomplete="off">
        </div>`
      : `<p class="text-body-secondary mb-0">${escapeText(i18next.t("This removes the property from everyone in the cart."))}</p>`;

  return `<div class="mb-3">
      <label class="form-label" for="cart-property-select">${escapeText(i18next.t("Choose a property..."))}</label>
      <select id="cart-property-select" class="form-select">
        <option value="">${escapeText(i18next.t("Choose a property..."))}</option>
        ${options}
      </select>
    </div>
    ${valueField}`;
};

const bindPromptField = (): void => {
  const select = document.querySelector<HTMLSelectElement>("#cart-property-select");
  if (!select) {
    return;
  }
  select.addEventListener("change", () => {
    const wrap = document.querySelector("#cart-property-value-wrap");
    const label = document.querySelector("#cart-property-value-label");
    if (!wrap || !label) {
      return;
    }
    const prompt = select.selectedOptions[0]?.dataset.prompt?.trim() ?? "";
    if (prompt === "") {
      wrap.classList.add("d-none");
      label.textContent = "";
      return;
    }
    wrap.classList.remove("d-none");
    label.textContent = i18next.t(prompt);
  });
};

const showDialog = (mode: CartPropertyMode, properties: PersonPropertyOption[]): void => {
  if (typeof window.bootbox?.dialog !== "function") {
    dialogOpen = false;
    return;
  }
  const fallback =
    mode === "assign"
      ? i18next.t("The property could not be assigned.")
      : i18next.t("The property could not be unassigned.");
  const release = (): void => {
    if (!submitting) {
      dialogOpen = false;
    }
  };

  // Bootstrap ignores hide() while the modal is still fading in, so a confirm
  // in that window would leave the dialog open. Close once it has finished opening.
  let shown = false;
  let closeWhenShown = false;
  const hideIfRequested = (modal: Element | null): void => {
    if (!closeWhenShown || modal === null) {
      return;
    }
    window.bootstrap.Modal.getOrCreateInstance(modal).hide();
  };

  window.bootbox?.dialog({
    title: mode === "assign" ? i18next.t("Assign Property") : i18next.t("Remove Property"),
    message: dialogMessage(mode, properties),
    show: true,
    onEscape: release,
    onShown: (event) => {
      shown = true;
      hideIfRequested(event.target instanceof Element ? event.target : null);
    },
    buttons: {
      cancel: {
        label: i18next.t("Cancel"),
        className: "btn-secondary",
        callback: release,
      },
      confirm: {
        label: mode === "assign" ? i18next.t("Assign") : i18next.t("Remove"),
        className: mode === "assign" ? "btn-primary" : "btn-danger",
        callback: () => {
          const selected = document.querySelector<HTMLSelectElement>("#cart-property-select");
          const propertyId = Number(selected?.value ?? "");
          if (!Number.isInteger(propertyId) || propertyId <= 0) {
            notifyWarning(i18next.t("Choose a property..."));
            return false;
          }
          const value = document.querySelector<HTMLInputElement>("#cart-property-value")?.value ?? "";
          submitting = true;
          const path = mode === "assign" ? "cart/assign-property" : "cart/remove-property";
          const body = mode === "assign" ? { propertyId, value } : { propertyId };
          void postCartProperty(path, body, fallback).finally(() => {
            submitting = false;
            dialogOpen = false;
          });
          if (shown) {
            return;
          }
          closeWhenShown = true;
          return false;
        },
      },
    },
  });
  bindPromptField();
};

const openDialog = async (mode: CartPropertyMode): Promise<void> => {
  if (dialogOpen || !window.CRM?.permissions?.editRecords) {
    return;
  }
  dialogOpen = true;
  try {
    const properties = await loadPersonProperties();
    if (properties.length === 0) {
      notifyWarning(i18next.t("No properties defined yet"));
      dialogOpen = false;
      return;
    }
    showDialog(mode, properties);
  } catch {
    notifyError(
      mode === "assign"
        ? i18next.t("The property could not be assigned.")
        : i18next.t("The property could not be unassigned."),
    );
    dialogOpen = false;
  }
};

const onClick = (event: MouseEvent): void => {
  const target = event.target;
  if (!(target instanceof Element)) {
    return;
  }
  const assign = target.closest(".js-cart-assign-property");
  const remove = target.closest(".js-cart-remove-property");
  if (!assign && !remove) {
    return;
  }
  event.preventDefault();
  void openDialog(remove ? "remove" : "assign");
};

const injectCartPropertyActions = (): void => {
  const menu = document.querySelector("#cart-dropdown-menu");
  if (!menu || !window.CRM?.permissions?.editRecords) {
    return;
  }
  if (!menu.querySelector("#emptyCartToGroup") || menu.querySelector(".js-cart-assign-property")) {
    return;
  }
  const assignLabel = escapeText(i18next.t("Assign Property"));
  const removeLabel = escapeText(i18next.t("Remove Property"));
  menu.insertAdjacentHTML(
    "beforeend",
    `<a href="#" class="dropdown-item js-cart-assign-property"><i class="fa-solid fa-tag text-info" aria-hidden="true"></i> ${assignLabel}</a>` +
      `<a href="#" class="dropdown-item js-cart-remove-property"><i class="fa-solid fa-xmark text-danger" aria-hidden="true"></i> ${removeLabel}</a>`,
  );
};

const install = (): void => {
  const menu = document.getElementById("cart-dropdown-menu");
  if (menu) {
    new MutationObserver(() => injectCartPropertyActions()).observe(menu, { childList: true });
  }
  injectCartPropertyActions();
  document.addEventListener("click", onClick);
};

if (typeof window.CRM?.onLocalesReady === "function") {
  window.CRM.onLocalesReady(install);
}
