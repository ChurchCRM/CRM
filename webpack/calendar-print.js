// temporal-polyfill must come first: it sets globalThis.Temporal, which FC reads at module load.
import "temporal-polyfill/global";
import { Calendar } from "fullcalendar/all";
import formaTheme from "fullcalendar/themes/forma";
import "fullcalendar/skeleton.css";
import "fullcalendar/themes/forma/theme.css";
import "fullcalendar/themes/forma/palettes/blue.css";
import "./calendar-print.css";
import { firstDayOptions } from "./common/fc-first-day";
import { applyFcLocale } from "./common/fc-locale";
import { strictMonthOptions } from "./common/fc-strict-month";

async function getJSON(path) {
  const response = await fetch(`${window.CRM.root}/api/${path}`, {
    credentials: "same-origin",
    headers: { accept: "application/json" },
  });
  if (!response.ok) {
    throw new Error(`${path}: ${response.status}`);
  }
  return response.json();
}

async function allCalendarIds() {
  const [user, system] = await Promise.all([getJSON("calendars"), getJSON("systemcalendars")]);
  return [
    ...user.Calendars.map((calendar) => `user-${calendar.Id}`),
    ...system.Calendars.map((calendar) => `system-${calendar.Id}`),
  ];
}

/** An event pinned to two church calendars arrives once per calendar and prints once. */
async function fetchEvents(calendarIds, info) {
  const query = new URLSearchParams({ start: info.startStr.slice(0, 19), end: info.endStr.slice(0, 19) });
  const feeds = await Promise.all(
    calendarIds.map(async (sourceId) => {
      const [type, id] = sourceId.split("-");
      const base = type === "user" ? "calendars" : "systemcalendars";
      const events = await getJSON(`${base}/${id}/fullcalendar?${query}`);
      // FullCalendar links any event that has a url key, whatever its value.
      return events.map(({ url, ...event }) => [
        type === "user" ? `user-${event.id}` : `${sourceId}-${event.id}`,
        { ...event, editable: false },
      ]);
    }),
  );
  return Array.from(new Map(feeds.flat()).values());
}

function eventContent(info) {
  const text = document.createElement("div");
  text.className = "calendar-print-event";
  text.textContent = info.timeText ? `${info.timeText} ${info.event.title}` : info.event.title;
  return { domNodes: [text] };
}

function initPrintView() {
  const args = window.CRM.calendarPrintArgs;
  const sheet = document.getElementById("calendarPrintSheet");
  const printButton = document.getElementById("calendarPrintButton");
  const error = document.getElementById("calendarPrintError");
  const showError = () => error.classList.remove("d-none");
  printButton.addEventListener("click", () => window.print());

  const calendarIds = args.calendars ? Promise.resolve(args.calendars) : allCalendarIds();

  const calendar = new Calendar(document.getElementById("calendarPrintGrid"), {
    plugins: [formaTheme],
    ...strictMonthOptions(args.strict),
    ...firstDayOptions(args.firstDay),
    initialView: args.view === "list" ? "listMonth" : "dayGridMonth",
    initialDate: `${args.month}-01`,
    // A printed sheet has no "today": keep the marker off every month.
    now: "1900-01-01",
    timeZone: args.timeZone,
    locale: window.CRM.lang || "en",
    headerToolbar: false,
    height: "auto",
    // Wider than the default so a whole month fits one landscape sheet.
    aspectRatio: 1.8,
    eventDisplay: "block",
    eventClass: "calendar-print-chip",
    dayMaxEvents: false,
    eventContent,
    datesSet: (info) => {
      document.getElementById("calendarPrintTitle").textContent = info.view.title;
    },
    events: (info, success, failure) => {
      calendarIds
        .then((ids) => fetchEvents(ids, info))
        .then((events) => {
          success(events);
          sheet.dataset.loaded = "true";
          printButton.disabled = false;
        })
        .catch((reason) => {
          showError();
          failure(reason);
        });
    },
  });

  applyFcLocale(calendar).then(() => calendar.render());
}

document.addEventListener("DOMContentLoaded", () => window.CRM.onLocalesReady(initPrintView));
