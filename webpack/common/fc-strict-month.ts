/** A month grid that shows only its own month's days; week, day and list views are unaffected. */
export function strictMonthOptions(strict: boolean) {
  return { showNonCurrentDates: !strict, fixedWeekCount: !strict };
}

interface StrictableCalendar {
  setOption(name: "showNonCurrentDates" | "fixedWeekCount", value: boolean): void;
}

interface StrictSettings {
  strictMonth?: boolean;
  strictPrint?: boolean;
}

/** Make the browser's own print of an on-screen calendar strict, then put the screen back. */
export function strictWhilePrinting(calendar: () => StrictableCalendar, settings: StrictSettings): void {
  if (!settings.strictPrint || settings.strictMonth) {
    return;
  }
  const apply = (strict: boolean) => {
    for (const [name, value] of Object.entries(strictMonthOptions(strict))) {
      calendar().setOption(name as "showNonCurrentDates" | "fixedWeekCount", value);
    }
  };
  window.addEventListener("beforeprint", () => apply(true));
  window.addEventListener("afterprint", () => apply(false));
}
