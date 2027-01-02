import { confirmAction } from "./common/confirm-action";

document.addEventListener("click", (event) => {
  const target = (event.target as HTMLElement | null)?.closest<HTMLElement>(".js-revoke-api-key");
  if (!target) {
    return;
  }
  event.preventDefault();

  const userId = target.dataset.user_id;
  const userName = target.dataset.user_name || "";
  if (!userId || typeof window.CRM?.APIRequest !== "function") {
    return;
  }

  const escapedName = window.CRM?.escapeHtml?.(userName) ?? userName;
  confirmAction(
    i18next.t("Revoke API Key"),
    `<p>${i18next.t("Revoke the API key for")} <b>${escapedName}</b>?</p><p>${i18next.t("Any integration using this key will stop working immediately. Their password will not change.")}</p>`,
    () => {
      window.CRM?.APIRequest?.({
        method: "POST",
        path: `user/${userId}/apikey/revoke`,
        dataType: "json",
      })
        .done(() => {
          window.CRM?.notify?.(i18next.t("API key revoked"), {
            type: "success",
            delay: 3000,
          });
          window.location.reload();
        })
        .fail((xhr: { responseJSON?: { message?: string } }) => {
          const msg = xhr?.responseJSON?.message || i18next.t("Failed to revoke API key");
          const escaped = window.CRM?.escapeHtml?.(msg) ?? msg;
          window.CRM?.notify?.(escaped, {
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
