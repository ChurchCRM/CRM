import { escapeAttribute, escapeHtml } from "../utils/escape-html";

/**
 * Build the canonical Tabler row-action dropdown (U1/#9820).
 *
 * The single place the scaffold is written: the wrapper, the
 * `btn-ghost-secondary` trigger (including `data-bs-display="static"`, which is
 * load-bearing — without it the menu is clipped inside a scrolling table
 * container, see #9373), the `fa-ellipsis-vertical` icon and the
 * `dropdown-menu dropdown-menu-end` container.
 *
 * It is also the single place menu content is escaped: everything landing in an
 * attribute (`href`, classes, every `data-*` value) goes through
 * `escapeAttribute()` and every label through `escapeHtml()`. Callers pass raw
 * strings and must not pre-escape. Falsy items are skipped, so a caller can write
 * `condition && item` inline.
 */
export function buildActionMenu(
  items: Array<CRMActionMenuItem | null | false | undefined>,
  opts?: CRMActionMenuOptions,
): string {
  const options = opts ?? {};

  // ` data-foo="a" data-bar="b"` — the one place data-* values are escaped.
  // GHSA-hm7v-jrhm-fmfx: escapeAttribute (encodes quotes) for data-* context.
  const dataAttributes = (data?: Record<string, string | number | null | undefined>): string =>
    data
      ? Object.keys(data)
          .map((key) => ` data-${key}="${escapeAttribute(String(data[key] ?? ""))}"`)
          .join("")
      : "";

  const classAttribute = (item: CRMActionMenuItem): string => {
    const extra = `${item.danger ? "text-danger " : ""}${item.className || ""}`.trim();

    return `class="dropdown-item${extra ? ` ${escapeAttribute(extra)}` : ""}"`;
  };

  const disabledAttributes = (item: CRMActionMenuItem): string =>
    item.disabledReason ? ` aria-disabled="true" title="${escapeAttribute(item.disabledReason)}"` : "";

  const itemBody = (item: CRMActionMenuItem): string => {
    const icon = item.icon ? `<i class="${escapeAttribute(item.icon)} me-2"></i>` : "";
    const label = escapeHtml(item.label || "");

    return icon + (item.labelClass ? `<span class="${escapeAttribute(item.labelClass)}">${label}</span>` : label);
  };

  const renderItem = (item: CRMActionMenuItem | null | false | undefined): string => {
    if (!item) {
      return "";
    }
    if (item.type === "divider") {
      return '<div class="dropdown-divider"></div>';
    }
    if (item.type === "link") {
      return `<a ${classAttribute(item)} href="${escapeAttribute(item.href || "")}"${dataAttributes(item.data)}${disabledAttributes(item)}>${itemBody(item)}</a>`;
    }
    // classBeforeType keeps the cart button's historical attribute order.
    const leading = item.classBeforeType
      ? `${classAttribute(item)} type="button"`
      : `type="button" ${classAttribute(item)}`;

    return `<button ${leading}${dataAttributes(item.data)}${disabledAttributes(item)}>${itemBody(item)}</button>`;
  };

  return (
    `<div class="${escapeAttribute(options.wrapperClass || "dropdown")}">` +
    '<button class="btn btn-sm btn-ghost-secondary" type="button" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false">' +
    '<i class="fa-solid fa-ellipsis-vertical"></i>' +
    "</button>" +
    `<div class="${escapeAttribute(options.menuClass || "dropdown-menu dropdown-menu-end")}">` +
    items.map(renderItem).join("") +
    "</div></div>"
  );
}

/**
 * Fill in missing escaping and action-menu helpers for shared volunteer components (#9868).
 */

export function ensureCrmHelpers(): void {
  window.CRM = window.CRM || {};
  const crm = window.CRM;

  if (typeof crm.escapeHtml !== "function") {
    crm.escapeHtml = escapeHtml;
  }
  if (typeof crm.escapeAttribute !== "function") {
    crm.escapeAttribute = escapeAttribute;
  }
  if (typeof crm.buildActionMenu !== "function") {
    crm.buildActionMenu = buildActionMenu;
  }
}

/** Run `register` once, as soon as locales are loaded. */
function whenLocalesReady(register: () => void): void {
  if (window.CRM?.localesLoaded) {
    register();
  } else {
    window.addEventListener("CRM.localesReady", register, { once: true });
  }
}

const crm = (): CRMNamespace => window.CRM ?? {};

const canEditRecords = (): boolean => Boolean(crm().permissions?.editRecords);

