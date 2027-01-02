<?php

namespace ChurchCRM\Utils;

use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\SystemConfig;

/**
 * Utility class for timezone-aware date/time operations.
 *
 * All methods use the configured sTimeZone system setting to ensure
 * consistent date calculations across the application.
 */
class DateTimeUtils
{
    /**
     * Get the configured timezone for the church.
     *
     * @return \DateTimeZone The timezone configured in sTimeZone system setting
     */
    public static function getConfiguredTimezone(): \DateTimeZone
    {
        return new \DateTimeZone(SystemConfig::getValue('sTimeZone'));
    }

    /**
     * Get the current date and time ("now") in the configured timezone.
     *
     * Use this instead of `new \DateTime()` to ensure the current moment is
     * calculated correctly for the church's timezone, not the server's
     * default timezone.
     *
     * Note: This returns a timestamp with the current time. For midnight at
     * the start of today, use getStartOfToday().
     *
     * @return \DateTime Current date/time in the configured timezone
     */
    public static function getToday(): \DateTime
    {
        return new \DateTime('now', self::getConfiguredTimezone());
    }

    /**
     * Get a DateTime representing the start of today (midnight) in the
     * configured timezone.
     *
     * This is useful for date-only comparisons where the time of day should
     * be normalized to 00:00:00.
     *
     * @return \DateTime Today's date at midnight in the configured timezone
     */
    public static function getStartOfToday(): \DateTime
    {
        return new \DateTime('today', self::getConfiguredTimezone());
    }

    /**
     * Create a DateTime object for a specific date in the configured timezone.
     *
     * @param string $dateString A date string (e.g., "2026-02-07", "next monday")
     *
     * @return \DateTime The DateTime object in the configured timezone
     */
    public static function createDateTime(string $dateString): \DateTime
    {
        return new \DateTime($dateString, self::getConfiguredTimezone());
    }

    /**
     * Get the current year in the configured timezone.
     *
     * @return int The current year (e.g., 2026)
     */
    public static function getCurrentYear(): int
    {
        return (int) self::getToday()->format('Y');
    }

    /**
     * Get the current month in the configured timezone.
     *
     * @return int The current month (1-12)
     */
    public static function getCurrentMonth(): int
    {
        return (int) self::getToday()->format('m');
    }

    /**
     * Get the current day of month in the configured timezone.
     *
     * @return int The current day (1-31)
     */
    public static function getCurrentDay(): int
    {
        return (int) self::getToday()->format('d');
    }

    /**
     * Get the current date formatted as Y-m-d in the configured timezone.
     *
     * Use this instead of `date('Y-m-d')` to ensure the correct date
     * for the church's configured timezone.
     *
     * @return string Today's date in Y-m-d format
     */
    public static function getTodayDate(): string
    {
        return self::getToday()->format('Y-m-d');
    }

    /**
     * Get the current datetime formatted as Y-m-d H:i:s in the configured timezone.
     *
     * Use this instead of `date('Y-m-d H:i:s')` for timestamps that should
     * reflect the church's local time.
     *
     * @return string Current datetime in Y-m-d H:i:s format
     */
    public static function getNowDateTime(): string
    {
        return self::getToday()->format('Y-m-d H:i:s');
    }

    /**
     * Format a date using strtotime relative to the configured timezone.
     *
     * Use this instead of `date('Y-m-d', strtotime($modifier))` to ensure
     * timezone-aware date calculations.
     *
     * @param string $modifier A strtotime modifier (e.g., "+1 week", "last monday")
     * @param string $format   The output format (default: Y-m-d)
     *
     * @return string The formatted date string
     */
    public static function getRelativeDate(string $modifier, string $format = 'Y-m-d'): string
    {
        $date = self::getToday();
        $date->modify($modifier);

        return $date->format($format);
    }

    /**
     * Format a date relative to a base date in the configured timezone.
     *
     * Use this for calculations like "next occurrence of this event".
     *
     * @param string $baseDate The base date string (Y-m-d format)
     * @param string $modifier A strtotime modifier (e.g., "+1 week")
     * @param string $format   The output format (default: Y-m-d)
     *
     * @return string The formatted date string
     */
    public static function getDateRelativeTo(string $baseDate, string $modifier, string $format = 'Y-m-d'): string
    {
        $date = self::createDateTime($baseDate);
        $date->modify($modifier);

        return $date->format($format);
    }

