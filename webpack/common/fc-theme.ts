import breezyTheme from "fullcalendar/themes/breezy";
import classicTheme from "fullcalendar/themes/classic";
import formaTheme from "fullcalendar/themes/forma";
import monarchTheme from "fullcalendar/themes/monarch";
import pulseTheme from "fullcalendar/themes/pulse";

// FullCalendar palettes inherit data-color-scheme, including popovers outside the grid.
const root = document.documentElement;
function syncColorScheme() {
  root.dataset.colorScheme = root.dataset.bsTheme === "dark" ? "dark" : "light";
}
syncColorScheme();
new MutationObserver(syncColorScheme).observe(root, { attributeFilter: ["data-bs-theme"] });

const FC_THEMES = {
  forma: formaTheme,
  classic: classicTheme,
  breezy: breezyTheme,
  monarch: monarchTheme,
  pulse: pulseTheme,
};

export function resolveFcTheme(name?: string | null) {
  return name && Object.prototype.hasOwnProperty.call(FC_THEMES, name)
    ? FC_THEMES[name as keyof typeof FC_THEMES]
    : formaTheme;
}

export interface CalendarViews {
  desktopDefaultView: string;
  mobileDefaultView: string;
}

export function calendarView(settings: CalendarViews) {
  const mobile = window.innerWidth < 768;
  const view = mobile ? settings.mobileDefaultView : settings.desktopDefaultView;
  return ["dayGridMonth", "timeGridWeek", "timeGridDay", "listMonth"].includes(view)
    ? view
    : mobile
      ? "listMonth"
      : "dayGridMonth";
}

export function readOnlyToolbar() {
  const views = "dayGridMonth,timeGridWeek,timeGridDay,listMonth";
  return window.innerWidth < 768
    ? { headerToolbar: { start: "prev,next", center: "title", end: "today" }, footerToolbar: { center: views } }
    : { headerToolbar: { start: "prev,next today", center: "title", end: views }, footerToolbar: false as const };
}
