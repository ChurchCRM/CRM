<?php

namespace ChurchCRM\Service;

use ChurchCRM\Exceptions\ImportRowsInvalidException;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\Utils\CsvDelimiter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use InvalidArgumentException;

final class FinanceImportCsv
{
    public const MAX_BYTES = 4 * 1024 * 1024;
    private const int MAX_ROWS = 5000;

    public static function types(): array
    {
        return [
            'Payment' => gettext('Giving History'),
            'Pledge' => gettext('Pledges'),
            'both' => gettext('Giving history and pledges'),
        ];
    }

    public static function fields(string $type): array
    {
        return [
            'family' => [gettext('Family in File'), gettext('Use the External Family ID, ChurchCRM envelope number, or exact family name.'), true, ['External Family ID', 'ExternalFamilyID', 'Envelope Number', 'Envelope', 'Family Name']],
            'fund' => [gettext('Fund'), gettext('Use a category, campaign, or fund column. Leave this blank to choose one fund for the file.'), false, ['Category', 'Campaign', 'Fund']],
            ...($type === 'both' ? [
                'type' => [gettext('Record type'), gettext('Each row must say Payment or Pledge. Use a single CSV with a header row.'), true, ['Type', 'Record Type']],
            ] : []),
            ...($type !== 'Pledge' ? [
                'date' => [gettext('Payment Date'), gettext('Use the date the gift was received, including the year.'), true, ['Date', 'Payment Date']],
                'amount' => [gettext('Payment Amount'), gettext('Use the full gift amount with up to two decimal places. A currency symbol is ignored.'), true, ['Amount', 'Payment Amount']],
                'method' => [gettext('Payment Method'), gettext('Cash, check, credit card, bank draft, bank transfer, and gift in kind are recorded. Other values, such as Online, leave the method blank. A gift in kind needs a note that says what was given.'), false, ['Payment Method', 'Method']],
                'check' => [gettext('Check Number'), gettext('Use the check number column if the export has one.'), false, ['Check #', 'Check Number']],
                'deductible' => [gettext('Tax Deductible'), gettext('Use Yes or No, True or False, or 1 or 0. A blank value uses the standard fully deductible amount.'), false, ['Tax Deductible']],
            ] : []),
            ...($type !== 'Payment' ? [
                'start' => [gettext('Pledge Start'), gettext('Use the full date the pledge begins.'), true, ['Pledge Start', 'Start Date']],
                'end' => [gettext('Pledge End'), gettext('Use the full date the pledge ends, when available.'), false, ['Pledge End', 'End Date']],
                'pledged' => [gettext('Pledged Amount'), gettext('Use the total commitment for the pledge period.'), true, ['Pledged Amount', 'Pledge Amount', ...($type === 'Pledge' ? ['Amount'] : [])]],
                'frequency' => [gettext('Frequency'), gettext('Weekly, monthly, quarterly, and one-time pledges have their own schedules. Other frequencies are recorded in the note.'), false, ['Frequency', 'Schedule']],
            ] : []),
            'note' => [gettext('Note'), gettext('Use the column with a memo or details to keep with the record.'), false, ['Note', 'Memo', 'Details']],
        ];
    }

    /** This importer's cap or the server's upload limit, whichever is smaller. */
    public static function maxBytes(): int
    {
        return (int) min(self::MAX_BYTES, SystemService::getMaxUploadFileSize(false));
    }

    public static function tooLargeMessage(): string
    {
        return sprintf(gettext('File size exceeds the server limit of %s'), SystemService::humanFilesize(self::maxBytes()));
    }

