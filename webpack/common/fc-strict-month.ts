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
  sourceFailed(id: string, range?: CalendarFetchRange): void;
  sourceLoaded(id: string, range?: CalendarFetchRange): void;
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
  const failedSources = new Map<string, (CalendarFetchRange | undefined)[]>();
  let untrackedFailure = false;
  let schedulePreload: (() => void) | undefined;
  let refreshStatus: () => void = () => {};
  // Keep each failed request range so a narrower success cannot clear a wider print-preload failure.
  const sourceState: PrintSourceState = {
    sourceFailed(id, range) {
      const failures = failedSources.get(id) ?? [];
      failures.push(range);
      failedSources.set(id, failures);
      refreshStatus();
    },
    sourceLoaded(id, range) {
      if (!range) {
        return;
      }
      const failures = failedSources.get(id);
      if (!failures) {
        return;
      }
      const remaining = failures.filter(
        (failure) => !failure || range.start > failure.start || range.end < failure.end,
      );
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
      if (!printing && range !== shown) {
        shown = range;
        schedulePreload?.();
      }
    });
  };

  return { callbacks, attach, ...sourceState, hasFailedSources: () => failedSources.size > 0 || untrackedFailure };
}
