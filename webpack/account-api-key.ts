import { confirmAction } from "./common/confirm-action";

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
    const expiresAt = expiresAtInput?.value?.trim() || null;
    window.CRM.APIRequest({
      method: "POST",
      path: `user/${window.CRM.viewUserId}/apikey/regen`,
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
        window.CRM.notify(i18next.t("API key regenerated"), {
          type: "success",
          delay: 3000,
        });
      })
      .fail((xhr: { responseJSON?: { message?: string } }) => {
        const msg = xhr?.responseJSON?.message || i18next.t("Failed to regenerate API key");
        window.CRM.notify(window.CRM.escapeHtml(msg), {
          type: "danger",
          delay: 5000,
        });
      });
  });

  if (revokeBtn) {
    revokeBtn.addEventListener("click", () => {
      confirmAction(
        i18next.t("Revoke API Key"),
        i18next.t("Revoking this API key will immediately stop any integration using it. Your password will not change."),
        () => {
          window.CRM.APIRequest({
            method: "POST",
            path: `user/${window.CRM.viewUserId}/apikey/revoke`,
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
              window.CRM.notify(i18next.t("API key revoked"), {
                type: "success",
                delay: 3000,
              });
            })
            .fail((xhr: { responseJSON?: { message?: string } }) => {
              const msg = xhr?.responseJSON?.message || i18next.t("Failed to revoke API key");
              window.CRM.notify(window.CRM.escapeHtml(msg), {
                type: "danger",
                delay: 5000,
              });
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