    public static function read(string $csv): array
    {
        if ($csv === '') {
            throw new InvalidArgumentException(gettext('Please select a CSV file'));
        }
        if (strlen($csv) > self::MAX_BYTES) {
            throw new InvalidArgumentException(self::tooLargeMessage());
        }
        if (!mb_check_encoding($csv, 'UTF-8') || str_contains($csv, "\0")) {
            throw new InvalidArgumentException(gettext('This file is not a UTF-8 CSV. In Excel, choose File > Save As and pick "CSV UTF-8 (Comma delimited)", then upload it again.'));
        }

        $stream = fopen('php://temp', 'w+');
        try {
            fwrite($stream, str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv);
            rewind($stream);
            $separator = CsvDelimiter::detect($csv);
            $headers = fgetcsv($stream, separator: $separator, escape: '');
            $columns = count($headers ?: []);
            if ($columns < 2) {
                throw new InvalidArgumentException(gettext('The first row has only one column heading. Separate the columns with commas, semicolons or tabs, then upload the file again.'));
            }
            if ($columns > 80) {
                throw new InvalidArgumentException(gettext('The first row must have between 2 and 80 column headings.'));
            }

            $rows = [];
            $number = 1;
            while (($row = fgetcsv($stream, separator: $separator, escape: '')) !== false) {
                ++$number;
                $row = array_map(static fn ($value): string => trim((string) $value), $row);
                if (count(array_filter($row, static fn ($value): bool => $value !== '')) === 0) {
                    continue;
                }
                if (count($row) !== $columns) {
                    throw self::rowError($number, gettext('The number of columns differs from the header.'));
                }
                if (count($rows) === self::MAX_ROWS) {
                    throw new InvalidArgumentException(gettext('Use a CSV with at most 5,000 records per import.'));
                }
                $rows[$number] = $row;
            }
            if ($rows === []) {
                throw new InvalidArgumentException(gettext('The file contains no records.'));
            }

            return ['headers' => array_map(trim(...), $headers), 'rows' => $rows];
        } finally {
            fclose($stream);
        }
    }

    public static function suggestMapping(array $headers, string $type, string $source): array
    {
        $profile = ImportSourceProfiles::givingAliases($source);
        $aliasesByField = [];
        foreach (self::fields($type) as $key => [, , , $aliases]) {
            $sourceAliases = $profile[$key] ?? [];
            $aliasesByField[$key] = $source === ImportSourceProfiles::GENERIC
                ? [...$aliases, ...$sourceAliases]
                : [...$sourceAliases, ...$aliases];
        }

        return ImportSourceProfiles::suggestColumns($headers, $aliasesByField);
    }

    public static function dateOrders(): array
    {
        return [
            'iso' => gettext('Year, month, day (YYYY-MM-DD)'),
            'mdy' => gettext('Month, day, year (MM/DD/YYYY)'),
            'dmy' => gettext('Day, month, year (DD/MM/YYYY)'),
        ];
    }

    public static function decimalSeparators(): array
    {
        return [
            '.' => gettext('Decimal point (1,234.56)'),
            ',' => gettext('Decimal comma (1.234,56)'),
        ];
    }

