<?php

namespace ChurchCRM\Utils;

use InvalidArgumentException;
use SplFileObject;

class CsvEncoding
{
    public static function assertUtf8(string $path): void
    {
        $file = new SplFileObject($path, 'rb');
        // A newline cannot split a UTF-8 character. League CSV handles the BOM when parsing.
        while (!$file->eof()) {
            $line = $file->fgets();
            if (!mb_check_encoding($line, 'UTF-8') || str_contains($line, "\0")) {
                throw new InvalidArgumentException(gettext('This file is not a UTF-8 CSV. In Excel, choose File > Save As and pick "CSV UTF-8 (Comma delimited)", then upload it again.'));
            }
        }
    }
}
