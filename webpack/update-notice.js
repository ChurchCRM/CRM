document.querySelectorAll("#systemUpdateMenuItem [data-update-notice-target]").forEach((link) => {
  link.addEventListener("click", () => {
    fetch(`${window.CRM.root}/api/update-notice/click`, {
      method: "POST",
      keepalive: true,
      credentials: "same-origin",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ target: link.dataset.updateNoticeTarget }),
    }).catch(() => {});
  });
});
