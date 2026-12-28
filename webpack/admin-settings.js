const CALENDAR_PALETTES = {
  forma: ["blue", "green", "purple", "red"],
  breezy: ["amber", "emerald", "indigo", "rose"],
  monarch: ["blue", "green", "purple", "red", "yellow"],
  pulse: ["blue", "green", "purple", "red"],
  classic: [],
};

function wireCalendarThemeColors() {
  const themeSelect = document.querySelector('#calendarSettings select[name="sCalendarTheme"]');
  const colorSelect = document.querySelector('#calendarSettings select[name="sCalendarColor"]');
  if (!themeSelect || !colorSelect) {
    return;
  }

  const sync = (persistFallback) => {
    const allowed = CALENDAR_PALETTES[themeSelect.value] || CALENDAR_PALETTES.forma;
    colorSelect.disabled = allowed.length === 0;
    Array.from(colorSelect.options).forEach((option) => {
      const valid = allowed.includes(option.value);
      option.hidden = !valid;
      option.disabled = !valid;
    });
    if (allowed.length > 0 && !allowed.includes(colorSelect.value)) {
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
