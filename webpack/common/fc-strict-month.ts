/** A month grid that shows only its own month's days; week, day and list views are unaffected. */
export function strictMonthOptions(strict: boolean) {
  return { showNonCurrentDates: !strict, fixedWeekCount: !strict };
}

interface StrictableCalendar {
  setOption(name: "showNonCurrentDates" | "fixedWeekCount", value: boolean): void;
  batchRendering(callback: () => void): void;
  view: { type: string };
  getDate(): Date;
  gotoDate(date: Date): void;
  on(name: "datesSet", handler: (info: { view: { type: string }; startStr: string; endStr: string }) => void): void;
  on(name: "loading", handler: (isLoading: boolean) => void): void;
}

interface StrictSettings {
  strictMonth?: boolean;
  strictPrint?: boolean;
}

/**
 * Make the browser's own print of an on-screen calendar follow the print setting, then put the screen back.
 * Call it before the calendar renders.
 */
export function followPrintSetting(calendar: StrictableCalendar, settings: StrictSettings): void {
  const screen = Boolean(settings.strictMonth);
  const print = Boolean(settings.strictPrint);
  if (screen === print) {
    return;
  }

  const apply = (strict: boolean) => {
    for (const [name, value] of Object.entries(strictMonthOptions(strict))) {
      calendar.setOption(name as "showNonCurrentDates" | "fixedWeekCount", value);
    }
  };

  let printing = false;
  window.addEventListener("beforeprint", () => {
    printing = true;
    apply(print);
  });
  window.addEventListener("afterprint", () => {
    printing = false;
    apply(screen);
  });

  if (print) {
    return;
  }

  // A browser cannot hold printing back for a request, so a strict screen fetches the print grid's
  // days ahead of time. Only a date change fetches (setOption does not), and lazy fetching keeps
  // the wider range when the grid narrows again.
  let loading = false;
  const preload = () =>
    setTimeout(() => {
      if (!printing && !loading && calendar.view.type === "dayGridMonth") {
        calendar.batchRendering(() => {
          apply(print);
          calendar.gotoDate(calendar.getDate());
          apply(screen);
        });
      }
    });

  let shown = "";
  calendar.on("datesSet", (info) => {
    const range = `${info.view.type} ${info.startStr} ${info.endStr}`;
    if (range !== shown) {
      shown = range;
      preload();
    }
  });
  // Also after every fetch: a newly added or refetched source only covers the on-screen days.
  calendar.on("loading", (isLoading) => {
    loading = isLoading;
    if (!isLoading) {
      preload();
    }
  });
}
