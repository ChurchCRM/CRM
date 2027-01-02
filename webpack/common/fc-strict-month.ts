/** A month grid that shows only its own month's days; week, day and list views are unaffected. */
export function strictMonthOptions(strict: boolean) {
  return { showNonCurrentDates: !strict, fixedWeekCount: !strict };
}

interface StrictableCalendar {
  setOption(name: "showNonCurrentDates" | "fixedWeekCount", value: boolean): void;
  batchRendering(callback: () => void): void;
  view: { type: string; currentStart: Date; activeStart: Date; activeEnd: Date };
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

interface PrintSourceState {
  /** Record a feed request as it starts; report its outcome through the returned callbacks. */
  sourceFetchStarted(id: string, range: CalendarFetchRange): { loaded(): void; failed(): void };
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
  const latestFetches = new Map<string, CalendarFetchRange>();
  const failedRanges = new Map<string, CalendarFetchRange[]>();
  let untrackedFailure = false;
  let schedulePreload: (() => void) | undefined;
  let refreshStatus: () => void = () => {};
  let currentPrintRange: () => CalendarFetchRange | undefined = () => undefined;
  /** The part of a fetch that the page would print; empty when start >= end. */
  const printedPart = (range: CalendarFetchRange): CalendarFetchRange => {
    const printRange = currentPrintRange() ?? range;
    return { start: Math.max(range.start, printRange.start), end: Math.min(range.end, printRange.end) };
  };
  const hasFailedSources = () =>
    untrackedFailure ||
    [...failedRanges.values()].flat().some((range) => {
      const part = printedPart(range);
      return part.start < part.end;
    });
  const sourceState: PrintSourceState = {
    sourceFetchStarted(id, range) {
      // FullCalendar accepts only the latest request's outcome for each source, regardless of its range.
      const started = { ...range };
      latestFetches.set(id, started);
      const accept = () => {
        if (latestFetches.get(id) !== started) {
          return false;
        }
        latestFetches.delete(id);
        return true;
      };
      return {
        loaded() {
          if (!accept()) {
            return;
          }
          // Retain failures for print dates that this accepted response does not cover.
          const remaining = (failedRanges.get(id) ?? []).filter((failed) => {
            const part = printedPart(failed);
            return part.start < part.end && (range.start > part.start || range.end < part.end);
          });
          if (remaining.length) {
            failedRanges.set(id, remaining);
          } else {
            failedRanges.delete(id);
          }
          refreshStatus();
        },
        failed() {
          if (!accept()) {
            return;
          }
          failedRanges.set(id, [...(failedRanges.get(id) ?? []), started]);
          refreshStatus();
        },
      };
    },
    sourceRemoved(id) {
      latestFetches.delete(id);
      failedRanges.delete(id);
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
    let preloaded: { month: number; range: CalendarFetchRange } | undefined;
    const shownRange = () => ({ start: calendar.view.activeStart.getTime(), end: calendar.view.activeEnd.getTime() });
    currentPrintRange = () =>
      calendar.view.type === "dayGridMonth" && preloaded?.month === calendar.view.currentStart.getTime()
        ? preloaded.range
        : shownRange();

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

    let pending = false;
    let preloading = false;
    const updateStatus = () => {
      status.hidden = calendar.view.type !== "dayGridMonth";
      const message =
        pending || loading || retryAfterPrint
          ? messages.loading
          : hasFailedSources()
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
            preloaded = { month: calendar.view.currentStart.getTime(), range: shownRange() };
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
      updateStatus();
      if (!printing && range !== shown) {
        shown = range;
        schedulePreload?.();
      }
    });
  };

  return { callbacks, attach, ...sourceState, hasFailedSources };
}
