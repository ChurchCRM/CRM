import { buildAPIUrl } from "./api-utils";
import { confirmAction } from "./common/confirm-action";

window.CRM.onLocalesReady(() => {
  const ROOT = window.CRM.root;
  const GROUP_KEY = window.CRM.pledgeEditor.groupKey;
  const PLEDGE_TYPE = window.CRM.pledgeEditor.type;
  const URL_SECTION = PLEDGE_TYPE === "Payment" ? "payment" : "pledge";
  const LINK_BACK_RAW = window.CRM.pledgeEditor.linkBack;
  const LINK_BACK_TARGET = window.CRM.pledgeEditor.linkBackTarget;
  const REQUIRE_CHECK_NO = window.CRM.pledgeEditor.requireCheckNumber;

  function getDepositPaymentDefaults(depositId) {
    if (!depositId) return null;

    try {
      const saved = window.sessionStorage.getItem("churchcrm_deposit_payment_defaults_" + depositId);
      return saved ? JSON.parse(saved) : null;
    } catch {
      return null;
    }
  }

  function setDepositPaymentDefaults(depositId, date, method) {
    try {
      window.sessionStorage.setItem(
        "churchcrm_deposit_payment_defaults_" + depositId,
        JSON.stringify({ date, method }),
      );
    } catch {
      // Storage may be unavailable even after the payment has been saved.
    }
  }

  // ---- Giver: a family (the whole household), a person (their family follows), or no one ----
  const SHOW_GIVEN_BY = window.CRM.pledgeEditor.showGivenBy;
  const familyIdEl = document.getElementById("FamilyID");
  const anonymousNoteEl = document.getElementById("anonymousGiverNote");
  let personId = null;

  function setGiver(value) {
    const [type, id] = String(value || "").split(":");
    const numericId = parseInt(id, 10) || null;
    familyIdEl.value = type === "family" && numericId ? String(numericId) : "";
    personId = type === "person" ? numericId : null;
    anonymousNoteEl?.classList.toggle("d-none", Boolean(numericId));
  }

  const familyNameEl = document.getElementById("FamilyName");
  const giverLocked = familyNameEl?.disabled === true;
  let latestQuery = "";
  if (familyNameEl && !familyNameEl.tomselect) {
    if (familyNameEl.value.startsWith("person:")) setGiver(familyNameEl.value);

    new TomSelect(familyNameEl, {
      valueField: "id",
      labelField: "text",
      searchField: [],
      optgroupField: "type",
      optgroups: [
        { value: "family", label: i18next.t("Families") },
        { value: "person", label: i18next.t("People") },
      ],
      load: function (query, callback) {
        this.clearOptions();
        latestQuery = query;
        if (query.length < 2 && !/^\d+$/.test(query)) return callback();
        fetch(`${ROOT}/api/payments/givers/search/${encodeURIComponent(query)}`)
          .then((res) => res.json())
          .then((data) => {
            if (query !== latestQuery) return callback();
            callback(
              (data.givers || []).map((giver) => ({
                id: giver.type === "family" ? `family:${giver.familyId}` : `person:${giver.personId}`,
                type: giver.type,
                text: giver.text,
              })),
            );
          })
          .catch(() => {
            callback();
          });
      },
      onChange: setGiver,
    });
    if (!GROUP_KEY && !familyNameEl.value) {
      familyNameEl.tomselect.focus();
    }
  }

  function givenBy() {
    if (giverLocked) return {};
    if (SHOW_GIVEN_BY && personId) return { FamilyID: null, PersonID: personId };
    const familyId = parseInt(familyIdEl.value, 10) || null;
    return SHOW_GIVEN_BY ? { FamilyID: familyId, PersonID: null } : { FamilyID: familyId };
  }

  const basisEl = document.getElementById("AmountBasis");
  let installmentCount = 1;
  let previewRequest = 0;
  let previewTimer;

  function showCommitment(total) {
    if (!basisEl) return;
    const installment = basisEl.value === "installment";
    const output = document.getElementById("commitmentTotal");
    const detail = document.getElementById("installmentPreview");
    output.textContent = installmentCount === null ? "—" : window.CRM.currency.format(total * installmentCount);
    if (installmentCount !== null) {
      detail.textContent = installment ? i18next.t("({{count}} installments)", { count: installmentCount }) : "";
    }
  }

  async function updateInstallments() {
    if (!basisEl) return;
    const request = ++previewRequest;
    const installment = basisEl.value === "installment";
    document.getElementById("installmentDates").hidden = !installment;
    document.getElementById("allocationAmountLabel").textContent = installment
      ? i18next.t("Amount per installment")
      : i18next.t("Commitment amount");
    installmentCount = installment ? null : 1;
    document.getElementById("installmentPreview").textContent = installment
      ? i18next.t("Enter the schedule and installment dates to preview the commitment.")
      : "";
    recalcTotal();
    if (!installment) return;
    const params = new URLSearchParams({
      schedule: document.getElementById("Schedule").value,
      first: document.getElementById("FirstInstallment").value,
      last: document.getElementById("LastInstallment").value,
      fyId: document.getElementById("FYID").value,
    });
    try {
      const res = await fetch(buildAPIUrl("payments/pledge-installments?") + params);
      const data = await res.json();
      if (request !== previewRequest) return;
      if (!res.ok) throw new Error(data.message || i18next.t("Unable to preview the commitment."));
      installmentCount = data.count;
      recalcTotal();
    } catch (error) {
      if (request === previewRequest) document.getElementById("installmentPreview").textContent = error.message;
    }
  }

  ["AmountBasis", "Schedule", "FirstInstallment", "LastInstallment", "FYID"].forEach((id) => {
    document.getElementById(id)?.addEventListener("change", () => {
      clearTimeout(previewTimer);
      previewTimer = setTimeout(updateInstallments, 100);
    });
  });

  // ---- Fund total calculation ----
  function recalcTotal() {
    let total = 0;
    document.querySelectorAll(".fund-amount").forEach((input) => {
      const v = parseFloat(input.value);
      if (!isNaN(v) && v > 0) total += v;
    });
    document.getElementById("fundTotal").textContent = total.toFixed(2);
    showCommitment(total);
  }

  document.addEventListener("input", (e) => {
    if (e.target.classList.contains("fund-amount")) recalcTotal();
  });

  // ---- Add fund row ----
  document.getElementById("addFundRow").addEventListener("click", () => {
    const tmpl = document.getElementById("fundRowTemplate");
    const clone = tmpl.content.cloneNode(true);
    document.getElementById("fundRows").appendChild(clone);
    toggleGiftInKind();
    recalcTotal();
  });

  // ---- Remove fund row ----
  document.getElementById("fundRows").addEventListener("click", (e) => {
    const btn = e.target.closest(".remove-fund-row");
    if (!btn) return;
    const rows = document.querySelectorAll(".fund-row");
    if (rows.length <= 1) {
      window.CRM.notify(window.CRM.escapeHtml(i18next.t("At least one fund allocation is required")), {
        type: "danger",
        delay: 4000,
      });
      return;
    }
    btn.closest("tr").remove();
    recalcTotal();
  });

  // ---- Payment method toggle for check # field ----
  const methodEl = document.getElementById("Method");
  const checkGroup = document.getElementById("checkNumberGroup");
  const checkEl = document.getElementById("CheckNo");
  // A gift in kind is one item of property: one fund, a required description, and the giver's estimate as the amount.
  function isGiftInKind() {
    return methodEl?.value === "NONCASH";
  }

  function toggleGiftInKind() {
    const giftInKind = isGiftInKind();
    document.getElementById("addFundRow")?.classList.toggle("d-none", giftInKind);
    document.getElementById("allocationCommentRequired")?.classList.toggle("d-none", !giftInKind);
    // A pledge has no method, and its amount label follows the installment basis instead.
    if (methodEl) {
      for (const id of ["allocationAmountLabel", "allocationCommentLabel"]) {
        const label = document.getElementById(id);
        if (label) label.textContent = giftInKind ? label.dataset.giftInKind : label.dataset.money;
      }
    }
    document.querySelectorAll(".fund-comment").forEach((input) => {
      input.required = giftInKind;
    });
    document.querySelectorAll(".fund-nondeductible").forEach((input) => {
      if (giftInKind) input.value = "0.00";
      input.disabled = giftInKind;
    });
  }

  function toggleCheckGroup() {
    if (!methodEl || !checkGroup || !checkEl) return;

    document.getElementById("transferReferenceGroup")?.classList.toggle("d-none", methodEl.value !== "TRANSFER");
    toggleGiftInKind();

    if (methodEl.value === "CHECK") {
      checkGroup.style.display = "";
      checkEl.required = REQUIRE_CHECK_NO;
    } else {
      checkGroup.style.display = "none";
      checkEl.value = "";
      checkEl.required = false;
    }
  }

  methodEl?.addEventListener("change", toggleCheckGroup);

  // ---- Date → auto-resolve FYID via FiscalYearUtils (/api/fiscalyear) ----
  const dateEl = document.getElementById("Date");
  const fyEl = document.getElementById("FYID");
  let resolvedFiscalYearDate = dateEl?.value;
  let fiscalYearLookup;

  function syncFiscalYearForDate(dateValue, restore = false) {
    const lookup = { date: dateValue, restore, originalDate: dateEl?.value };
    fiscalYearLookup = lookup;
    resolvedFiscalYearDate = null;
    lookup.promise = resolveFiscalYear(dateValue, lookup);
    return lookup.promise;
  }

  async function resolveFiscalYear(dateValue, lookup) {
    if (!dateValue || !fyEl) return false;

    try {
      const res = await fetch(ROOT + "/api/fiscalyear?date=" + encodeURIComponent(dateValue));
      if (!res.ok) return false;

      const data = await res.json();
      const expectedDate = lookup.restore ? lookup.originalDate : dateValue;
      if (data.fyId && dateEl.value === expectedDate && fiscalYearLookup === lookup) {
        if (lookup.restore) dateEl.value = dateValue;
        fyEl.value = String(data.fyId);
        resolvedFiscalYearDate = dateValue;
        updateInstallments();
        return true;
      }
    } catch {
      return false;
    } finally {
      if (lookup.restore && fiscalYearLookup === lookup && resolvedFiscalYearDate === null) {
        resolvedFiscalYearDate = lookup.originalDate;
      }
    }
    return false;
  }

  dateEl?.addEventListener("change", () => {
    void syncFiscalYearForDate(dateEl.value);
  });

  if (!GROUP_KEY && PLEDGE_TYPE === "Payment") {
    const initialDepositId = document.getElementById("DepositID")?.value;
    const savedDefaults = getDepositPaymentDefaults(initialDepositId);

    if (dateEl && savedDefaults?.date) {
      const candidateDate = dateEl.cloneNode();
      candidateDate.value = savedDefaults.date;
      if (candidateDate.value) {
        void syncFiscalYearForDate(candidateDate.value, true);
      }
    }

    if (
      methodEl &&
      savedDefaults?.method &&
      Array.from(methodEl.options).some((option) => option.value === savedDefaults.method)
    ) {
      methodEl.value = savedDefaults.method;
    }
  }

  toggleCheckGroup();

  // ---- Collect form data for API submission ----
  function collectPayload() {
    const date = document.getElementById("Date").value;
    const fyid = parseInt(fyEl ? fyEl.value : "0", 10);
    const methodEl2 = document.getElementById("Method");
    // Pledges have no Method dropdown; default to CASH so generateGroupKey never receives null iCheckNo
    const method = methodEl2 ? methodEl2.value : PLEDGE_TYPE === "Pledge" ? "CASH" : "CHECK";
    const checkEl = document.getElementById("CheckNo");
    const checkNo = checkEl ? checkEl.value : "";
    const depEl = document.getElementById("DepositID");
    const depId = depEl ? parseInt(depEl.value, 10) : 0;
    const schedEl = document.getElementById("Schedule");
    const schedule = schedEl ? schedEl.value : "Once";

    if (!date) {
      window.CRM.notify(window.CRM.escapeHtml(i18next.t("Please enter a date")), { type: "danger", delay: 4000 });
      return null;
    }
    if (REQUIRE_CHECK_NO && method === "CHECK" && (!checkNo || checkNo === "0")) {
      window.CRM.notify(window.CRM.escapeHtml(i18next.t("Please enter a check number")), {
        type: "danger",
        delay: 4000,
      });
      return null;
    }

    // Build FundSplit array
    const fundRows = document.querySelectorAll(".fund-row");
    if (method === "NONCASH" && fundRows.length > 1) {
      window.CRM.notify(window.CRM.escapeHtml(i18next.t("A gift in kind goes to one fund only.")), {
        type: "danger",
        delay: 4000,
      });
      return null;
    }
    const fundSplit = [];
    let hasAmount = false;
    let validationError = null;

    fundRows.forEach((row) => {
      const fundSelect = row.querySelector(".fund-select");
      const amountInput = row.querySelector(".fund-amount");
      const ndInput = row.querySelector(".fund-nondeductible");
      const commentInput = row.querySelector(".fund-comment");

      const fundId = fundSelect ? fundSelect.value : "";
      const amount = parseFloat(amountInput ? amountInput.value : "0") || 0;
      const nd = parseFloat(ndInput ? ndInput.value : "0") || 0;
      const comment = commentInput ? commentInput.value : "";

      if (!fundId || fundId === "") {
        validationError = i18next.t("Please select a fund for all rows");
        return;
      }
      if (amount > 999999.99) {
        validationError = i18next.t("Amount exceeds maximum allowed (999999.99)");
        return;
      }
      if (nd > amount) {
        validationError = i18next.t("Non-deductible amount can't exceed fund amount");
        return;
      }
      if (method === "NONCASH" && !comment.trim()) {
        validationError = i18next.t("Describe what was given.");
        return;
      }
      if (amount > 0) hasAmount = true;

      // A row keeps its saved id only while it still points at the fund it was saved with; 0 asks for a new row.
      const id = row.dataset.rowId && row.dataset.fundId === fundId ? Number(row.dataset.rowId) : 0;
      fundSplit.push({ Id: id, FundID: fundId, Amount: amount, NonDeductible: nd, Comment: comment });
    });

    if (validationError) {
      window.CRM.notify(window.CRM.escapeHtml(validationError), { type: "danger", delay: 4000 });
      return null;
    }
    if (!hasAmount) {
      window.CRM.notify(window.CRM.escapeHtml(i18next.t("At least one fund must have a non-zero amount.")), {
        type: "danger",
        delay: 4000,
      });
      return null;
    }

    const giver = givenBy();
    if (PLEDGE_TYPE === "Pledge" && !giverLocked && !giver.FamilyID && !giver.PersonID) {
      window.CRM.notify(window.CRM.escapeHtml(i18next.t("Choose who made this pledge.")), {
        type: "danger",
        delay: 4000,
      });
      familyNameEl?.tomselect?.focus();
      return null;
    }

    return {
      ...giver,
      Date: date,
      FYID: fyid,
      type: PLEDGE_TYPE,
      iMethod: method,
      iCheckNo: checkNo || null,
      transferReference: method === "TRANSFER" ? document.getElementById("TransferReference").value.trim() : null,
      DepositID: depId || null,
      schedule: schedule,
      amountBasis: basisEl ? basisEl.value : "total",
      firstInstallment: document.getElementById("FirstInstallment")?.value || null,
      lastInstallment: document.getElementById("LastInstallment")?.value || null,
      FundSplit: JSON.stringify(fundSplit),
      tScanString: "",
    };
  }

  // ---- Save (POST /api/payments/pledges) ----
  const actionButtons = document.querySelectorAll("#savePledgeBtn, #saveAndAddBtn, #deletePledgeBtn");
  let saving = false;

  function setSaving(value) {
    saving = value;
    actionButtons.forEach((btn) => {
      btn.disabled = value;
    });
  }

  async function savePledge(redirectAfter) {
    if (saving) return;
    setSaving(true);
    try {
      while (dateEl?.value && resolvedFiscalYearDate !== dateEl.value) {
        const dateValue = dateEl.value;
        const pending =
          fiscalYearLookup?.date === dateValue ||
          (fiscalYearLookup?.restore && fiscalYearLookup.originalDate === dateValue)
            ? fiscalYearLookup.promise
            : syncFiscalYearForDate(dateValue);
        const resolved = await pending;
        if (!resolved && dateEl.value === dateValue) {
          fiscalYearLookup = null;
          throw new Error("Fiscal year lookup failed");
        }
      }

      const payload = collectPayload();
      if (!payload) {
        setSaving(false);
        return;
      }

      const isEditMode = !!GROUP_KEY;
      const url = isEditMode ? ROOT + "/api/payments/" + encodeURIComponent(GROUP_KEY) : ROOT + "/api/payments/pledges";
      const res = await fetch(url, {
        method: isEditMode ? "PUT" : "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      });
      const data = await res.json().catch(() => ({}));

      if (!res.ok) {
        const msg = (data && (data.error || data.message)) || i18next.t("Save failed");
        window.CRM.notify(window.CRM.escapeHtml(msg), { type: "danger", delay: 4000 });
        setSaving(false);
        return;
      }

      if (!isEditMode && PLEDGE_TYPE === "Payment" && payload.DepositID) {
        // A gift in kind is a one-off: the next payment on the deposit keeps the money method.
        const lastMoney =
          payload.iMethod === "NONCASH" ? getDepositPaymentDefaults(payload.DepositID)?.method : payload.iMethod;
        setDepositPaymentDefaults(payload.DepositID, payload.Date, lastMoney);
      }

      window.CRM.notify(window.CRM.escapeHtml(i18next.t("Saved successfully")), { type: "success", delay: 4000 });

      if (redirectAfter === "new") {
        setTimeout(() => {
          const params = new URLSearchParams();
          if (PLEDGE_TYPE === "Pledge") params.set("type", "Pledge");
          const depEl = document.getElementById("DepositID");
          const currentDepId = depEl ? parseInt(depEl.value, 10) : 0;
          if (currentDepId) params.set("depositId", String(currentDepId));
          if (LINK_BACK_RAW) params.set("linkBack", LINK_BACK_RAW);
          const query = params.toString();
          window.location.href = `${ROOT}/finance/${URL_SECTION}/new${query ? `?${query}` : ""}`;
        }, 800);
      } else if (LINK_BACK_TARGET) {
        setTimeout(() => {
          window.location.href = LINK_BACK_TARGET;
        }, 800);
      } else if (data && data.groupKey) {
        setTimeout(() => {
          window.location.href = `${ROOT}/finance/${URL_SECTION}/${encodeURIComponent(data.groupKey)}`;
        }, 800);
      } else {
        setTimeout(() => {
          window.location.href = ROOT + "/finance/";
        }, 800);
      }
    } catch (err) {
      window.CRM.notify(window.CRM.escapeHtml(i18next.t("Network error, please try again")), {
        type: "danger",
        delay: 4000,
      });
      setSaving(false);
    }
  }

  document.getElementById("savePledgeBtn").addEventListener("click", () => {
    savePledge("view");
  });

  const saveAndAddBtn = document.getElementById("saveAndAddBtn");
  if (saveAndAddBtn) {
    saveAndAddBtn.addEventListener("click", () => {
      savePledge("new");
    });
  }

  // ---- Ctrl+Enter / Cmd+Enter: Save and Add Another (Save when editing) ----
  if (window.matchMedia("(hover: hover) and (pointer: fine)").matches) {
    const hint = document.getElementById("saveShortcutHint");
    if (/Mac/.test(navigator.userAgent)) {
      hint.querySelector(".shortcut-mod").textContent = "⌘";
    }
    hint.classList.remove("d-none");
  }

  document.addEventListener("keydown", (e) => {
    if (e.key !== "Enter" || !(e.ctrlKey || e.metaKey) || e.isComposing) return;
    e.preventDefault();
    if (document.querySelector(".bootbox.show")) return;
    savePledge(saveAndAddBtn ? "new" : "view");
  });

  // ---- Delete ----
  const deleteBtn = document.getElementById("deletePledgeBtn");
  if (deleteBtn && GROUP_KEY) {
    deleteBtn.addEventListener("click", () => {
      const confirmMsg =
        PLEDGE_TYPE === "Pledge"
          ? i18next.t("Are you sure you want to permanently delete this pledge record?")
          : i18next.t("Are you sure you want to permanently delete this payment record?");
      confirmAction(i18next.t("Delete"), confirmMsg, async () => {
        try {
          const res = await fetch(ROOT + "/api/payments/" + encodeURIComponent(GROUP_KEY), {
            method: "DELETE",
          });
          if (res.ok) {
            window.CRM.notify(window.CRM.escapeHtml(i18next.t("Deleted successfully")), {
              type: "success",
              delay: 4000,
            });
            setTimeout(() => {
              window.location.href = LINK_BACK_TARGET || ROOT + "/finance/";
            }, 800);
          } else {
            const data = await res.json().catch(() => ({}));
            const msg = (data && (data.error || data.message)) || i18next.t("Delete failed");
            window.CRM.notify(window.CRM.escapeHtml(msg), { type: "danger", delay: 4000 });
          }
        } catch (err) {
          window.CRM.notify(window.CRM.escapeHtml(i18next.t("Network error, please try again")), {
            type: "danger",
            delay: 4000,
          });
        }
      });
    });
  }

  // Initial total calculation
  recalcTotal();
  updateInstallments();
});
