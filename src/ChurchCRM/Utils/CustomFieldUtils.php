<?php

namespace ChurchCRM\Utils;

use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * Utility class for custom field display, form rendering, and validation.
 * Migrated from legacy Functions.php — logic preserved as-is.
 */
class CustomFieldUtils
{
    /**
     * Returns the custom field type ID → label map.
     * Equivalent to the legacy $aPropTypes global from Functions.php.
     * Must be a method (not a constant) so gettext() is called at render time.
     */
    public static function getPropTypes(): array
    {
        return [
            1  => gettext('True / False'),
            2  => gettext('Date'),
            3  => gettext('Text Field (50 char)'),
            4  => gettext('Text Field (100 char)'),
            5  => gettext('Text Field (long)'),
            6  => gettext('Year'),
            7  => gettext('Season'),
            8  => gettext('Number'),
            9  => gettext('Person from Group'),
            10 => gettext('Money'),
            11 => gettext('Phone Number'),
            12 => gettext('Custom Drop-Down List'),
        ];
    }

    /**
     * Human-readable label for a stored custom-field Security Option key.
     * The stored option name stays unchanged for permission checks.
     */
    public static function securityOptionLabel(string $optionName): string
    {
        return match ($optionName) {
            'bAll' => gettext('All Users'),
            'bAdmin' => gettext('Administrator'),
            'bAddRecords' => gettext('Add Records'),
            'bEditRecords' => gettext('Edit Records'),
            'bDeleteRecords' => gettext('Delete Records'),
            'bManageGroups' => gettext('Manage Groups and Roles'),
            'bFinance' => gettext('Manage Donations and Finance'),
            'bNotes' => gettext('Notes'),
            'bAddEvent' => gettext('Manage Events'),
            default => $optionName,
        };
    }

    /**
     * Formats custom field data for display-only (read-only) output.
     * Migrated from displayCustomField() in Functions.php.
     *
     * **Security contract (issue #9199 audit):**
     * Returns PLAIN, unescaped text for every supported type_ID. No case
     * produces HTML markup:
     *
     *  type 1  (True/False)        → gettext('Yes') / gettext('No') / '' (empty when data is unset)
     *  type 2  (Date)              → DateTimeUtils::formatDate() — plain text
     *  type 3  (Text 50 char)      → raw $data
     *  type 4  (Text 100 char)     → raw $data
     *  type 5  (Text long)         → raw $data
     *  type 6  (Year)              → raw $data
     *  type 7  (Season)            → ucfirst($data) — plain text
     *  type 8  (Number)            → raw $data
     *  type 9  (Person from Group) → Person::getFullName() — plain text
     *  type 10 (Money)             → raw $data
     *  type 11 (Phone)             → raw $data
     *  type 12 (Custom Drop-Down)  → ListOption::getOptionName() — plain text
     *  default                     → gettext('Invalid Editor ID!')
     *
     * **Output encoding is deliberately kept at each call site**, not here,
     * because the same method feeds multiple output contexts:
     *   - HTML views        → InputUtils::escapeHTML()  (required)
     *   - HTML attributes   → InputUtils::escapeAttribute()  (required)
     *   - CSV rows          → no HTML escaping
     *   - PDF (TCPDF)       → no HTML escaping
     *   - Plain-text reports → no escaping (Twig templates escape)
     *
     * HTML/browser-context callers MUST escape the return value.
     */
    public static function display($type, ?string $data, $special)
    {
        switch ($type) {
            case 1:
                if ($data === 'true') {
                    return gettext('Yes');
                } elseif ($data === 'false') {
                    return gettext('No');
                }
                return '';

            case 2:
                return DateTimeUtils::formatDate($data);

            case 3:
            case 4:
            case 5:
            case 6:
            case 8:
            case 10:
            case 11:
                return $data;

            case 7:
                return ucfirst($data);

            case 9:
                $personId = (int) $data;
                if ($personId <= 0) {
                    return '';
                }

                // Static memoization: the People List calls display() for every person
                // row, so the same type-9 value (a person ID) may be looked up N times
                // per request. Cache the resolved full name to collapse those lookups
                // into at most one SELECT per unique person ID.
                static $personNameCache = [];
                if (!array_key_exists($personId, $personNameCache)) {
                    $person = PersonQuery::create()->findPk($personId);
                    $personNameCache[$personId] = $person ? $person->getFullName() : '';
                }

                return $personNameCache[$personId];

            case 12:
                $optionId = (int) $data;
                if ($optionId <= 0) {
                    return '';
                }

                // Static memoization: filterBy* does not use Propel's InstancePool,
                // so without caching the same (listId, optionId) pair would hit the
                // DB once per row per field. Cache the option name string to collapse
                // N×M queries into at most K (unique list+option combinations).
                static $optionNameCache = [];
                $cacheKey = ((int) $special) . ':' . $optionId;
                if (!array_key_exists($cacheKey, $optionNameCache)) {
                    $option = ListOptionQuery::create()
                        ->filterById((int) $special)
                        ->filterByOptionId($optionId)
                        ->findOne();
                    $optionNameCache[$cacheKey] = $option ? $option->getOptionName() : '';
                }

                return $optionNameCache[$cacheKey];

            default:
                return gettext('Invalid Editor ID!');
        }
    }