    /**
     * @param array<string, mixed> $csv
     */
    public static function map(array $csv, string $mode, array $mapping, string $dateOrder = 'iso', string $decimal = '.', bool $skipInvalid = false): array
    {
        if (!isset(self::dateOrders()[$dateOrder])) {
            throw new InvalidArgumentException(gettext('Choose the date order used in your export.'));
        }
        if (!isset(self::decimalSeparators()[$decimal])) {
            throw new InvalidArgumentException(gettext('Choose the decimal separator used in your export.'));
        }
        foreach (self::fields($mode) as $key => [$name, , $required]) {
            $selected = $mapping[$key] ?? '';
            if ($selected === '' && !$required) {
                unset($mapping[$key]);
                continue;
            }
            if (!is_string($selected) || !ctype_digit($selected) || !isset($csv['headers'][(int) $selected])) {
                throw new InvalidArgumentException(sprintf(gettext('Choose a source column for %s.'), $name));
            }
            $mapping[$key] = (int) $selected;
        }

        $records = [];
        $errors = [];
        foreach ($csv['rows'] as $number => $row) {
            $value = static fn (string $key): string => isset($mapping[$key]) ? $row[$mapping[$key]] : '';
            try {
                $type = $mode === 'both' ? match (strtolower($value('type'))) {
                    'payment', 'giving', 'gift' => 'Payment',
                    'pledge' => 'Pledge',
                    default => throw new InvalidArgumentException(gettext('Use Payment or Pledge as the record type.')),
                } : $mode;
                $isPledge = $type === 'Pledge';
                $cents = self::cents($value($isPledge ? 'pledged' : 'amount'), $decimal);
                if ($cents <= 0) {
                    // Refund and zero rows are only listed as skipped, so their other fields are not checked.
                    $records[$number] = [
                        'type' => $type, 'date' => null, 'end' => null, 'cents' => $cents, 'check' => null,
                        'method' => null, 'deductible' => true, 'schedule' => null,
                        'fund' => $value('fund'), 'family' => $value('family'), 'note' => '',
                        'skip' => $cents < 0 ? 'refund' : 'zero',
                    ];
                    continue;
                }
                $date = self::date($value($isPledge ? 'start' : 'date'), $dateOrder);
                $end = $isPledge && $value('end') !== '' ? self::date($value('end'), $dateOrder) : null;
                if ($end !== null && $end < $date) {
                    throw new InvalidArgumentException(gettext('The pledge end date must be on or after its start date.'));
                }
                $method = $isPledge ? null : self::method($value('method'), null);
                $transferReference = $method === 'TRANSFER' ? $value('check') : null;
                if (mb_strlen($transferReference ?? '') > 255) {
                    throw new InvalidArgumentException(gettext('Transfer reference must be 255 characters or fewer.'));
                }
                $check = $isPledge || in_array($method, ['TRANSFER', Pledge::METHOD_GIFT_IN_KIND], true) || $value('check') === '' ? null : filter_var(ltrim($value('check'), '0') ?: '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if ($check === false) {
                    throw new InvalidArgumentException(gettext('Enter a valid check number.'));
                }
                $method ??= $isPledge ? null : self::method($value('method'), $check);
                $deductible = $isPledge || self::deductible($value('deductible'));
                $frequency = $isPledge ? $value('frequency') : '';
                $schedule = $isPledge ? match (strtolower($frequency)) {
                    'weekly', 'week' => 'Weekly',
                    'monthly', 'month' => 'Monthly',
                    'quarterly', 'quarter' => 'Quarterly',
                    '', 'once', 'one-time', 'one time' => 'Once',
                    default => 'Other',
                } : null;
                $note = $value('note');
                if ($method === Pledge::METHOD_GIFT_IN_KIND && trim($note) === '') {
                    throw new InvalidArgumentException(gettext('Describe what was given.'));
                }
                if ($method === Pledge::METHOD_GIFT_IN_KIND && !$deductible) {
                    throw new InvalidArgumentException(gettext('A gift in kind has no non-deductible amount.'));
                }
                if ($schedule === 'Other' && strcasecmp($frequency, 'Other') !== 0) {
                    $note = trim($note . "\n" . sprintf(gettext('Source pledge frequency: %s'), $frequency));
                }
                $fund = $value('fund');
                $family = $value('family');
                $records[$number] = [
                    'type' => $type, 'date' => $date, 'end' => $end, 'cents' => $cents, 'check' => $check,
                    'method' => $method, 'deductible' => $deductible, 'schedule' => $schedule,
                    'transferReference' => $transferReference,
                    'fund' => $fund, 'family' => $family, 'note' => InputUtils::sanitizeText($note),
                    'skip' => null,
                ];
            } catch (InvalidArgumentException $error) {
                $errors[$number] = self::rowError($number, $error->getMessage())->getMessage();
                $records[$number] = [
                    'type' => $mode === 'both' ? '' : $mode, 'date' => null, 'end' => null, 'cents' => 0, 'check' => null,
                    'method' => null, 'deductible' => true, 'schedule' => null,
                    'fund' => $value('fund'), 'family' => $value('family'), 'note' => '',
                    'skip' => 'invalid', 'error' => $error->getMessage(),
                ];
            }
        }
        if ($errors !== [] && !$skipInvalid) {
            throw new ImportRowsInvalidException($errors);
        }

        return $records;
    }