    /**
     * Create a date from year, month, day components in the configured timezone.
     *
     * Use this instead of `mktime()` to ensure timezone-aware date construction.
     *
     * @param int    $year   The year
     * @param int    $month  The month (1-12)
     * @param int    $day    The day of month (1-31)
     * @param string $format The output format (default: Y-m-d)
     *
     * @return string The formatted date string
     */
    public static function formatDateFromComponents(int $year, int $month, int $day, string $format = 'Y-m-d'): string
    {
        $date = self::createDateTime(sprintf('%04d-%02d-%02d', $year, $month, $day));

        return $date->format($format);
    }

    /**
     * Return the number of days in a given month/year.
     *
     * Use this instead of `cal_days_in_month()` — the PHP calendar extension
     * is not enabled in all environments (notably the Docker image).
     *
     * @param int $month The month (1-12)
     * @param int $year  The year (e.g., 2026)
     *
     * @return int Number of days in the month (28-31)
     */
    public static function getDaysInMonth(int $month, int $year): int
    {
        return (int) date('t', mktime(0, 0, 0, $month, 1, $year));
    }

    /**
     * The same day $months months away, or the last day of that month when it is shorter.
     * PHP's "-1 month" from March 31 overflows into March 3.
     */
    public static function addMonthsClamped(\DateTimeImmutable $date, int $months): \DateTimeImmutable
    {
        $target = $date->modify('first day of this month')->modify(sprintf('%+d months', $months));

        return $target->setDate(
            (int) $target->format('Y'),
            (int) $target->format('n'),
            min((int) $date->format('j'), (int) $target->format('t'))
        );
    }

    /**
     * Returns the system datetime format converted to Moment.js syntax,
     * JSON-encoded and ready for embedding in a JavaScript literal.
     *
     * Example output: "MM/DD/YYYY h:mm a"
     */
    public static function getDateTimeFormatForJs(): string
    {
        static $phpToMoment = [
            'd' => 'DD',   'D' => 'ddd',  'j' => 'D',    'l' => 'dddd',
            'N' => 'E',    'S' => 'o',    'w' => 'e',    'z' => 'DDD',
            'W' => 'W',    'F' => 'MMMM', 'm' => 'MM',   'M' => 'MMM',
            'n' => 'M',    't' => '',     'L' => '',     'o' => 'YYYY',
            'Y' => 'YYYY', 'y' => 'YY',   'a' => 'a',    'A' => 'A',
            'B' => '',     'g' => 'h',    'G' => 'H',    'h' => 'hh',
            'H' => 'HH',   'i' => 'mm',   's' => 'ss',   'u' => 'SSS',
            'I' => '',     'O' => '',     'P' => '',     'T' => '',
            'Z' => '',     'c' => '',     'r' => '',     'U' => 'X',
        ];

        return json_encode(strtr(SystemConfig::getValue('sDateTimeFormat'), $phpToMoment));
    }

    /** True when a date format names a day, a month and a year (escaped characters are literals), so a typed date maps to one calendar day. */
    public static function isCompleteDateFormat(string $format): bool
    {
        $format = preg_replace('/\\\\./', '', $format);

        return preg_match('/[dj]/', $format) && preg_match('/[mnMF]/', $format) && preg_match('/[Yy]/', $format);
    }

    /** The configured picker format, or Y-m-d when the setting cannot represent a full date. */
    public static function datePickerFormat(): string
    {
        $format = (string) SystemConfig::getValue('sDatePickerFormat');

        return self::isCompleteDateFormat($format) ? $format : 'Y-m-d';
    }

    /**
     * Converts a date string to the system-configured date picker format.
     * Migrated from change_date_for_place_holder() in Functions.php.
     */
    public static function formatForDatePicker(?string $string = null): string
    {
        $string ??= '';
        $timestamp = strtotime($string);

        if ($timestamp !== false) {
            return date(self::datePickerFormat(), $timestamp);
        }

        return '';
    }

    /** Validates an ISO Y-m-d value, as sent by type="date" inputs and the API: the same date for a real calendar date in or after $minYear, otherwise ''. Reads no setting. */
    public static function parseIsoDate(mixed $value, int $minYear = 1900): string
    {
        $date = is_scalar($value) ? (string) $value : '';
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[1] < $minYear) {
            return '';
        }