    /**
     * Generates an HTML form <input> element for a custom field.
     * Migrated from formCustomField() in Functions.php.
     */
    public static function renderForm($type, string $fieldname, $data, ?string $special, bool $bFirstPassFlag): void
    {
        $fieldAttr = InputUtils::escapeAttribute($fieldname);
        switch ($type) {
            case 1:
                echo '<div class="mb-3">' .
                '<div class="form-check"><input type="radio" class="form-check-input" id="' . $fieldAttr . '_yes" name="' . $fieldAttr . '" value="true"' . ($data === 'true' ? ' checked' : '') . '><label class="form-check-label" for="' . $fieldAttr . '_yes">' . gettext('Yes') . '</label></div>' .
                '<div class="form-check"><input type="radio" class="form-check-input" id="' . $fieldAttr . '_no" name="' . $fieldAttr . '" value="false"' . ($data === 'false' ? ' checked' : '') . '><label class="form-check-label" for="' . $fieldAttr . '_no">' . gettext('No') . '</label></div>' .
                '<div class="form-check"><input type="radio" class="form-check-input" id="' . $fieldAttr . '_unknown" name="' . $fieldAttr . '" value=""' . (strlen($data) === 0 ? ' checked' : '') . '><label class="form-check-label" for="' . $fieldAttr . '_unknown">' . gettext('Unknown') . '</label></div>' .
                '</div>';
                break;

            case 2:
                echo '<div class="input-group">' .
                '<span class="input-group-text"><i class="fa-solid fa-calendar"></i></span>' .
                '<input class="form-control date-picker" type="text" id="' . $fieldAttr . '" name="' . $fieldAttr . '" value="' . InputUtils::escapeAttribute(DateTimeUtils::formatForDatePicker($data)) . '" placeholder="' . InputUtils::escapeAttribute(DateTimeUtils::datePickerJsFormat()) . '"> ' .
                '</div>';
                break;

            case 3:
                echo '<div class="input-group">' .
                '<span class="input-group-text"><i class="fa-solid fa-font"></i></span>' .
                '<input class="form-control" type="text" id="' . $fieldAttr . '" name="' . $fieldAttr . '" maxlength="50" value="' . InputUtils::escapeAttribute($data) . '">' .
                '</div>';
                break;

            case 4:
                echo '<div class="input-group">' .
                '<span class="input-group-text"><i class="fa-solid fa-align-left"></i></span>' .
                '<textarea class="form-control" id="' . $fieldAttr . '" name="' . $fieldAttr . '" rows="2" maxlength="100">' . InputUtils::escapeHTML($data) . '</textarea>' .
                '</div>';
                break;

            case 5:
                echo '<div class="input-group">' .
                '<span class="input-group-text"><i class="fa-solid fa-paragraph"></i></span>' .
                '<textarea class="form-control" id="' . $fieldAttr . '" name="' . $fieldAttr . '" rows="4" maxlength="65535">' . InputUtils::escapeHTML($data) . '</textarea>' .
                '</div>';
                break;

            case 6:
                echo '<div class="input-group">' .
                '<span class="input-group-text"><i class="fa-solid fa-calendar-days"></i></span>' .
                '<input class="form-control" type="text" id="' . $fieldAttr . '" name="' . $fieldAttr . '" maxlength="4" value="' . InputUtils::escapeAttribute($data) . '" placeholder="YYYY">' .
                '</div>';
                break;

            case 7:
                echo '<div class="input-group">' .
                '<span class="input-group-text"><i class="fa-solid fa-leaf"></i></span>' .
                '<select id="' . $fieldAttr . '" name="' . $fieldAttr . '" class="form-select">';
                echo '  <option value="none">' . gettext('Select Season') . '</option>';
                echo '  <option value="winter"';
                if ($data == 'winter') {
                    echo ' selected';
                }
                echo '>' . gettext('Winter') . '</option>';
                echo '  <option value="spring"';
                if ($data == 'spring') {
                    echo ' selected';
                }
                echo '>' . gettext('Spring') . '</option>';
                echo '  <option value="summer"';
                if ($data == 'summer') {
                    echo ' selected';
                }
                echo '>' . gettext('Summer') . '</option>';
                echo '  <option value="fall"';
                if ($data == 'fall') {
                    echo ' selected';
                }
                echo '>' . gettext('Fall') . '</option>';
                echo '</select></div>';
                break;

            case 8:
                echo '<div class="input-group">' .
                '<span class="input-group-text"><i class="fa-solid fa-hashtag"></i></span>' .
                '<input class="form-control" type="text" id="' . $fieldAttr . '" name="' . $fieldAttr . '" maxlength="14" value="' . InputUtils::escapeAttribute($data) . '">' .
                '</div>';
                break;

            case 9:
                $groupId = (int) $special;
                $groupPeople = Person2group2roleP2g2rQuery::create()
                    ->filterByGroupId($groupId)
                    ->usePersonQuery()
                        ->orderByFirstName()
                    ->endUse()
                    ->joinWithPerson()
                    ->joinWith('Person.Family', Criteria::LEFT_JOIN)
                    ->find();

                echo '<div class="input-group">';
                echo '<span class="input-group-text"><i class="fa-solid fa-person-half-dress"></i></span>';
                echo '<select id="' . $fieldAttr . '" name="' . $fieldAttr . '" class="form-select">';
                echo '<option value="0"' . ($data <= 0 ? ' selected' : '') . '>' . gettext('Unassigned') . '</option>';
                echo '<option value="" disabled>-----------------------</option>';

                foreach ($groupPeople as $p2g2r) {
                    $person = $p2g2r->getPerson();
                    $label = $person->getFullName();
                    if ($person->isDeceased()) {
                        $label .= ' (' . gettext('Deceased') . ')';
                    }
                    $family = $person->getFamily();
                    if ($family !== null && !$family->isActive()) {
                        $label .= ' (' . gettext('Inactive') . ')';
                    }
                    echo '<option value="' . $person->getId() . '"' . ($data == $person->getId() ? ' selected' : '') . '>' . InputUtils::escapeHTML($label) . '</option>';
                }

                echo '</select></div>';
                break;

            case 10:
                echo '<div class="input-group">';
                echo '<span class="input-group-text"><i class="fa-solid fa-dollar-sign"></i></span>';
                echo '<input class="form-control" type="text" id="' . $fieldAttr . '" name="' . $fieldAttr . '" maxlength="14" value="' . InputUtils::escapeAttribute($data) . '">';
                echo '</div>';
                break;

            case 11:
                $checked = '';
                if (isset($_POST[$fieldname . 'noformat'])) {
                    $checked = ' checked';
                } elseif (!empty($data)) {
                    $checked = ' checked';
                }

                echo '<div class="input-group">';
                echo '<span class="input-group-text"><i class="fa-solid fa-phone"></i></span>';
                echo '<input class="form-control" type="text" id="' . $fieldAttr . '" name="' . $fieldAttr . '" maxlength="30" value="' . InputUtils::escapeAttribute($data) . '" data-phone-mask=\'{"mask": "' . SystemConfig::getValueForAttr('sPhoneFormat') . '"}\'>';
                echo '<span class="input-group-text gap-2">';
                echo '<input class="form-check-input mt-0" type="checkbox" id="' . $fieldAttr . 'noformat" name="' . $fieldAttr . 'noformat" value="1"';
                echo $checked;
                echo '>';
                echo '<label class="form-check-label" for="' . $fieldAttr . 'noformat">' . gettext('No format') . '</label>';
                echo '</span></div>';
                break;

            case 12:
                $listOptions = ListOptionQuery::create()
                    ->filterById((int) $special)
                    ->orderByOptionSequence()
                    ->find();

                echo '<div class="input-group">';
                echo '<span class="input-group-text"><i class="fa-solid fa-list"></i></span>';
                echo '<select class="form-select" id="' . $fieldAttr . '" name="' . $fieldAttr . '">';
                echo '<option value="0">' . gettext('Unassigned') . '</option>';
                echo '<option value="" disabled>-----------------------</option>';

                foreach ($listOptions as $option) {
                    echo '<option value="' . $option->getOptionId() . '"' . ($data == $option->getOptionId() ? ' selected' : '') . '>' . InputUtils::escapeHTML($option->getOptionName()) . '</option>';
                }

                echo '</select></div>';
                break;

            default:
                echo '<b>' . gettext('Error: Invalid Editor ID!') . '</b>';
                break;
        }
    }

