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
  // days itself. Only a date change fetches (setOption does not). It replaces a request still in
  // flight, so the screen never shows a loaded month before the print grid's events are here too.
  let pending = false;
  let preloading = false;
  const preload = () => {
    if (pending || preloading) {
      return;
    }
    pending = true;
    setTimeout(() => {
      pending = false;
      if (!printing && calendar.view.type === "dayGridMonth") {
        preloading = true;
        calendar.batchRendering(() => {
          apply(print);
          calendar.gotoDate(calendar.getDate());
          apply(screen);
        });
        preloading = false;
      }
    });
  };

  let shown = "";
  calendar.on("datesSet", (info) => {
    const range = `${info.view.type} ${info.startStr} ${info.endStr}`;
    if (range !== shown) {
      shown = range;
      preload();
    }
  });
  // A new or refetched source asks for the on-screen days only: widen it as it starts, and once
  // more when loading ends for any source added in the meantime.
  calendar.on("loading", preload);
}
