/** A month grid that shows only its own month's days; week, day and list views are unaffected. */
export function strictMonthOptions(strict: boolean) {
  return { showNonCurrentDates: !strict, fixedWeekCount: !strict };
}

interface StrictableCalendar {
  setOption(name: "showNonCurrentDates" | "fixedWeekCount", value: boolean): void;
  batchRendering(callback: () => void): void;
  view: { type: string; currentStart?: Date; activeStart?: Date; activeEnd?: Date };
  getOption?(name: "firstDay"): number | undefined;
  getDate(): Date;
  gotoDate(date: Date): void;
  on(name: "datesSet", handler: (info: { view: { type: string }; startStr: string; endStr: string }) => void): void;
}

interface StrictSettings {
  strictMonth?: boolean;
  strictPrint?: boolean;
}

interface CalendarFetchRange {
  start: number;
  end: number;
}

const DAY_MS = 86_400_000;
const PRINT_GRID_WEEKS = 6;

interface FailedFetch {
  range?: CalendarFetchRange;
  request: number;
}

interface PrintSourceState {
  sourceFailed(id: string, range?: CalendarFetchRange, request?: number): void;
  sourceLoaded(id: string, range?: CalendarFetchRange, request?: number): void;
  sourceRemoved(id: string): void;
}

interface PrintCallbacks {
  loading(isLoading: boolean): void;
  eventSourceFailure?: () => void;
}

