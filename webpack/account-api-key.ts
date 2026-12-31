import { confirmAction } from "./common/confirm-action";

function notifyError(xhr: { responseJSON?: { message?: string } }, fallback: string): void {
  const msg = xhr?.responseJSON?.message || fallback;
  const escaped = window.CRM?.escapeHtml?.(msg) ?? msg;
  window.CRM?.notify?.(escaped, {
    type: "danger",
    delay: 5000,
  });
}

function getViewUserId(): number | undefined {
  return (window.CRM as { viewUserId?: number } | undefined)?.viewUserId;
}

document.addEventListener("DOMContentLoaded", () => {
  const apiKeyInput = document.getElementById("apiKey") as HTMLInputElement | null;
  const expiresAtInput = document.getElementById("apiKeyExpiresAt") as HTMLInputElement | null;
  const regenBtn = document.getElementById("regenApiKey") as HTMLButtonElement | null;
  const revokeBtn = document.getElementById("revokeApiKey") as HTMLButtonElement | null;
  const expiryStatusEl = document.getElementById("apiKeyExpiryStatus");
  const lastUsedEl = document.getElementById("apiKeyLastUsed");

  if (!apiKeyInput || !regenBtn) {
    return;
  }

  regenBtn.addEventListener("click", () => {
    const viewUserId = getViewUserId();
    if (!viewUserId || typeof window.CRM?.APIRequest !== "function") {
      return;
    }
    const expiresAt = expiresAtInput?.value?.trim() || null;
    window.CRM.APIRequest({
      method: "POST",
      path: `user/${viewUserId}/apikey/regen`,
      dataType: "json",
      data: JSON.stringify({ expiresAt }),
    })
      .done((data: { apiKey: string; expiresAt?: string | null }) => {
        apiKeyInput.value = data.apiKey;
        if (revokeBtn) {
          revokeBtn.disabled = false;
        }
        if (expiryStatusEl) {
          expiryStatusEl.textContent = data.expiresAt || i18next.t("Never");
        }
        if (lastUsedEl) {
          lastUsedEl.textContent = i18next.t("Never");
        }
        window.CRM?.notify?.(i18next.t("API key regenerated"), {
          type: "success",
          delay: 3000,
        });
      })
      .fail((xhr: { responseJSON?: { message?: string } }) => {
        notifyError(xhr, i18next.t("Failed to regenerate API key"));
      });
  });

  if (revokeBtn) {
    revokeBtn.addEventListener("click", () => {
      const viewUserId = getViewUserId();
      if (!viewUserId || typeof window.CRM?.APIRequest !== "function") {
        return;
      }
      confirmAction(
        i18next.t("Revoke API Key"),
        i18next.t(
          "Revoking this API key will immediately stop any integration using it. Your password will not change.",
        ),
        () => {
          window.CRM?.APIRequest?.({
            method: "POST",
            path: `user/${viewUserId}/apikey/revoke`,
            dataType: "json",
          })
            .done(() => {
              apiKeyInput.value = i18next.t("No API key");
              if (expiresAtInput) {
                expiresAtInput.value = "";
              }
              revokeBtn.disabled = true;
              if (expiryStatusEl) {
                expiryStatusEl.textContent = "—";
              }
              if (lastUsedEl) {
                lastUsedEl.textContent = i18next.t("Never");
              }
              window.CRM?.notify?.(i18next.t("API key revoked"), {
                type: "success",
                delay: 3000,
              });
            })
            .fail((xhr: { responseJSON?: { message?: string } }) => {
              notifyError(xhr, i18next.t("Failed to revoke API key"));
            });
        },
        {
          tone: "danger",
          confirmLabel: i18next.t("Revoke"),
        },
      );
    });
  }
});
