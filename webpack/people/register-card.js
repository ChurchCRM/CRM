import { buildAPIUrl } from "../api-utils";
import { confirmAction } from "../common/confirm-action";
import { notifyError, notifySuccess } from "../common/notify";
import { attachToModal } from "../common/person-select";

/**
 * Church Register card on the person view: the person's baptism, marriage,
 * funeral and other register entries, with add, edit and remove in a dialog.
 */

const KIND_ICONS = {
  general: "fa-book-bible",
  marriage: "fa-ring",
  funeral: "fa-dove",
};

const NOTICE_TONES = {
  success: "alert-success",
  info: "alert-info",
  warning: "alert-warning",
};

function esc(text) {
  return window.CRM.escapeHtml(String(text ?? ""));
}

function initCard(card) {
  const basePath = `person/${card.dataset.personId}/register`;
  const personId = Number(card.dataset.personId);
  const list = card.querySelector("#register-list");
  const notices = card.querySelector("#register-notices");
  const modalEl = document.getElementById("register-entry-modal");
  const form = document.getElementById("register-entry-form");
  const typeSelect = form.elements.typeId;
  const partnerRow = document.getElementById("register-entry-partner-row");
  let state = { entries: [], types: [] };
  let editing = null;
  let createToken = "";
  let loadCount = 0;
  const addButton = card.querySelector("#register-add");

  async function request(path, method = "GET", body = undefined) {
    const headers = { "Content-Type": "application/json" };
    if (method !== "GET") {
      headers["X-CSRF-Token"] = card.dataset.csrfToken ?? "";
    }
    const response = await fetch(buildAPIUrl(path), {
      method,
      headers,
      body: body === undefined ? undefined : JSON.stringify(body),
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
      throw new Error(data.message || i18next.t("Could not save the register entry"));
    }
    return data;
  }

  function personLink(id, name) {
    if (!id) {
      return esc(name);
    }
    return `<a href="${esc(`${window.CRM.root}/people/view/${id}`)}">${esc(name)}</a>`;
  }

  function detailLine(entry) {
    const parts = [];
    if (entry.kind === "marriage") {
      const otherId = entry.asPartner ? entry.personId : entry.partnerId;
      const otherName = entry.asPartner ? entry.personName : entry.partnerName;
      parts.push(`${esc(i18next.t("With"))} ${personLink(otherId, otherName)}`);
    }
    if (entry.officiantName) {
      parts.push(`${esc(i18next.t("Officiant"))}: ${personLink(entry.officiantId, entry.officiantName)}`);
    }
    if (entry.place) {
      parts.push(esc(entry.place));
    }
    if (entry.reference) {
      parts.push(esc(entry.reference));
    }
    return parts.join(" &middot; ");
  }

  function rowHtml(entry) {
    const icon = KIND_ICONS[entry.kind] || KIND_ICONS.general;
    const witnesses = entry.witnesses
      ? `<small class="text-body-secondary d-block">${esc(i18next.t("Witnesses or sponsors"))}: ${esc(entry.witnesses)}</small>`
      : "";
    const remarks = entry.remarks ? `<small class="text-body-secondary d-block">${esc(entry.remarks)}</small>` : "";
    const edit = esc(i18next.t("Edit"));
    const remove = esc(i18next.t("Remove"));
    return `
      <div class="list-group-item px-0 d-flex align-items-start gap-2" data-entry-id="${entry.id}">
        <i class="fa-solid ${icon} text-body-secondary mt-1"></i>
        <div class="me-auto">
          <strong>${esc(entry.typeName)}</strong>
          <span class="text-body-secondary ms-1">${esc(entry.dateLabel)}</span>
          <div class="small">${detailLine(entry)}</div>
          ${witnesses}
          ${remarks}
        </div>
        <div class="text-nowrap d-print-none${card.dataset.canEdit === "1" ? "" : " d-none"}">
          <button type="button" class="btn btn-sm btn-ghost-secondary register-entry-edit" data-id="${entry.id}" title="${edit}" aria-label="${edit}"><i class="fa-solid fa-pen"></i></button>
          <button type="button" class="btn btn-sm btn-ghost-danger register-entry-remove" data-id="${entry.id}" title="${remove}" aria-label="${remove}"><i class="fa-solid fa-trash"></i></button>
        </div>
      </div>`;
  }

  function render() {
    list.innerHTML =
      state.entries.length === 0
        ? `<p class="text-body-secondary small mb-0">${esc(i18next.t("No register entries. Record baptisms, marriages, funerals and other milestones here."))}</p>`
        : `<div class="list-group list-group-flush">${state.entries.map(rowHtml).join("")}</div>`;
  }

  function showNotices(items) {
    notices.innerHTML = (items || [])
      .map(
        (notice) =>
          `<div class="alert ${NOTICE_TONES[notice.type] || "alert-info"} alert-dismissible" role="status">${esc(notice.message)}<a class="btn-close" data-bs-dismiss="alert" aria-label="${esc(i18next.t("Close"))}"></a></div>`,
      )
      .join("");
  }

  function selectedKind() {
    // state.types holds active types only; an entry may keep a type that has since been deactivated.
    if (editing && String(editing.typeId) === typeSelect.value) {
      return editing.kind;
    }
    return state.types.find((t) => String(t.id) === typeSelect.value)?.kind ?? "general";
  }

  // From the partner's record the partner link is this person, so only the subject's side edits it.
  function syncKind() {
    partnerRow.classList.toggle("d-none", selectedKind() !== "marriage" || Boolean(editing?.asPartner));
  }

  function prefill(instance, id, name) {
    instance.clear(true);
    if (id) {
      instance.addOption({ objid: String(id), text: name });
      instance.setValue(String(id), true);
    }
  }

  const partnerPicker = attachToModal(modalEl, "#register-entry-partner", {
    onInit: (instance) => prefill(instance, editing?.partnerId, editing?.partnerName),
  });
  const officiantPicker = attachToModal(modalEl, "#register-entry-officiant", {
    onInit: (instance) => prefill(instance, editing?.officiantId, editing?.officiantName),
  });

  function openForm(entry = null) {
    editing = entry;
    // One per opened dialog, so a resend is recognised. randomUUID() needs HTTPS; this does not.
    createToken = Array.from(window.crypto.getRandomValues(new Uint8Array(16)), (b) =>
      b.toString(16).padStart(2, "0"),
    ).join("");
    form.reset();
    form.elements.entryId.value = entry ? entry.id : "";
    const options = state.types.map((t) => `<option value="${t.id}">${esc(t.name)}</option>`);
    if (entry && !state.types.some((t) => t.id === entry.typeId)) {
      options.push(`<option value="${entry.typeId}">${esc(entry.typeName)}</option>`);
    }
    typeSelect.innerHTML = options.join("");
    if (entry) {
      typeSelect.value = String(entry.typeId);
      form.elements.date.value = entry.date;
      form.elements.partnerName.value = entry.partnerId ? "" : entry.partnerName;
      form.elements.officiantName.value = entry.officiantId ? "" : entry.officiantName;
      form.elements.witnesses.value = entry.witnesses;
      form.elements.place.value = entry.place;
      form.elements.volume.value = entry.volume;
      form.elements.page.value = entry.page;
      form.elements.entryNumber.value = entry.entryNumber;
      form.elements.remarks.value = entry.remarks;
    }
    typeSelect.disabled = Boolean(entry?.asPartner);
    syncKind();
    window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
  }

  function formBody() {
    const value = (name) => form.elements[name].value.trim();
    const pickerValue = (picker) => {
      const v = picker.getInstance()?.getValue();
      return v ? Number(v) : null;
    };
    const body = {
      typeId: Number(typeSelect.value),
      date: value("date"),
      officiantId: pickerValue(officiantPicker),
      officiantName: value("officiantName"),
      witnesses: value("witnesses"),
      place: value("place"),
      volume: value("volume"),
      page: value("page"),
      entryNumber: value("entryNumber"),
      remarks: value("remarks"),
    };
    if (selectedKind() === "marriage") {
      body.partnerId = editing?.asPartner ? personId : pickerValue(partnerPicker);
      body.partnerName = editing?.asPartner ? "" : value("partnerName");
    }
    return body;
  }

  // Only the latest load may draw: responses can arrive out of order.
  async function load() {
    const count = ++loadCount;
    try {
      const data = await request(basePath);
      if (count !== loadCount) {
        return;
      }
      state = data;
      render();
      if (addButton) {
        addButton.disabled = false;
      }
    } catch (e) {
      if (count !== loadCount) {
        return;
      }
      list.innerHTML = `<p class="text-danger small mb-0">${esc(e.message)}</p>`;
    }
  }

  if (addButton) {
    // The dialog needs the types from the first load.
    addButton.disabled = true;
    addButton.addEventListener("click", () => openForm());
  }
  typeSelect.addEventListener("change", syncKind);

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    const entryId = form.elements.entryId.value;
    const opened = createToken;
    try {
      const { notices: saveNotices } =
        entryId === ""
          ? await request(basePath, "POST", { ...formBody(), createToken })
          : await request(`${basePath}/${entryId}`, "PUT", formBody());
      // A slow save must not close a dialog opened since, and lose what was typed there.
      if (opened === createToken) {
        window.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
      }
      showNotices(saveNotices);
      notifySuccess(i18next.t("Register entry saved"));
    } catch (e) {
      notifyError(esc(e.message));
    } finally {
      load();
    }
  });

  list.addEventListener("click", (event) => {
    const edit = event.target.closest(".register-entry-edit");
    const remove = event.target.closest(".register-entry-remove");
    const find = (button) => state.entries.find((entry) => String(entry.id) === button.dataset.id);
    if (edit) {
      openForm(find(edit));
    }
    if (remove) {
      const entry = find(remove);
      confirmAction(
        i18next.t("Remove register entry"),
        esc(
          i18next.t(
            "Remove the {{type}} entry of {{date}}? The family wedding date and date of death are not changed.",
            {
              type: entry.typeName,
              date: entry.dateLabel,
              interpolation: { escapeValue: false },
            },
          ),
        ),
        async () => {
          try {
            await request(`${basePath}/${entry.id}`, "DELETE");
            showNotices([]);
            notifySuccess(i18next.t("Register entry removed"));
          } catch (e) {
            notifyError(esc(e.message));
          } finally {
            load();
          }
        },
        { tone: "danger", confirmLabel: i18next.t("Remove") },
      );
    }
  });

  load();
}

window.CRM.onLocalesReady(() => {
  const card = document.getElementById("register-card");
  if (card) {
    initCard(card);
  }
});
