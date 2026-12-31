/** ChurchCRM's configured locale (`en_US`) as a BCP 47 tag (`en-US`); US English when unset or unknown. */
export function appLocale(): string {
  const tag = window.CRM?.locale?.replace("_", "-") || "en-US";
  try {
    return Intl.DateTimeFormat.supportedLocalesOf(tag).length > 0 ? tag : "en-US";
  } catch {
    return "en-US";
  }
}
