/**
 * Shared JS module for ChurchCRM skin bundles.
 *
 * This module is imported by skin-main.js (LTR entry point) only.
 * It contains all shared JavaScript and delegates all shared CSS to
 * skin-core-css.js so the RTL entry (skin-rtl.js) can import only
 * the CSS without duplicating the JavaScript bundle.
 *
 * When adding a new shared JS dependency, add it here.
 * When adding a new shared CSS dependency, add it to skin-core-css.js.
 */

// jQuery, moment, Inputmask, date pickers, DataTables, bootbox, i18next, JustValidate.
import "./vendor-globals";
import "./locale-loader";
import "../src/skin/js/Footer.js";

// Import ApexCharts - Tabler-recommended charting library (replacing Chart.js)
import ApexCharts from "apexcharts";

window.ApexCharts = ApexCharts;

// Import Tabler JS (Bootstrap 5 + Popper bundled) — replaces AdminLTE JS
// Must come after jQuery so legacy jQuery plugins can still work
import * as tabler from "@tabler/core";

window.bootstrap = tabler.bootstrap;

// Import all shared CSS (icons, DataTables, TomSelect, DatePicker, etc.)
import "./skin-core-css";

import { initializeQuillEditor } from "./quill-editor.js";

// window.CRM.notify() toasts
import "../src/skin/js/notifier.js";

// Import cart management module
import "../src/skin/js/cart.js";

// Import avatar loader (for person and family photos with client-side initials/gravatar)
import "./avatar-loader";

// Import photo utilities (lightbox and delete functions for Person/Family views)
import { deletePhoto, showPhotoLightbox } from "./photo-utils";

// Import form utilities (phone mask toggles, etc.)
import "../src/skin/js/form-utils.js";

import { notifyAPIError } from "./api-utils";
import { adminApiRequest, apiRequestV1 } from "./common/api-request";
import { alertAction, confirmAction, promptAction } from "./common/confirm-action";
import { copyText } from "./common/copy-to-clipboard";
import { installActionMenus } from "./common/crm-helpers";
import { showNoInvitationNotice } from "./common/no-invitation-notice";
// Shared AJAX person-search TomSelect (#9819)
import { initAllPersonSelects, initPersonSelect } from "./common/person-select";
import { installPageConfig } from "./crm-bootstrap";
import {
  addGroup,
  addPersonToGroup,
  createGroup,
  getGroupRoles,
  getGroups,
  removePersonFromGroup,
} from "./groups/group-api";
import { escapeAttribute, escapeHtml } from "./utils/escape-html";

// Row/dropdown menus escape overflow-clipping containers
import "./common/dropdown-overflow";
import "./common/landing-page";
import "./common/row-pager";

// Import issue reporter (GitHub issue modal)
import "../src/skin/js/IssueReporter.js";

// Last-resort copy feedback: a dialog with the text pre-selected, so the
// user can copy with the keyboard when every clipboard mechanism failed.
const showManualCopy = (text) => {
  alertAction(
    "",
    `<p>${i18next.t("Press Ctrl+C to copy")}</p><textarea class="form-control" rows="2" readonly>${escapeHtml(text)}</textarea>`,
    {
      onShown: (modal) => {
        const field = modal.querySelector("textarea");
        field.focus();
        field.select();
      },
    },
  );
};

/**
 * window.CRM.copyToClipboard(text, successMsg): success toast, manual-copy
 * dialog when every mechanism failed. Transport lives in the shared helper
 * (./common/copy-to-clipboard); this is the admin-shell entry point plain
 * scripts call (debug page, CommunicationUtils).
 */
const copyToClipboard = (text, successMsg) => {
  const msg = successMsg || i18next.t("Copied to clipboard");
  return copyText(text).then((copied) => {
    if (copied) {
      window.CRM.notify(msg, { type: "success", delay: 3000 });
    } else {
      showManualCopy(text);
    }
  });
};

