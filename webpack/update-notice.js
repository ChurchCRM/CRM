const updateMenu = document.getElementById("systemUpdateMenuItem");

updateMenu?.querySelectorAll("[data-update-notice-target]").forEach((link) => {
  link.addEventListener("click", () => {
    fetch(`${window.CRM.root}/api/update-notice/click`, {
      method: "POST",
      keepalive: true,
      credentials: "same-origin",
      headers: { "Content-Type": "application/json", "X-CSRF-Token": updateMenu.dataset.csrfToken },
      body: JSON.stringify({
        target: link.dataset.updateNoticeTarget,
        version: updateMenu.dataset.updateNoticeVersion,
      }),
    }).catch(() => {});
  });
});