// cart.js's delegated `.AddToCart` / `.RemoveFromCart` handlers and its
// `updateButtonState()` depend on this exact class / data / `.cart-label` shape.
const cartItem = (id: number, cartType: "person" | "family", inCart: boolean): CRMActionMenuItem => ({
  type: "button",
  classBeforeType: true,
  className: inCart ? "RemoveFromCart text-danger" : "AddToCart",
  icon: inCart ? "fa-solid fa-box-open" : "fa-solid fa-cart-shopping",
  label: inCart ? i18next.t("Remove from Cart") : i18next.t("Add to Cart"),
  labelClass: "cart-label",
  data: {
    "cart-id": id,
    "cart-type": cartType,
    "label-add": i18next.t("Add to Cart"),
    "label-remove": i18next.t("Remove from Cart"),
  },
});

const approveItems = (
  entityType: "person" | "family",
  id: number,
  needsReview?: boolean,
): Array<CRMActionMenuItem | false | undefined> => [
  needsReview &&
    canEditRecords() && {
      type: "button",
      className: "approve-review",
      icon: "fa-solid fa-check",
      label: i18next.t("Approve"),
      data: { "entity-type": entityType, "entity-id": id },
    },
  needsReview && canEditRecords() && { type: "divider" },
];

/**
 * Standard person menu: View → Edit → [View Family] → Cart → [extra items] → [Delete].
 */
export function renderPersonActionMenu(
  personId: number,
  personName: string,
  options: CRMPersonActionMenuOptions = {},
): string {
  const root = crm().root;

  return buildActionMenu([
    ...approveItems("person", personId, options.needsReview),
    { type: "link", href: `${root}/people/view/${personId}`, icon: "fa-solid fa-eye", label: i18next.t("View") },
    canEditRecords() && {
      type: "link",
      href: `${root}/people/person/${personId}/edit`,
      icon: "fa-solid fa-pencil",
      label: i18next.t("Edit"),
    },
    options.familyId
      ? {
          type: "link",
          href: `${root}/people/family/${options.familyId}`,
          icon: "fa-solid fa-users",
          label: i18next.t("View Family"),
        }
      : false,
    { type: "divider" },
    cartItem(personId, "person", options.inCart || false),
    ...(options.extraItems?.length ? [{ type: "divider" } as CRMActionMenuItem, ...options.extraItems] : []),
    !options.omitDelete && { type: "divider" },
    !options.omitDelete && {
      type: "button",
      danger: true,
      className: "delete-person",
      icon: "fa-solid fa-trash",
      label: i18next.t("Delete"),
      data: { person_id: personId, person_name: personName || "" },
      disabledReason: crm().personDeleteBlocked?.[personId],
    },
  ]);
}

/** Standard family menu: View → Edit → Cart → Delete. */
export function renderFamilyActionMenu(
  familyId: number,
  familyName?: string,
  options: CRMFamilyActionMenuOptions = {},
): string {
  const root = crm().root;

  return buildActionMenu([
    ...approveItems("family", familyId, options.needsReview),
    { type: "link", href: `${root}/people/family/${familyId}`, icon: "fa-solid fa-eye", label: i18next.t("View") },
    canEditRecords() && {
      type: "link",
      href: `${root}/people/family/${familyId}/edit`,
      icon: "fa-solid fa-pencil",
      label: i18next.t("Edit"),
    },
    { type: "divider" },
    cartItem(familyId, "family", options.inCart || false),
    { type: "divider" },
    {
      type: "button",
      danger: true,
      className: "delete-family",
      icon: "fa-solid fa-trash",
      label: i18next.t("Delete"),
      data: { family_id: familyId, family_name: familyName || "" },
    },
  ]);
}

/** Standard event menu: View → Edit → Check-in → Activate/Deactivate → Delete. */
export function renderEventActionMenu(
  eventId: number,
  eventTitle: string,
  options: CRMEventActionMenuOptions = {},
): string {
  const root = crm().root;

  return buildActionMenu([
    { type: "link", href: `${root}/event/view/${eventId}`, icon: "fa-solid fa-eye", label: i18next.t("View") },
    { type: "link", href: `${root}/event/editor/${eventId}`, icon: "fa-solid fa-pencil", label: i18next.t("Edit") },
    {
      type: "link",
      href: `${root}/event/checkin/${eventId}`,
      icon: "fa-solid fa-clipboard-check",
      label: i18next.t("Check-in"),
    },
    { type: "divider" },
    options.inactive
      ? {
          type: "button",
          className: "activate-event",
          icon: "fa-solid fa-circle-check",
          label: i18next.t("Activate"),
          data: { event_id: eventId },
        }
      : {
          type: "button",
          className: "deactivate-event",
          icon: "fa-solid fa-circle-xmark",
          label: i18next.t("Deactivate"),
          data: { event_id: eventId },
        },
    { type: "divider" },
    {
      type: "button",
      danger: true,
      className: "delete-event",
      icon: "fa-solid fa-trash",
      label: i18next.t("Delete"),
      data: { event_id: eventId, event_title: eventTitle || "" },
    },
  ]);
}

