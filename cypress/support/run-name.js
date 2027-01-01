const LETTERS = "ABCDEFGHIJ";

/**
 * A run-unique suffix spelled in letters, one per clock digit, so a record named
 * with it never contains a number that a spec checks a page, PDF or CSV for.
 *
 * @param {number} [length] how many of the clock's last digits to spell
 * @returns {string}
 */
export const letterRun = (length = 13) =>
    String(Date.now())
        .slice(-length)
        .replace(/\d/g, (digit) => LETTERS[Number(digit)]);
