const MAX_INTERNATIONAL_DIGITS = 15;

/** Digits beyond the mask are kept in one trailing group. */
export function formatPhone(raw: string, mask: string): string {
  const trimmed = raw.trim();
  const digits = trimmed.replace(/\D/g, "");
  const maskHasPlus = mask.startsWith("+");

  if (trimmed.startsWith("+") && !maskHasPlus) {
    return `+${digits.slice(0, MAX_INTERNATIONAL_DIGITS)}`;
  }
  if (digits === "") {
    return maskHasPlus && trimmed.startsWith("+") ? "+" : "";
  }

  let out = "";
  let used = 0;
  let pendingLiterals = "";
  for (const ch of mask) {
    if (used >= digits.length) {
      break;
    }
    if (ch === "9") {
      out += pendingLiterals + digits[used];
      pendingLiterals = "";
      used += 1;
    } else {
      pendingLiterals += ch;
    }
  }
  if (used < digits.length) {
    out += (pendingLiterals || " ") + digits.slice(used);
  }
  return out;
}

/** Remove separators left dangling after the last digit. */
export function trimDanglingSeparators(value: string): string {
  return value.replace(/[\s()\-.xX]+$/, "").replace(/^\+$/, "");
}

/** Position in `formatted` just after its n-th digit. */
export function caretAfterDigits(formatted: string, digitCount: number): number {
  if (digitCount <= 0) {
    return formatted.startsWith("+") ? 1 : 0;
  }
  let seen = 0;
  for (let i = 0; i < formatted.length; i++) {
    if (/\d/.test(formatted[i])) {
      seen += 1;
      if (seen === digitCount) {
        return i + 1;
      }
    }
  }
  return formatted.length;
}
