/** Row counts offered by every table. Keep in step with src/account/views/account.php. */
const PAGE_LENGTHS = [5, 10, 15, 25, 50, 100, 250];

/** The offered sizes up to `max`, plus the saved size so the dropdown is never blank. */
export function pageLengths(saved: number, max = Number.POSITIVE_INFINITY): number[] {
  const sizes = new Set(PAGE_LENGTHS.filter((size) => size <= max));
  if (Number.isInteger(saved) && saved > 0 && saved <= max) sizes.add(saved);
  return [...sizes].sort((a, b) => a - b);
}
