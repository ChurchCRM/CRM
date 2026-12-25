/**
 * Admin → Member Portal → Sign-in: the offer to email each former self-service
 * user how to sign in now (member sign-in design §12), and the list of former
 * users who can't be emailed.
 */
import { confirmAction } from "../common/confirm-action";
import { t } from "./server-table";

export interface FormerUsersOffer {
  offered: boolean;
  pending: number;
  unreachable: { id: number; name: string }[];
}

const root = (): string => window.CRM?.root ?? "";

const csrfToken = (): string => (window.CRM?.memberPortalAdmin as { csrfToken?: string } | undefined)?.csrfToken ?? "";

export function paintFormerUsersOffer(offer: FormerUsersOffer): void {
  document.getElementById("formerUsersEmailOffer")?.classList.toggle("d-none", !offer.offered);
  const count = document.getElementById("formerUsersEmailCount");
  if (count) {
    count.textContent = t("Email the {{people}} people who used to sign in", { people: offer.pending });
  }
  const names = document.getElementById("formerUsersUnreachableNames");
  if (names) {
    names.textContent = offer.unreachable.map((person) => person.name).join(", ");
  }
  document.getElementById("formerUsersUnreachable")?.classList.toggle("d-none", offer.unreachable.length === 0);
}

async function post<T>(path: string): Promise<{ ok: boolean; body: T | null }> {
  try {
    const response = await fetch(`${root()}/admin/api/member-portal/former-users-email/${path}`, {
      method: "POST",
      headers: { "content-type": "application/json", "X-CSRF-Token": csrfToken() },
      body: "{}",
    });
    return { ok: response.ok, body: (await response.json().catch(() => null)) as T | null };
  } catch {
    return { ok: false, body: null };
  }
}

async function refresh(): Promise<void> {
  const response = await fetch(`${root()}/admin/api/member-portal/former-users-email`, {
    credentials: "same-origin",
    headers: { Accept: "application/json" },
  });
  if (response.ok) {
    paintFormerUsersOffer((await response.json()) as FormerUsersOffer);
  }
}

export function wireFormerUsersEmail(): void {
  const send = document.getElementById("formerUsersEmailSend") as HTMLButtonElement | null;
  const close = document.getElementById("formerUsersEmailClose") as HTMLButtonElement | null;
  if (!send || !close) {
    return;
  }

  const sendNow = async (): Promise<void> => {
    send.disabled = true;
    close.disabled = true;
    const { ok, body } = await post<{ sent: number; failed: number; message?: string }>("send");
    send.disabled = false;
    close.disabled = false;
    if (!ok || !body) {
      window.CRM?.notify?.(body?.message || t("The emails could not be sent."), { type: "error", delay: 5000 });
      return;
    }
    const message =
      body.failed > 0
        ? t("Sent {{sent}} emails. {{failed}} could not be sent. Send again to retry them.", body)
        : t("Sent {{sent}} emails.", body);
    window.CRM?.notify?.(message, { type: body.failed > 0 ? "warning" : "success", delay: 5000 });
    await refresh();
  };

  send.addEventListener("click", () => {
    confirmAction(
      t("Email former users?"),
      t("Each former user the member rule lets in is emailed once. This cannot be undone."),
      () => void sendNow(),
      { tone: "primary", confirmLabel: t("Send"), cancelLabel: t("Cancel") },
    );
  });

  close.addEventListener("click", () => {
    confirmAction(
      t("Do not email former users?"),
      t("The offer goes away and nobody is emailed. The list of people who cannot be emailed stays."),
      () => {
        void post("close").then(refresh);
      },
      { tone: "warning", confirmLabel: t("Do not send"), cancelLabel: t("Cancel") },
    );
  });
}