const deleteDialogLabels = () => ({
  confirmLabel: `<i class="fa-solid fa-trash"></i>${i18next.t("Delete")}`,
  cancelLabel: `<i class="fa-solid fa-xmark"></i>${i18next.t("Cancel")}`,
});

function registerActionMenuHandlers(): void {
  // Values read from data-* attributes are browser-decoded, so each is
  // re-escaped before it is embedded in dialog HTML.
  const clicked = (selector: string, handler: (btn: HTMLElement) => void): void => {
    document.addEventListener("click", (e) => {
      const btn = (e.target as Element | null)?.closest<HTMLElement>(selector);
      if (!btn) {
        return;
      }
      e.preventDefault();
      e.stopPropagation();
      handler(btn);
    });
  };

  clicked(".delete-event", (btn) => {
    const eventId = btn.dataset.event_id;
    const eventTitle = escapeHtml(btn.dataset.event_title || "");
    crm().confirmAction?.(
      i18next.t("Delete this event?"),
      `${i18next.t("Deleting an event will also delete all attendance counts. This cannot be undone.")} <b>${eventTitle}</b>`,
      () => {
        crm()
          .APIRequest?.({ method: "DELETE", path: `events/${eventId}` })
          .done(() => {
            location.reload();
          });
      },
      deleteDialogLabels(),
    );
  });

  const setEventStatus = (eventId: string | undefined, active: boolean): void => {
    crm()
      .APIRequest?.({
        method: "POST",
        path: `events/${eventId}/status`,
        data: JSON.stringify({ active }),
      })
      .done(() => {
        location.reload();
      });
  };
  clicked(".activate-event", (btn) => setEventStatus(btn.dataset.event_id, true));
  clicked(".deactivate-event", (btn) => setEventStatus(btn.dataset.event_id, false));

  clicked(".delete-person", (btn) => {
    if (btn.getAttribute("aria-disabled") === "true") {
      crm().alertAction?.("", escapeHtml(btn.getAttribute("title") || ""));
      return;
    }
    const personId = btn.dataset.person_id;
    const personName = escapeHtml(btn.dataset.person_name || "");
    crm().confirmAction?.(
      i18next.t("Delete this person?"),
      `${i18next.t("Do you want to delete this person?  This cannot be undone.")} <b>${personName}</b>`,
      () => {
        crm()
          .APIRequest?.({ method: "DELETE", path: `person/${personId}` })
          .done(() => {
            window.location.href = `${crm().root}/people/list`;
          });
      },
      deleteDialogLabels(),
    );
  });

  clicked(".delete-family", (btn) => {
    const familyId = btn.dataset.family_id;
    const familyName = escapeHtml(btn.dataset.family_name || "");
    crm().confirmAction?.(
      i18next.t("Delete this family?"),
      `<p class='fw-bold'>${familyName}</p>${i18next.t("This will permanently delete the family record and its notes. This cannot be undone.")}<br><br><label class='form-check'><input type='checkbox' class='form-check-input' id='deleteFamilyMembersToo'> ${i18next.t("Also delete family members")}</label>`,
      () => {
        const deleteMembers =
          (document.getElementById("deleteFamilyMembersToo") as HTMLInputElement | null)?.checked === true;
        const path = `family/${familyId}${deleteMembers ? "?deleteMembers=true" : ""}`;
        crm()
          .APIRequest?.({ method: "DELETE", path })
          .done(() => {
            window.location.href = `${crm().root}/people/family`;
          });
      },
      deleteDialogLabels(),
    );
  });
}

/**
 * Install the row-menu renderers on `window.CRM` and register the delegated
 * click handlers for the buttons they emit. Called once by the skin bundle.
 */
export function installActionMenus(): void {
  window.CRM = window.CRM || {};
  const target = window.CRM;
  target.buildActionMenu = buildActionMenu;
  target.renderPersonActionMenu = renderPersonActionMenu;
  target.renderFamilyActionMenu = renderFamilyActionMenu;
  target.renderEventActionMenu = renderEventActionMenu;
  whenLocalesReady(registerActionMenuHandlers);
}