    private static function date(string $value, string $order): string
    {
        $value = preg_replace('/[ T]\d{1,2}:\d{2}(?::\d{2})?(?: [AP]M)?$/iD', '', $value);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/D', $value, $parts)) {
            [, $year, $month, $day] = $parts;
        } elseif ($order !== 'iso' && preg_match('/^(\d{1,2})([\/-])(\d{1,2})\2(\d{4})$/D', $value, $parts)) {
            [, $first, , $second, $year] = $parts;
            [$month, $day] = $order === 'mdy' ? [$first, $second] : [$second, $first];
        }
        $date = isset($year, $month, $day) ? DateTimeUtils::parseIsoDate(sprintf('%04d-%02d-%02d', $year, $month, $day)) : '';
        if ($date === '') {
            throw new InvalidArgumentException(gettext('Use a valid date with a four-digit year and the selected date order.'));
        }
        return $date;
    }

    /**
     * Identifies the step 3 settings and unreadable-record list a skip confirmation refers to.
     * Column choices are compared as the column numbers map() reads, so "01" and 1 are the same choice.
     *
     * @param array<int|string, mixed> $mapping
     * @param array<int, string> $errors
     */
    public static function rowErrorSignature(string $mode, array $mapping, string $dateOrder, string $decimal, array $errors): string
    {
        $columns = [];
        foreach (array_keys(self::fields($mode)) as $key) {
            $selected = $mapping[$key] ?? '';
            $columns[$key] = is_string($selected) || is_int($selected) ? (string) $selected : null;
            if (is_string($columns[$key]) && ctype_digit($columns[$key])) {
                $columns[$key] = (string) (int) $columns[$key];
            }
        }
        ksort($errors);

        return hash('sha256', json_encode([$mode, $columns, $dateOrder, $decimal, $errors], JSON_THROW_ON_ERROR));
    }

    /** Signed cents; a negative or zero amount is kept so the preview can list it as skipped. */
    private static function cents(string $value, string $decimal): int
    {
        $thousands = $decimal === '.' ? ',' : '.';
        $currency = '(?:[A-Z]{0,2}\p{Sc})';
        $number = sprintf('([0-9]{1,6}|[0-9]{1,3}%s[0-9]{3})(?:%s([0-9]{1,2}))?', preg_quote($thousands, '/'), preg_quote($decimal, '/'));
        if (!preg_match("/^(-?)\h*(?:{$currency}\h*)?(-?)\h*{$number}(?:\h*{$currency})?$/Du", $value, $parts) || ($parts[1] !== '' && $parts[2] !== '')) {
            throw new InvalidArgumentException(sprintf(gettext('Enter an amount up to %1$s with up to two decimal places, using %2$s as the decimal separator.'), $decimal === '.' ? '999,999.99' : '999.999,99', $decimal));
        }
        $cents = (int) str_replace($thousands, '', $parts[3]) * 100 + (int) str_pad($parts[4] ?? '', 2, '0');

        return $parts[1] . $parts[2] === '-' ? -$cents : $cents;
    }

    private static function method(string $value, ?int $check): ?string
    {
        return match (strtolower($value)) {
            'check', 'cheque' => 'CHECK',
            'cash' => 'CASH',
            'card', 'credit card', 'creditcard' => 'CREDITCARD',
            'ach', 'bank draft', 'bankdraft', 'eft' => 'BANKDRAFT',
            'bank transfer', 'transfer', 'virement' => 'TRANSFER',
            'gift in kind', 'in kind', 'in-kind', 'noncash', 'non-cash' => Pledge::METHOD_GIFT_IN_KIND,
            default => $check > 0 ? 'CHECK' : null,
        };
    }

    private static function deductible(string $value): bool
    {
        return match (strtolower($value)) {
            '', 'yes', 'true', '1', 'y' => true,
            'no', 'false', '0', 'n' => false,
            default => throw new InvalidArgumentException(gettext('Use Yes or No for tax deductibility.')),
        };
    }

    private static function rowError(int $number, string $reason): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf(gettext('CSV record %1$d: %2$s'), $number, $reason));
    }
}
