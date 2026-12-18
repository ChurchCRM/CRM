<?php

namespace ChurchCRM\Service;

use ChurchCRM\Utils\CsvDelimiter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use InvalidArgumentException;

final class FinanceImportCsv
{
    public const MAX_BYTES = 4 * 1024 * 1024;
    private const MAX_ROWS = 5000;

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
            'family' => [gettext('Family match value'), gettext('Use the External Family ID, ChurchCRM envelope number, or exact family name.'), true, ['External Family ID', 'ExternalFamilyID', 'Envelope Number', 'Envelope', 'Family Name']],
            'fund' => [gettext('Fund'), gettext('Use a category, campaign, or fund column. Leave this blank to choose one fund for the file.'), false, ['Category', 'Campaign', 'Fund']],
            ...($type === 'both' ? [
                'type' => [gettext('Record type'), gettext('Each row must say Payment or Pledge. Use a single CSV with a header row.'), true, ['Type', 'Record Type']],
            ] : []),
            ...($type !== 'Pledge' ? [
                'date' => [gettext('Payment Date'), gettext('Use the date the gift was received, including the year.'), true, ['Date', 'Payment Date']],
                'amount' => [gettext('Payment Amount'), gettext('Use the full gift amount, with a decimal point and up to two decimal places.'), true, ['Amount', 'Payment Amount']],
                'method' => [gettext('Payment Method'), gettext('Use cash, check, credit card, or bank draft. Leave the mapping blank if the export only gives a source such as Online.'), false, ['Payment Method', 'Method']],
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

            return ['headers' => array_map('trim', $headers), 'rows' => $rows];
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

    public static function map(array $csv, string $mode, array $mapping, string $dateOrder = 'iso'): array
    {
        if (!isset(self::dateOrders()[$dateOrder])) {
            throw new InvalidArgumentException(gettext('Choose the date order used in your export.'));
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
        foreach ($csv['rows'] as $number => $row) {
            $value = static fn (string $key): string => isset($mapping[$key]) ? $row[$mapping[$key]] : '';
            try {
                $type = $mode === 'both' ? match (strtolower($value('type'))) {
                    'payment', 'giving', 'gift' => 'Payment',
                    'pledge' => 'Pledge',
                    default => throw new InvalidArgumentException(gettext('Use Payment or Pledge as the record type.')),
                } : $mode;
                $isPledge = $type === 'Pledge';
                $date = self::date($value($isPledge ? 'start' : 'date'), $dateOrder);
                $end = $isPledge && $value('end') !== '' ? self::date($value('end'), $dateOrder) : null;
                if ($end !== null && $end < $date) {
                    throw new InvalidArgumentException(gettext('The pledge end date must be on or after its start date.'));
                }
                $cents = self::cents($value($isPledge ? 'pledged' : 'amount'));
                $check = $isPledge || $value('check') === '' ? null : filter_var(ltrim($value('check'), '0') ?: '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if ($check === false) {
                    throw new InvalidArgumentException(gettext('Enter a valid check number.'));
                }
                $method = $isPledge ? null : self::method($value('method'), $check);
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
                if ($schedule === 'Other' && strcasecmp($frequency, 'Other') !== 0) {
                    $note = trim($note . "\n" . sprintf(gettext('Source pledge frequency: %s'), $frequency));
                }
                $fund = $value('fund');
                $family = $value('family');
                $records[$number] = [
                    'type' => $type, 'date' => $date, 'end' => $end, 'cents' => $cents, 'check' => $check,
                    'method' => $method, 'deductible' => $deductible, 'schedule' => $schedule,
                    'fund' => $fund, 'family' => $family, 'note' => InputUtils::sanitizeText($note),
                ];
            } catch (InvalidArgumentException $error) {
                throw self::rowError($number, $error->getMessage());
            }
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
        $date = isset($year) ? DateTimeUtils::parseIsoDate(sprintf('%04d-%02d-%02d', $year, $month, $day)) : '';
        if ($date === '') {
            throw new InvalidArgumentException(gettext('Use a valid date with a four-digit year and the selected date order.'));
        }
        return $date;
    }

    private static function cents(string $value): int
    {
        if (!preg_match('/^\$?(\d{1,6}|\d{1,3},\d{3})(?:\.(\d{1,2}))?$/D', $value, $parts)) {
            throw new InvalidArgumentException(gettext('Enter an amount from 0.01 to 999999.99 with up to two decimal places.'));
        }
        $cents = (int) str_replace(',', '', $parts[1]) * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
        if ($cents === 0) {
            throw new InvalidArgumentException(gettext('The amount must be greater than zero.'));
        }

        return $cents;
    }

    private static function method(string $value, ?int $check): ?string
    {
        return match (strtolower($value)) {
            '' => $check > 0 ? 'CHECK' : null,
            'check', 'cheque' => 'CHECK',
            'cash' => 'CASH',
            'card', 'credit card', 'creditcard' => 'CREDITCARD',
            'ach', 'bank draft', 'bankdraft', 'bank transfer', 'eft' => 'BANKDRAFT',
            default => throw new InvalidArgumentException(gettext('Use a supported payment method or leave that column unmapped.')),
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