/** Track loading from construction, when FullCalendar can start fetching its initial sources. */
export function calendarPrintSettings(grid: HTMLElement, settings: StrictSettings, trackSourceFailures = false) {
  const screen = Boolean(settings.strictMonth);
  const print = Boolean(settings.strictPrint);
  const preloadPrintGrid = screen && !print;
  let loading = false;
  const failedSources = new Map<string, FailedFetch[]>();
  let untrackedFailure = false;
  let schedulePreload: (() => void) | undefined;
  let refreshStatus: () => void = () => {};
  let currentPrintRange: () => CalendarFetchRange | undefined = () => undefined;
  const covers = (outer: CalendarFetchRange, inner: CalendarFetchRange) =>
    outer.start <= inner.start && outer.end >= inner.end;
  // A failure matters only while it overlaps what the page would print; the rest is history.
  const dropIrrelevantFailures = () => {
    const printRange = currentPrintRange();
    if (!printRange) {
      return;
    }
    for (const [id, failures] of failedSources) {
      const relevant = failures.filter(
        ({ range }) => !range || (range.start < printRange.end && range.end > printRange.start),
      );
      if (relevant.length === 0) {
        failedSources.delete(id);
      } else {
        failedSources.set(id, relevant);
      }
    }
  };
  // Keep each failed request range so a narrower success cannot clear a wider print-preload failure.
  const sourceState: PrintSourceState = {
    sourceFailed(id, range, request = 0) {
      const failures = failedSources.get(id) ?? [];
      failures.push({ range, request });
      failedSources.set(id, failures);
      dropIrrelevantFailures();
      refreshStatus();
    },
    sourceLoaded(id, range, request = 0) {
      if (!range) {
        return;
      }
      const failures = failedSources.get(id);
      if (!failures) {
        return;
      }
      const printRange = currentPrintRange();
      // Only the part of a failed request that the page would print has to load again.
      const remaining = failures.filter(({ range: failure, request: failed }) => {
        const needed = printRange
          ? {
              start: Math.max(failure?.start ?? printRange.start, printRange.start),
              end: Math.min(failure?.end ?? printRange.end, printRange.end),
            }
          : failure;
        // FullCalendar reports superseded requests too; an older success proves nothing about a newer failure.
        return request < failed || (Boolean(needed) && !covers(range, needed as CalendarFetchRange));
      });
      if (remaining.length === 0) {
        failedSources.delete(id);
      } else {
        failedSources.set(id, remaining);
      }
      refreshStatus();
    },
    sourceRemoved(id) {
      failedSources.delete(id);
      refreshStatus();
    },
  };

  const callbacks: PrintCallbacks = {
    loading(isLoading) {
      loading = isLoading;
      if (isLoading && !trackSourceFailures) {
        // Portal and external calendars have no per-source handlers, so retain their existing retry behavior.
        untrackedFailure = false;
      }
      schedulePreload?.();
    },
    ...(preloadPrintGrid && {
      eventSourceFailure() {
        if (loading) {
          if (!trackSourceFailures) {
            untrackedFailure = true;
            refreshStatus();
          }
        }
      },
    }),
  };

  const attach = (calendar: StrictableCalendar) => {
    if (screen === print) {
      return;
    }

    const apply = (strict: boolean) => {
      const { showNonCurrentDates, fixedWeekCount } = strictMonthOptions(strict);
      calendar.setOption("showNonCurrentDates", showNonCurrentDates);
      calendar.setOption("fixedWeekCount", fixedWeekCount);
    };

    let printing = false;
    let retryAfterPrint = false;
    window.addEventListener("beforeprint", () => {
      printing = true;
      apply(print);
    });
    window.addEventListener("afterprint", () => {
      apply(screen);
      printing = false;
      if (retryAfterPrint) {
        retryAfterPrint = false;
        schedulePreload?.();
      }
    });

    if (!preloadPrintGrid) {
      return;
    }

    const status = document.createElement("p");
    status.className = "small px-2 mb-2 d-print-none";
    status.dataset.calendarPrintStatus = "";
    status.setAttribute("role", "status");
    status.hidden = true;
    grid.before(status);

    const messages = {
      loading: i18next.t("Preparing the calendar for printing…"),
      ready: i18next.t("Calendar ready to print."),
      failed: i18next.t("Some events could not be loaded. Reload the page before printing."),
    };

    currentPrintRange = () => {
      const { view } = calendar;
      if (view.type !== "dayGridMonth") {
        return view.activeStart && view.activeEnd
          ? { start: view.activeStart.getTime(), end: view.activeEnd.getTime() }
          : undefined;
      }
      const monthStart = view.currentStart;
      if (!monthStart) {
        return undefined;
      }
      // The print grid is six full weeks, so it starts on the first-day-of-week on or before the 1st.
      const utc = monthStart.getUTCHours() === 0 && monthStart.getUTCMinutes() === 0;
      const weekday = utc ? monthStart.getUTCDay() : monthStart.getDay();
      const lead = (weekday - (calendar.getOption?.("firstDay") ?? 0) + 7) % 7;
      const start = monthStart.getTime() - lead * DAY_MS;
      return { start, end: start + PRINT_GRID_WEEKS * 7 * DAY_MS };
    };

    let pending = false;
    let preloading = false;
    const updateStatus = () => {
      status.hidden = calendar.view.type !== "dayGridMonth";
      const message =
        pending || loading || retryAfterPrint
          ? messages.loading
          : failedSources.size > 0 || untrackedFailure
            ? messages.failed
            : messages.ready;
      if (status.textContent !== message) {
        status.textContent = message;
      }
    };
    refreshStatus = updateStatus;

    schedulePreload = () => {
      if (pending || preloading) {
        return;
      }
      pending = true;
      updateStatus();
      setTimeout(() => {
        pending = false;
        if (printing) {
          retryAfterPrint = true;
          return;
        }
        if (calendar.view.type === "dayGridMonth") {
          // Changing the date fetches the wider range. Keep it out of the on-screen render.
          preloading = true;
          calendar.batchRendering(() => {
            apply(print);
            calendar.gotoDate(calendar.getDate());
            apply(screen);
          });
          preloading = false;
        }
        updateStatus();
      });
    };

    let shown = "";
    calendar.on("datesSet", (info) => {
      const range = `${info.view.type} ${info.startStr} ${info.endStr}`;
      dropIrrelevantFailures();
      updateStatus();
      if (!printing && range !== shown) {
        shown = range;
        schedulePreload?.();
      }
    });
  };

  return { callbacks, attach, ...sourceState, hasFailedSources: () => failedSources.size > 0 || untrackedFailure };
}
