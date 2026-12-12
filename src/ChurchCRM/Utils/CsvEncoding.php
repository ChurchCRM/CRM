<?php

namespace ChurchCRM\Utils;

use InvalidArgumentException;

class CsvEncoding
{
    /**
     * Returns the CSV content as UTF-8 without a BOM. UTF-16 files (BOM) and
     * files that are not valid UTF-8 (Excel "CSV" on Windows saves
     * Windows-1252) are converted. Binary content is refused.
     *
     * @throws InvalidArgumentException when the content cannot be read as text
     */
    public static function toUtf8(string $content): string
    {
        if (str_starts_with($content, "\xFF\xFE") || str_starts_with($content, "\xFE\xFF")) {
            $converted = mb_convert_encoding(substr($content, 2), 'UTF-8', str_starts_with($content, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');

            return self::stripBom($converted);
        }

        if (str_contains($content, "\0")) {
            throw new InvalidArgumentException(self::refusalMessage());
        }

        $content = self::stripBom($content);
        if (mb_check_encoding($content, 'UTF-8')) {
            return $content;
        }

        // Windows-1252 defines 0x81, 0x8D, 0x8F, 0x90 and 0x9D as unused; a file using them is not text we can trust.
        if (preg_match('/[\x81\x8D\x8F\x90\x9D]/', $content) === 1) {
            throw new InvalidArgumentException(self::refusalMessage());
        }

        return mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }

    public static function refusalMessage(): string
    {
        return gettext('This file is not a UTF-8 CSV. In Excel, choose File > Save As and pick "CSV UTF-8 (Comma delimited)", then upload it again.');
    }

    private static function stripBom(string $content): string
    {
        return str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
    }
}