// Make Quill initialization function available globally
if (typeof window !== "undefined") {
  // Create a queue for editors that are initialized before the function is available
  window._quillInitQueue = window._quillInitQueue || [];

  window.initializeQuillEditor = initializeQuillEditor;

  // Make photo utilities available globally
  window.CRM = window.CRM || {};
  installPageConfig();
  window.CRM.escapeHtml = escapeHtml;
  window.CRM.escapeAttribute = escapeAttribute;
  window.CRM.confirmAction = confirmAction;
  window.CRM.alertAction = alertAction;
  window.CRM.promptAction = promptAction;
  installActionMenus();
  window.CRM.groups = {
    get: getGroups,
    getRoles: getGroupRoles,
    addPerson: addPersonToGroup,
    removePerson: removePersonFromGroup,
    create: createGroup,
    addGroup,
  };

  window.CRM.showNoInvitationNotice = showNoInvitationNotice;
  window.CRM.notifyAPIError = notifyAPIError;
  window.CRM.APIRequest = apiRequestV1;
  window.CRM.AdminAPIRequest = adminApiRequest;
  window.CRM.showPhotoLightbox = showPhotoLightbox;
  window.CRM.deletePhoto = deletePhoto;

  window.CRM.initPersonSelect = initPersonSelect;
  window.CRM.initAllPersonSelects = initAllPersonSelects;
  window.CRM.copyToClipboard = copyToClipboard;

  // Process any queued editors
  if (window._quillInitQueue && window._quillInitQueue.length > 0) {
    window._quillInitQueue.forEach(({ selector, options, callback }) => {
      try {
        const editor = window.initializeQuillEditor(selector, options);
        if (callback) callback(editor);
      } catch (e) {
        console.error("Error initializing queued Quill editor:", e);
      }
    });
    window._quillInitQueue = [];
  }
}

// Tom Select — expose globally and provide jQuery bridge
import TomSelect from "tom-select";

if (typeof window !== "undefined") {
  window.TomSelect = TomSelect;

  /**
   * jQuery bridge for TomSelect — drop-in replacement for $.fn.select2()
   * Supports the most common Select2 option patterns used in this codebase.
   *
   * Usage:  $('#mySelect').tomselect({ placeholder: '...', allowClear: true });
   *         $('#mySelect').tomselect('destroy');
   *
   * The bridge stores TomSelect instances on the DOM element as `element.tomselect`.
   */
  if (window.$?.fn) {
    window.$.fn.tomselect = function (optionsOrCommand) {
      // Handle string commands: 'destroy', 'val', etc.
      if (typeof optionsOrCommand === "string") {
        return this.each(function () {
          const ts = this.tomselect;
          if (!ts) return;
          if (optionsOrCommand === "destroy") {
            ts.destroy();
          } else if (optionsOrCommand === "clear") {
            ts.clear(true);
          }
        });
      }

      const opts = optionsOrCommand || {};

      return this.each(function () {
        // Skip if already initialized
        if (this.tomselect) return;

        const tsOpts = {};

        // Placeholder
        if (opts.placeholder) {
          tsOpts.placeholder = opts.placeholder;
        } else if (this.dataset?.placeholder) {
          tsOpts.placeholder = this.dataset.placeholder;
        }

        // Allow clearing
        if (opts.allowClear) {
          tsOpts.allowEmptyOption = true;
        }

        // Multiple selection — auto-detect from <select multiple>
        if (this.multiple) {
          tsOpts.plugins = tsOpts.plugins || [];
          tsOpts.plugins.push("remove_button");
        }

        // Tags mode (e.g. disallowed passwords)
        if (opts.tags) {
          tsOpts.create = true;
          tsOpts.persist = false;
          if (opts.tokenSeparators) {
            tsOpts.delimiter = opts.tokenSeparators[0] || ",";
            tsOpts.createOnBlur = true;
            tsOpts.plugins = tsOpts.plugins || [];
            tsOpts.plugins.push("remove_button");
          }
        }

        // Pre-loaded data array (for selects populated via JS data)
        if (opts.data && Array.isArray(opts.data)) {
          tsOpts.options = opts.data.map((item) => {
            if (typeof item === "string") {
              return { value: item, text: item };
            }
            return { value: String(item.id), text: item.text };
          });
          tsOpts.items = opts.data.map((item) => (typeof item === "string" ? item : String(item.id)));
          tsOpts.valueField = "value";
          tsOpts.labelField = "text";
          tsOpts.searchField = "text";
        }

        // Dropdown parent (for modals like bootbox)
        if (opts.dropdownParent) {
          tsOpts.dropdownParent =
            opts.dropdownParent instanceof window.$ ? opts.dropdownParent[0] : opts.dropdownParent;
        }

        // Merge any extra TomSelect-native options
        if (opts.tsOptions) {
          Object.assign(tsOpts, opts.tsOptions);
        }

        new TomSelect(this, tsOpts);
      });
    };
  }
}
