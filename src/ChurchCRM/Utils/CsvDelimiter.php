<?php

namespace ChurchCRM\Utils;

use League\Csv\Quoting;
use League\Csv\Reader;
use League\Csv\Writer;
use Throwable;

class CsvDelimiter
{
    // Excel saves "CSV" with semicolons in locales that use a decimal comma (pt, es, fr, de and others).
    private const array CANDIDATES = [',', ';', "\t"];
    private const int READ_CHUNK_SIZE = 8192;
    private const int ENCODE_BATCH_SIZE = 256;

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
        $delimiter = self::detectFromPath($path);

        return $reader->setDelimiter($delimiter)->setEscape(self::escapeCharacter($path, $delimiter));
    }

    /**
     * The skipped-row download writes RFC 4180 quotes, and some exports quote every field.
     * Older files escape a quote with a backslash. When those readings differ, keep the one that rewrites to this file.
     */
    private static function escapeCharacter(string $path, string $delimiter): string
    {
        try {
            if (!self::readingsDiffer($path, $delimiter)) {
                return '\\';
            }
            foreach ([Quoting::Minimal, Quoting::All] as $quoting) {
                if (self::matchesRfcEncoding($path, $delimiter, $quoting)) {
                    return '';
                }
            }
        } catch (Throwable) {
            return '\\';
        }

        return '\\';
    }

    /**
     * Streams the legacy backslash and RFC 4180 parses side-by-side without holding all records in memory.
     */
    private static function readingsDiffer(string $path, string $delimiter): bool
    {
        $backslash = Reader::fromPath($path)->setDelimiter($delimiter)->setEscape('\\')->getRecords();
        $rfc = Reader::fromPath($path)->setDelimiter($delimiter)->setEscape('')->getRecords();

        $backslash->rewind();
        $rfc->rewind();
        while ($backslash->valid() && $rfc->valid()) {
            if ($backslash->current() !== $rfc->current()) {
                return true;
            }
            $backslash->next();
            $rfc->next();
        }

        return $backslash->valid() || $rfc->valid();
    }

    /**
     * Checks in streaming mode whether re-encoding the RFC 4180 parse matches the file
     * (ignoring an optional UTF-8 BOM, CRLF vs LF line endings, and trailing newlines).
     */
    private static function matchesRfcEncoding(string $path, string $delimiter, Quoting $quoting): bool
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        try {
            $bom = fread($handle, 3);
            $buf = ($bom === false || $bom === "\xEF\xBB\xBF") ? '' : $bom;
            $carryCr = false;
            if (str_ends_with($buf, "\r")) {
                $carryCr = true;
                $buf = substr($buf, 0, -1);
            }
            $buf = str_replace("\r\n", "\n", $buf);
            $fileEof = feof($handle);

            $fillBuffer = static function (int $needed) use ($handle, &$buf, &$carryCr, &$fileEof): void {
                while (strlen($buf) < $needed && !$fileEof) {
                    $chunk = fread($handle, self::READ_CHUNK_SIZE);
                    if ($chunk === false || $chunk === '') {
                        $fileEof = true;
                        break;
                    }
                    if ($carryCr) {
                        $chunk = "\r" . $chunk;
                        $carryCr = false;
                    }
                    if (str_ends_with($chunk, "\r")) {
                        $carryCr = true;
                        $chunk = substr($chunk, 0, -1);
                    }
                    $buf .= str_replace("\r\n", "\n", $chunk);
                    if (feof($handle)) {
                        $fileEof = true;
                    }
                }
                if ($fileEof && $carryCr) {
                    $buf .= "\r";
                    $carryCr = false;
                }
            };

            $encodedOnlyTrailingNewlines = false;
            $compareChunk = static function (string $encoded) use (&$buf, &$encodedOnlyTrailingNewlines, $fillBuffer): bool {
                if ($encoded === '') {
                    return true;
                }
                if ($encodedOnlyTrailingNewlines) {
                    return trim($encoded, "\n") === '';
                }
                $len = strlen($encoded);
                $fillBuffer($len);
                $avail = strlen($buf);
                $common = min($len, $avail);
                if (substr($buf, 0, $common) !== substr($encoded, 0, $common)) {
                    return false;
                }
                $buf = substr($buf, $common);
                if ($common < $len) {
                    if (trim(substr($encoded, $common), "\n") !== '') {
                        return false;
                    }
                    $encodedOnlyTrailingNewlines = true;
                }

                return true;
            };

            $reader = Reader::fromPath($path)->setDelimiter($delimiter)->setEscape('');
            $batch = [];
            foreach ($reader->getRecords() as $record) {
                $batch[] = $record;
                if (count($batch) >= self::ENCODE_BATCH_SIZE) {
                    if (!$compareChunk(self::encodeRecords($batch, $delimiter, $quoting))) {
                        return false;
                    }
                    $batch = [];
                }
            }
            if ($batch !== [] && !$compareChunk(self::encodeRecords($batch, $delimiter, $quoting))) {
                return false;
            }

            if (trim($buf, "\n") !== '') {
                return false;
            }
            $buf = '';
            while (!$fileEof) {
                $fillBuffer(self::READ_CHUNK_SIZE);
                if (trim($buf, "\n") !== '') {
                    return false;
                }
                $buf = '';
            }

            return true;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param list<array<int|string, ?string>> $records
     */
    private static function encodeRecords(array $records, string $delimiter, Quoting $quoting): string
    {
        $writer = Writer::fromString();
        $writer->setDelimiter($delimiter)->setEscape('')->setQuoting($quoting)->insertAll($records);

        return str_replace("\r\n", "\n", $writer->toString());
    }
}