    /**
     * Processes and validates custom field data based on its type.
     * Migrated from validateCustomField() in Functions.php.
     *
     * Returns false if the data is not valid, true otherwise.
     */
    public static function validate($type, &$data, string $col_Name, ?array &$aErrors): bool
    {
        global $aLocaleInfo;
        $bErrorFlag = false;
        $aErrors[$col_Name] = '';

        switch ($type) {
            case 2:
                $data = trim((string) $data);
                if ($data !== '') {
                    $dateString = DateTimeUtils::parseAndValidate($data);
                    if ($dateString === false) {
                        $aErrors[$col_Name] = gettext('Not a valid date');
                        $bErrorFlag = true;
                    } else {
                        $data = $dateString;
                    }
                }
                break;

            case 6:
                if (strlen($data) !== 0) {
                    if (!is_numeric($data) || strlen($data) !== 4 || $data < 0) {
                        $aErrors[$col_Name] = gettext('Invalid Year');
                        $bErrorFlag = true;
                    }
                }
                break;

            case 8:
                $data = trim((string) $data);
                if ($data !== '') {
                    // Whole numbers only; the locale's thousands separator may only sit between groups of three digits.
                    $separator = self::normalizeLocaleSeparator((string) ($aLocaleInfo['thousands_sep'] ?? ''));
                    $grouped = $separator !== '' ? '|\d{1,3}(?:' . preg_quote($separator, '/') . '\d{3})+' : '';
                    $digits = $separator !== '' ? str_replace($separator, '', $data) : $data;
                    if (!preg_match('/^-?(?:\d+' . $grouped . ')$/u', $data)) {
                        $aErrors[$col_Name] = gettext('Invalid Number');
                        $bErrorFlag = true;
                    } elseif ($digits < -2_147_483_648 || $digits > 2_147_483_647) {
                        $aErrors[$col_Name] = gettext('Number too large. Must be between -2147483648 and 2147483647');
                        $bErrorFlag = true;
                    } else {
                        $data = (string) (int) $digits;
                    }
                }
                break;

            case 10:
                $data = trim((string) $data);
                if ($data !== '') {
                    $amount = self::parseMoney(
                        $data,
                        self::normalizeLocaleSeparator((string) ($aLocaleInfo['mon_thousands_sep'] ?? '')),
                        self::normalizeLocaleSeparator((string) ($aLocaleInfo['mon_decimal_point'] ?? '.')),
                        $aLocaleInfo['mon_grouping'] ?? []
                    );
                    if ($amount === null) {
                        $aErrors[$col_Name] = gettext('Invalid Number');
                        $bErrorFlag = true;
                    } elseif (abs((float) $amount) > 99_999_999.99) {
                        $aErrors[$col_Name] = sprintf(gettext('Each amount must be between %s and %s.'), CurrencyFormatter::format(-99_999_999.99), CurrencyFormatter::format(99_999_999.99));
                        $bErrorFlag = true;
                    } else {
                        $data = $amount;
                    }
                }
                break;

            case 11:
                // Phone field: strip any character that is not valid in a phone number
                // or a tel: URI to prevent storage of XSS payloads (GHSA-frj8-mpcx-44g9).
                $data = preg_replace('/[^0-9+\-().\sxX#*]/', '', $data);
                break;

            default:
                break;
        }

        return !$bErrorFlag;
    }

