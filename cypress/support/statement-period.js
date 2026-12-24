/** Today (YYYY-MM-DD) in the church's time zone. */
export const churchToday = (timeZone) => new Intl.DateTimeFormat("en-CA", { timeZone: timeZone || "UTC" }).format(new Date());

// A calendar statement year is in progress until its last day: on December 31 it reads as completed.
export const isCurrentYearInProgress = (today) => today < `${today.slice(0, 4)}-12-31`;
