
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
