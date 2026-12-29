function wireCalendarThemeColors(panel) {
  const palettes = JSON.parse(panel.dataset.palettes);
  const themeSelect = panel.querySelector('select[name="sCalendarTheme"]');
  const colorSelect = panel.querySelector('select[name="sCalendarColor"]');
  if (!themeSelect || !colorSelect) {
    return;
  }

  const sync = (persistFallback) => {
    const allowed = palettes[themeSelect.value] || palettes.forma;
    colorSelect.disabled = allowed.length === 0;
    Array.from(colorSelect.options).forEach((option) => {
      const valid = allowed.includes(option.value);
      option.hidden = !valid;
      option.disabled = !valid;
    });
    if (allowed.length === 0) {
      colorSelect.selectedIndex = -1;
    } else if (!allowed.includes(colorSelect.value)) {
      colorSelect.value = allowed[0];
      if (persistFallback) {
        colorSelect.dispatchEvent(new Event("change", { bubbles: true }));
      }
    }
  };

  themeSelect.addEventListener("change", () => sync(true));
  sync(false);
}

// Renders every server-described settings section on the page as an auto-saving panel.
document.addEventListener("DOMContentLoaded", () => {
  document.querySelectorAll("[data-settings][data-title]").forEach((panel) => {
    const reload = panel.closest("[data-reload-on-save]") !== null;
    new window.CRM.SettingsPanel().init({
      container: `#${panel.id}`,
      title: panel.dataset.title,
      icon: panel.dataset.icon,
      settings: JSON.parse(panel.dataset.settings),
      autoSave: true,
      csrfToken: panel.dataset.csrfToken,
      columns: Number(panel.dataset.columns) || 3,
      onSave: reload ? () => setTimeout(() => window.location.reload(), 800) : null,
      onLoad: panel.id === "calendarSettings" ? wireCalendarThemeColors : null,
    });
  });
});
