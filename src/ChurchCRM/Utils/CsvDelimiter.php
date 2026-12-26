<?php

namespace ChurchCRM\Utils;

use League\Csv\Reader;

class CsvDelimiter
{
    // Excel saves "CSV" with semicolons in locales that use a decimal comma (pt, es, fr, de and others).
    private const array CANDIDATES = [',', ';', "\t"];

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
        return Reader::fromPath($path, 'r')->setDelimiter(self::detectFromPath($path));
    }
}