    /**
     * @param int[] $grouping localeconv() group sizes from the right, the last one repeats: [3, 2] is 12,34,567
     */
    private static function parseMoney(string $data, string $thousands, string $decimal, array $grouping): ?string
    {
        // The editors round-trip DECIMAL values with a dot and two fractional digits.
        if (preg_match('/\A[+-]?[0-9]+(?:\.[0-9]{1,2})?\z/', $data)) {
            return $data;
        }

        $decimal = $decimal === '' ? '.' : $decimal;
        $grouped = '';
        if ($thousands !== '' && $thousands !== $decimal) {
            // Groups of three are read in every locale, next to the locale's own.
            $last = $grouping[0] ?? 3;
            $grouped = sprintf(
                '|[0-9]{1,3}(?:%1$s[0-9]{3})+|[0-9]{1,%2$d}(?:%1$s[0-9]{%2$d})*%1$s[0-9]{%3$d}',
                preg_quote($thousands, '/'),
                $grouping[1] ?? $last,
                $last
            );
        }
        if (!preg_match('/\A([+-]?(?:[0-9]+' . $grouped . '))(?:' . preg_quote($decimal, '/') . '([0-9]{1,2}))?\z/', $data, $matches)) {
            return null;
        }

        $integer = str_replace($thousands, '', $matches[1]);

        return isset($matches[2]) ? $integer . '.' . $matches[2] : $integer;
    }

