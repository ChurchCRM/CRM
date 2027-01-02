/** Member Portal: My Expenses. Sends a request with its receipts, and cancels one. */
import { initReceiptInput } from "../common/receipt-input";
import {
  clearFieldErrors,
  genericFailureMessage,
  getCsrfToken,
  type PortalApiResult,
  postPortalJSON,
  setFieldError,
  t,
} from "./portal-forms";
import { reloadWhenSignedOut } from "./portal-session";

type ExpenseResult = PortalApiResult<{ id?: number; errors?: Record<string, string> }>;

const connectionProblem = () => t("Nothing was saved. Please try again.");

function initForm(form: HTMLFormElement): void {
  const error = document.getElementById("portal-expense-error") as HTMLElement;
  const submit = form.querySelector<HTMLButtonElement>('button[type="submit"]') as HTMLButtonElement;
  const files = form.querySelector<HTMLInputElement>("#expense-receipt-files");
  const removals = form.querySelectorAll<HTMLInputElement>('input[name="removeReceipts[]"]');

  initReceiptInput((name) =>
    t("{{name}} does not fit with the other files. Leave one out, or choose a smaller file.", { name }),
  );

  // Removing a receipt makes room for another, and removing the last one asks for a new one.
  const slots = Number(files?.dataset.maxFiles);
  const syncRemovals = () => {
    if (!files || removals.length === 0) return;
    const removed = Array.from(removals).filter((box) => box.checked).length;
    files.dataset.maxFiles = String(slots + removed);
    files.required = removed === removals.length;
  };
  for (const box of removals) box.addEventListener("change", syncRemovals);
  syncRemovals();

  // A donation is not paid back, so the payment question is not asked.
  const payTo = document.getElementById("expense-pay-to-field");
  const payToInput = form.querySelector<HTMLInputElement>("#expense-pay-to");
  const donate = form.querySelectorAll<HTMLInputElement>('input[name="donate"]');
  const syncDonate = () => {
    const keep = form.querySelector<HTMLInputElement>('input[name="donate"]:checked')?.value === "1";
    if (payTo) payTo.hidden = keep;
    if (payToInput) payToInput.disabled = keep;
  };
  for (const choice of donate) choice.addEventListener("change", syncDonate);
  syncDonate();

  const clearErrors = () => {
    clearFieldErrors(form);
    error.textContent = "";
    for (const input of form.querySelectorAll("[aria-invalid]")) input.removeAttribute("aria-invalid");
  };

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    clearErrors();
    submit.disabled = true;
    try {
      const response = await fetch(form.action, {
        method: "POST",
        credentials: "same-origin",
        headers: { Accept: "application/json", "X-CSRF-Token": getCsrfToken(form) },
        body: new FormData(form),
      });
      reloadWhenSignedOut(response.status);
      const data = (await response.json().catch(() => ({}))) as ExpenseResult["data"];
      if (response.ok && data.id) {
        window.location.assign(`${form.dataset.page}${data.id}`);
        return;
      }

      const invalid: HTMLElement[] = [];
      for (const [field, message] of Object.entries(data.errors ?? {})) {
        const input = field === "receipts" ? files : form.querySelector<HTMLElement>(`[name="${CSS.escape(field)}"]`);
        if (setFieldError(form, field, message) && input) {
          input.classList.add("is-invalid");
          input.setAttribute("aria-invalid", "true");
          invalid.push(input);
        }
      }
      if (invalid.length === 0) {
        error.textContent = genericFailureMessage({ ok: false, status: response.status, data });
      }
      invalid[0]?.focus();
    } catch {
      error.textContent = connectionProblem();
    }
    submit.disabled = false;
  });
}

function initCancel(form: HTMLFormElement): void {
  const dialog = document.getElementById("portal-expense-cancel-dialog") as HTMLDialogElement;
  const error = document.getElementById("portal-expense-cancel-error") as HTMLElement;
  document.getElementById("portal-expense-cancel")?.addEventListener("click", () => dialog.showModal());
  document.getElementById("portal-expense-keep")?.addEventListener("click", () => dialog.close());

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    error.textContent = "";
    try {
      const result = await postPortalJSON(form.action, { version: Number(form.dataset.version) }, getCsrfToken(form));
      if (result.ok) {
        window.location.reload();
        return;
      }
      error.textContent = genericFailureMessage(result);
    } catch {
      error.textContent = connectionProblem();
    }
  });
}

const requestForm = document.getElementById("portal-expense-form") as HTMLFormElement | null;
if (requestForm) initForm(requestForm);

const cancelForm = document.getElementById("portal-expense-cancel-form") as HTMLFormElement | null;
if (cancelForm) initCancel(cancelForm);

function initApprovals(list: HTMLElement): void {
  const error = document.getElementById("portal-approval-error") as HTMLElement;
  const dialog = document.getElementById("portal-decision-dialog") as HTMLDialogElement | null;
  const form = document.getElementById("portal-decision-form") as HTMLFormElement | null;
  const reason = document.getElementById("portal-decision-reason") as HTMLTextAreaElement | null;
  const decisionError = document.getElementById("portal-decision-error") as HTMLElement | null;
  const title = document.getElementById("portal-decision-title") as HTMLElement | null;
  const confirm = document.getElementById("portal-decision-submit") as HTMLButtonElement | null;
  const csrf = () => getCsrfToken(form);
  let pending: { row: HTMLElement; decision: string } | null = null;

  const send = async (row: HTMLElement, decision: string, text: string) => {
    const result = await postPortalJSON(
      row.dataset.decisionUrl as string,
      { decision, version: Number(row.dataset.version), reason: text },
      csrf(),
    );
    reloadWhenSignedOut(result.status);
    return result;
  };

  list.addEventListener("click", async (event) => {
    const button = (event.target as HTMLElement).closest<HTMLButtonElement>("[data-decision]");
    const row = button?.closest<HTMLElement>("[data-expense-id]");
    if (!button || !row) return;
    const decision = button.dataset.decision as string;
    error.textContent = "";
    if (decision === "approve") {
      button.disabled = true;
      try {
        const result = await send(row, "approve", "");
        if (result.ok) {
          window.location.reload();
          return;
        }
        error.textContent = genericFailureMessage(result);
      } catch {
        error.textContent = connectionProblem();
      }
      button.disabled = false;
      return;
    }
    if (!dialog || !form || !reason || !title || !confirm || !decisionError) return;
    pending = { row, decision };
    title.textContent = decision === "return" ? t("Send this request back?") : t("Decline this request?");
    confirm.textContent = decision === "return" ? t("Send Back") : t("Decline");
    reason.value = "";
    decisionError.textContent = "";
    dialog.showModal();
  });

  document.getElementById("portal-decision-close")?.addEventListener("click", () => dialog?.close());
  form?.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (!pending || !reason || !decisionError || !confirm) return;
    decisionError.textContent = "";
    confirm.disabled = true;
    try {
      const result = await send(pending.row, pending.decision, reason.value);
      if (result.ok) {
        window.location.reload();
        return;
      }
      decisionError.textContent = genericFailureMessage(result);
    } catch {
      decisionError.textContent = connectionProblem();
    }
    confirm.disabled = false;
  });
}

const approvals = document.getElementById("portal-approvals");
if (approvals) initApprovals(approvals);
