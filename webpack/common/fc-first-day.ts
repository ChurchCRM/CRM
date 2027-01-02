/**
 * The church's first day of the week, as FullCalendar's `firstDay` option (0 = Sunday … 6 = Saturday).
 * Any other value means "follow the language", so the option is left out and FullCalendar's locale decides.
 */
export function firstDayOptions(firstDay?: string) {
  return /^[0-6]$/.test(firstDay ?? "") ? { firstDay: Number(firstDay) } : {};
}