    /**
     * How the create wizards show dates and money on their review step and check money input.
     *
     * @return array{date: string, currencySymbol: string, currencyPosition: string, currencyThousandsSeparator: string, currencyDecimalSeparator: string, thousandsSeparator: string, decimalPoint: string, moneyGrouping: int[]}
     */
    public static function wizardFormats(): array
    {
        $moneyLocale = is_array($GLOBALS['aLocaleInfo'] ?? null) ? $GLOBALS['aLocaleInfo'] : [];

        return [
            'date' => DateTimeUtils::datePickerFormat(),
            'dateLocale' => str_replace('_', '-', Bootstrapper::churchLocale()),
            'currencySymbol' => (string) SystemConfig::getValue('sCurrencySymbol'),
            'currencyPosition' => (string) SystemConfig::getValue('sCurrencyPosition'),
            // Display separators come from the currency settings, as in CurrencyFormatter.
            'currencyThousandsSeparator' => (string) SystemConfig::getValue('sThousandsSeparator'),
            'currencyDecimalSeparator' => (string) SystemConfig::getValue('sDecimalSeparator'),
            // Save parses money with localeconv (parseMoney()), not the currency display separators.
            'thousandsSeparator' => self::normalizeLocaleSeparator((string) ($moneyLocale['mon_thousands_sep'] ?? '')),
            'decimalPoint' => self::normalizeLocaleSeparator((string) ($moneyLocale['mon_decimal_point'] ?? '.')),
            'moneyGrouping' => $moneyLocale['mon_grouping'] ?? [],
        ];
    }

    /**
     * Normalize a localeconv() separator to UTF-8.
     *
     * Hosts that only install an ISO-8859-1 locale return raw single bytes such
     * as 0xA0 (non-breaking space), which causes json_encode() with
     * JSON_THROW_ON_ERROR and UTF-8 regexes to fail.
     */
    private static function normalizeLocaleSeparator(string $value): string
    {
        if ($value === '' || preg_match('//u', $value) === 1) {
            return $value;
        }

        if (function_exists('mb_convert_encoding')) {
            return mb_convert_encoding($value, 'UTF-8', 'ISO-8859-1');
        }

        return preg_replace_callback(
            '/[\x80-\xFF]/',
            static fn (array $m): string => chr(0xC0 | (ord($m[0]) >> 6)) . chr(0x80 | (ord($m[0]) & 0x3F)),
            $value
        ) ?? $value;
    }

    /**
     * Plain-text form input for a custom field: tags stripped, whitespace trimmed, no SQL escaping.
     * CustomFieldService writes the values through Propel.
     */
    public static function cleanInput(mixed $raw): string
    {
        return is_string($raw) ? InputUtils::sanitizeText($raw) : '';
    }

    /**
     * Converts a validated form value to what the column stores; null stores NULL.
     */
    public static function toColumnValue(int $type, string $data): ?string
    {
        switch ($type) {
            case 1:
                return $data === 'false' || $data === 'true' ? $data : null;

            case 7:
                return $data !== 'none' && $data !== '' ? $data : null;

            case 8:
                $number = filter_var(trim($data), FILTER_VALIDATE_INT);

                return $number === false ? null : (string) $number;

            case 9:
            case 12:
                $rawValue = trim($data);
                if ($rawValue === '') {
                    return null;
                }
                $validatedInt = filter_var($rawValue, FILTER_VALIDATE_INT);
                if ($validatedInt === false) {
                    return null;
                }

                // Zero is a number, but for a person or list choice it means nothing is chosen.
                return $validatedInt === 0 && $type !== 8 ? null : (string) $validatedInt;

            case 2:
            case 3:
            case 4:
            case 5:
            case 6:
            case 10:
            case 11:
                return $data !== '' ? $data : null;

            default:
                return $data;
        }
    }
}
