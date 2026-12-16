<?php

namespace ChurchCRM\Utils;

use League\Csv\Quoting;
use League\Csv\Reader;
use League\Csv\Writer;
use Throwable;

class CsvDelimiter
{
    // Excel saves "CSV" with semicolons in locales that use a decimal comma (pt, es, fr, de and others).
    private const CANDIDATES = [',', ';', "\t"];

    /**
     * Picks the delimiter that splits the header row into the most columns.
     * Delimiters inside quoted headings don't count, and comma wins a tie.
     */
    public static function detect(string $csv): string
    {
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }
        $counts = array_fill_keys(self::CANDIDATES, 0);
        $quoted = false;
        $length = strlen($csv);
        for ($i = 0; $i < $length; ++$i) {
            $char = $csv[$i];
            if ($char === '"') {
                $quoted = !$quoted;
            } elseif (!$quoted && ($char === "\n" || $char === "\r")) {
                break;
            } elseif (!$quoted && isset($counts[$char])) {
                ++$counts[$char];
            }
        }

        $delimiter = ',';
        foreach ($counts as $candidate => $count) {
            if ($count > $counts[$delimiter]) {
                $delimiter = $candidate;
            }
        }

        return $delimiter;
    }

    public static function detectFromPath(string $path): string
    {
        $head = file_get_contents($path, false, null, 0, 65536);

        return self::detect($head === false ? '' : $head);
    }

    public static function reader(string $path): Reader
    {
        $reader = Reader::fromPath($path);
        $contents = $reader->toString();
        $delimiter = self::detect($contents);

        return $reader->setDelimiter($delimiter)->setEscape(self::escapeCharacter($contents, $delimiter));
    }

    /**
     * The skipped-row download writes RFC 4180 quotes, and some exports quote every field.
     * Older files escape a quote with a backslash. When those readings differ, keep the one that rewrites to this file.
     */
    private static function escapeCharacter(string $csv, string $delimiter): string
    {
        $csv = self::comparable($csv);
        if ($csv === '') {
            return '\\';
        }
        try {
            $backslash = self::records($csv, $delimiter, '\\');
            $rfc = self::records($csv, $delimiter, '');
        } catch (Throwable) {
            return '\\';
        }
        if ($backslash === $rfc) {
            return '\\';
        }

        $target = rtrim($csv, "\n");
        foreach ([Quoting::Minimal, Quoting::All] as $quoting) {
            if (rtrim(self::encode($rfc, $delimiter, '', $quoting), "\n") === $target) {
                return '';
            }
        }

        return '\\';
    }

    private static function records(string $csv, string $delimiter, string $escape): array
    {
        $reader = Reader::fromString($csv)->setDelimiter($delimiter)->setEscape($escape);

        return iterator_to_array($reader->getRecords(), false);
    }

    private static function encode(array $records, string $delimiter, string $escape, Quoting $quoting): string
    {
        $writer = Writer::fromString();
        $writer->setDelimiter($delimiter)->setEscape($escape)->setQuoting($quoting)->insertAll($records);

        return $writer->toString();
    }

    /** The rewrite check treats CRLF as LF and leaves a bare CR in place. */
    private static function comparable(string $csv): string
    {
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }

        return str_replace("\r\n", "\n", $csv);
    }
}