        return $date;
    }

    /** The system date-picker format in the notation of the JS datepicker widget and input placeholders (Y-m-d becomes yyyy-mm-dd). */
    public static function datePickerJsFormat(): string
    {
        return strtr(self::datePickerFormat(), [
            'd' => 'dd', 'j' => 'd', 'm' => 'mm', 'n' => 'm', 'Y' => 'yyyy', 'y' => 'yy', 'M' => 'M', 'F' => 'MM', 'D' => 'D', 'l' => 'DD',
        ]);
    }

    /**
     * Reads a date typed in the system date-picker format into Y-m-d, or null when it does not
     * match or the year is not four digits. An overflow date (02/30/2014) is always rejected.
     * Strict also rejects unpadded input (3/4/2014) by requiring the date to format back to exactly what was typed.
     */
    public static function parseDatePicker(string $input, bool $strict = false): ?string
    {
        $input = trim($input);
        $format = self::datePickerFormat();
        $date = \DateTime::createFromFormat('!' . $format, $input, self::getConfiguredTimezone());
        if ($date === false || (\DateTime::getLastErrors() ?: ['warning_count' => 0])['warning_count'] > 0 || (int) $date->format('Y') < 1000 || ($strict && $date->format($format) !== $input)) {
            return null;
        }

        return $date->format('Y-m-d');
    }

    /**
     * Reads a date typed by a user (system date-picker format first, then anything strtotime
     * understands) into Y-m-d. Returns '' for empty or unparseable input.
     */
    public static function normalizeDate(?string $input): string
    {
        $input = trim((string) $input);
        if ($input === '') {
            return '';
        }

        $picked = self::parseDatePicker($input);
        if ($picked !== null) {
            return $picked;
        }

        $timestamp = str_contains($input, '/') || preg_match('/^\d{4}-\d{1,2}$/', $input) ? false : strtotime($input);
        if ($timestamp === false) {
            return '';
        }

        $date = date('Y-m-d', $timestamp);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $input) && $date !== $input ? '' : $date;
    }

    /** date() with the M and F month names translated into the active language. */
    public static function formatWithMonthNames(\DateTimeInterface $date, string $format): string
    {
        $translated = preg_replace_callback('/\\\\.|[FM]/s', static function (array $match) use ($date): string {
            if ($match[0][0] === '\\') {
                return $match[0];
            }

            return preg_replace('/./u', '\\\\$0', gettext($date->format($match[0])));
        }, $format);

        return $date->format($translated);
    }

    /** The clock part of sDateTimeFormat: 24 hour (H:i) when it uses H or G, otherwise 12 hour (g:i A). */
    public static function displayTimeFormat(): string
    {
        $dateTimeFormat = preg_replace('/\\\\./s', '', (string) SystemConfig::getValue('sDateTimeFormat'));

        return $dateTimeFormat !== null && preg_match('/[HG]/', $dateTimeFormat) === 1 ? 'H:i' : 'g:i A';
    }

    /** A date for display in the configured sDateFormatLong pattern (church timezone values stay as given). */
    public static function formatDisplayDate(?\DateTimeInterface $date): string
    {
        return $date === null ? '' : self::formatWithMonthNames($date, (string) SystemConfig::getValue('sDateFormatLong'));
    }

    /** A time of day for display in the configured clock style. */
    public static function formatDisplayTime(?\DateTimeInterface $date): string
    {
        return $date === null ? '' : $date->format(self::displayTimeFormat());
    }

    /** Day of month for recurrence pickers and labels: ordinal in English ("1st"), plain number elsewhere ("1"). */
    public static function formatDayOfMonth(int $day, ?string $shortLocale = null): string
    {
        $lang = $shortLocale ?? Bootstrapper::getCurrentLocale()->getShortLocale();
        if (strtolower($lang) === 'en') {
            return date('jS', mktime(0, 0, 0, 1, $day, 2000));
        }

        return (string) $day;
    }

    /** Formats a month/day date using the church's configured sDateFormatNoYear with translated month names. */
    public static function formatMonthDay(\DateTimeInterface|string|null $date): string
    {
        if (in_array($date, [null, '', '0000-00-00'], true)) {
            return '';
        }

        try {
            $dateObj = $date instanceof \DateTimeInterface ? $date : new \DateTime($date);
        } catch (\Exception) {
            return '';
        }

        $format = (string) SystemConfig::getValue('sDateFormatNoYear');

        return self::formatWithMonthNames($dateObj, $format !== '' ? $format : 'm/d');
    }

    /**
     * Formats a MySQL DateTime or DateTime object for display using the system date format.
     * Migrated from FormatDate() in Functions.php.
     */
    public static function formatDate($dDate, bool $bWithTime = false): string
    {
        if (in_array($dDate, ['', '0000-00-00 00:00:00', '0000-00-00', null], true)) {
            return '';
        }

        try {
            if ($dDate instanceof \DateTime || $dDate instanceof \DateTimeInterface) {
                $dateObj = $dDate;
            } else {
                $dateObj = new \DateTime($dDate);
            }
        } catch (\Exception) {
            return '';
        }

        $dateFormat = SystemConfig::getValue("sDateFormatLong");
        $dateFormat = str_replace("d", "d", $dateFormat);
        $dateFormat = str_replace("m", "F", $dateFormat);
        $dateFormat = str_replace("Y", "Y", $dateFormat);
        $dateFormat = str_replace("/", " ", $dateFormat);
        $dateFormat = str_replace("-", " ", $dateFormat);
        $dateFormat = str_replace(".", " ", $dateFormat);
        $monthName = preg_replace('/./u', '\\\\$0', gettext($dateObj->format('F')));
        $dateFormat = str_replace("F", $monthName, $dateFormat);

        if ($bWithTime) {
            return $dateObj->format($dateFormat . ' ' . self::displayTimeFormat());
        }

        return $dateObj->format($dateFormat);
    }

    /**
     * Assembles and validates year/month/day components into YYYY-MM-DD format.
     * Helper for parseAndValidate(). Migrated from assembleYearMonthDay() in Functions.php.
     */
    private static function assembleYearMonthDay(string $sYear, string $sMonth, string $sDay, $pasfut = 'future')
    {
        if (strlen($sYear) === 2) {
            $thisYear = date('Y');
            $twoDigit = mb_substr($thisYear, 2, 2);
            if ($sYear == $twoDigit) {
                $sYear = mb_substr($thisYear, 0, 4);
            } elseif ($pasfut == 'future') {
                if ($sYear > $twoDigit) {
                    $sYear = mb_substr($thisYear, 0, 2) . $sYear;
                } else {
                    $sNextCentury = $thisYear + 100;
                    $sYear = mb_substr($sNextCentury, 0, 2) . $sYear;
                }
            } else {
                if ($sYear < $twoDigit) {
                    $sYear = mb_substr($thisYear, 0, 2) . $sYear;
                } else {
                    $sLastCentury = $thisYear - 100;
                    $sYear = mb_substr($sLastCentury, 0, 2) . $sYear;
                }
            }
        }
        if (strlen($sYear) !== 4) {
            return false;
        }

        if (strlen($sMonth) === 1) {
            $sMonth = '0' . $sMonth;
        }
        if (strlen($sMonth) !== 2) {
            return false;
        }

        if (strlen($sDay) === 1) {
            $sDay = '0' . $sDay;
        }
        if (strlen($sDay) !== 2) {
            return false;
        }

        $sScanString = $sYear . '-' . $sMonth . '-' . $sDay;
        [$iYear, $iMonth, $iDay] = sscanf($sScanString, '%04d-%02d-%02d');

        if (checkdate($iMonth, $iDay, $iYear)) {
            return $sScanString;
        }
        return false;
    }

    /**
     * parsePartialDate() for a SQL DATE column: Y-m-d when the input names a full date,
     * null for a missing year, month or day.
     */
    public static function parseFullDate(string $raw): ?string
    {
        $parsed = self::parsePartialDate($raw);
        if ($parsed === null || $parsed['year'] === null || $parsed['month'] === 0 || $parsed['day'] === 0) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $parsed['year'], $parsed['month'], $parsed['day']);
    }

    /** Puts two leading numbers in (month, day) order according to the system date-picker format. */
    private static function orderMonthDay(int $first, int $second): array
    {
        $format = (string) SystemConfig::getValue('sDatePickerFormat');
        $dayFirst = preg_match('/[dj]/', $format, $d, PREG_OFFSET_CAPTURE) && preg_match('/[mn]/', $format, $mo, PREG_OFFSET_CAPTURE) && $d[0][1] < $mo[0][1];

        return $dayFirst ? [$second, $first] : [$first, $second];
    }

    /**
     * Parse a partial date in the formats CSV imports commonly produce:
     * YYYY-MM-DD, YYYY-M-D, M/D/YYYY, M-D-YYYY, M/D/YY, M-D-YY, M/D, M-D
     * (day first instead of month first when the system date-picker format puts the day first),
     * or a bare 4-digit year (YYYY).
     * Year may be omitted (bare "7/4") or zero ("0000-07-04") — in which case
     * the returned `year` is null.
     *
     * A bare 4-digit year (e.g. "2020") returns month=0 / day=0 / year=YYYY.
     * Callers that require a full date (SQL DATE columns) must reject records
     * where month or day is 0. Callers that store year independently
     * (Person.BirthYear) may write the year even when month/day are absent.
     *
     * Unlike `parseAndValidate()`, this is lenient about missing years and is
     * the shared source of truth for CSV importers, which must handle both
     * month-day-only values (valid for Person.BirthYear) and full dates
     * (required for SQL DATE custom-field columns) with the same rules. The
     * previous behavior called `strtotime()` directly, which silently
     * assigned the current year to "7/4" and corrupted user data. It also
     * misread a bare year like "2020" as a time (8:20 PM) and returned
     * today's date.
     *
     * Returns null when the input can't be interpreted as a date component.
     *
     * @return array{month:int, day:int, year:?int}|null
     */
    public static function parsePartialDate(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        // Year-less inputs validate month/day against a known leap year so 2/29
        // round-trips correctly; year-bearing inputs validate against the actual year.
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $raw, $m)) {
            // YYYY-MM-DD or YYYY-M-D (e.g. 2001-07-04, 0000-07-04)
            $y     = (int) $m[1];
            $month = (int) $m[2];
            $day   = (int) $m[3];
            if (!checkdate($month, $day, $y > 0 ? $y : 2000)) {
                return null;
            }
            return ['month' => $month, 'day' => $day, 'year' => $y > 0 ? $y : null];
        }
        if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2,4})$/', $raw, $m)) {
            // M/D/YYYY, M-D-YYYY, M/D/YY (e.g. 1/1/2025, 7-4-2001, 7/4/25, 7/4/00)
            $y = (int) $m[3];
            if (strlen($m[3]) === 2) {
                // Match PHP's strtotime rules: 00-69 => 2000-2069, 70-99 => 1970-1999
                $y += $y >= 70 ? 1900 : 2000;
            }
            [$month, $day] = self::orderMonthDay((int) $m[1], (int) $m[2]);
            if (!checkdate($month, $day, $y > 0 ? $y : 2000)) {
                return null;
            }
            return ['month' => $month, 'day' => $day, 'year' => $y > 0 ? $y : null];
        }
        if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})$/', $raw, $m)) {
            // M/D or M-D (e.g. 1/1, 7/4, 7-4) — no year
            [$month, $day] = self::orderMonthDay((int) $m[1], (int) $m[2]);
            if (!checkdate($month, $day, 2000)) {
                return null;
            }
            return ['month' => $month, 'day' => $day, 'year' => null];
        }
        if (preg_match('/^\d{4}$/', $raw)) {
            // Bare 4-digit year (e.g. "2020"). PHP's strtotime("2020") reads this as
            // a time (8:20 PM) and returns today's date — a silent corruption that
            // this branch prevents. Month and day are left 0 so callers that need a
            // full DATE can reject the record cleanly.
            // Year 0000 is treated as "no year" (null), consistent with the YYYY-MM-DD
            // branch which returns year=null for a zero year.
            $y = (int) $raw;
            return ['month' => 0, 'day' => 0, 'year' => $y > 0 ? $y : null];
        }
        // Last-resort fallback for month-name / ISO datetime / etc. The
        // structural patterns above cover the formats most CSV exporters
        // emit; strtotime is only used when none of them matched.
        $ts = strtotime($raw);
        if ($ts === false) {
            return null;
        }
        return [
            'month' => (int) date('n', $ts),
            'day'   => (int) date('j', $ts),
            'year'  => (int) date('Y', $ts),
        ];
    }

    /**
     * Parses a human-entered date string into YYYY-MM-DD format. The system date-picker
     * format decides what a slash date means; a slash date in any other layout is rejected
     * rather than guessed. ISO (Y-M-D) and textual dates are accepted as typed.
     * Migrated from parseAndValidateDate() in Functions.php.
     *
     * @return string|false YYYY-MM-DD on success, false on invalid input
     */
    public static function parseAndValidate($data, $pasfut = 'future')
    {
        $data = self::parseDatePicker(trim((string) $data)) ?? $data;

        if (mb_substr_count($data, '-') === 2) {
            $iFirstDelimiter = strpos($data, '-');
            $iSecondDelimiter = strpos($data, '-', $iFirstDelimiter + 1);

            $sYear = mb_substr($data, 0, $iFirstDelimiter);
            $sMonth = mb_substr($data, $iFirstDelimiter + 1, $iSecondDelimiter - $iFirstDelimiter - 1);
            $sDay = mb_substr($data, $iSecondDelimiter + 1);

            return self::assembleYearMonthDay($sYear, $sMonth, $sDay, $pasfut);
        }

        if (str_contains($data, '/')) {
            return false;
        }

        $timeStamp = strtotime($data);
        if ($timeStamp === false || $timeStamp <= 0) {
            return false;
        }

        $dateString = date('Y-m-d', $timeStamp);

        if (strlen($dateString) !== 10) {
            return false;
        }

        if ($dateString > '1970-01-01' && $dateString < '2038-01-19') {
            return $dateString;
        }

        return false;
    }
}
