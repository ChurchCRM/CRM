<?php

namespace ChurchCRM\Utils;

// Sourced from http://stackoverflow.com/questions/147821/loading-sql-files-from-within-php
class SQLUtils
{
    /**
     * Import SQL from file.
     *
     * @param string $fileName path to sql file
     */
    public static function sqlImport(string $fileName, $connection, bool $disableForeignKeyChecks = false): void
    {
        $delimiter = ';';
        $fileHandle = fopen($fileName, 'r');
        $isFirstRow = true;
        $isMultiLineComment = false;
        $sql = '';

        if (!$fileHandle) {
            throw new \Exception(gettext('Unable to open file') . ': ' . $fileName);
        }

        if ($disableForeignKeyChecks) {
            self::query('SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0', $connection);
        }

        try {
            while (!feof($fileHandle)) {
                $row = fgets($fileHandle);

                // remove BOM for utf-8 encoded file
                if ($isFirstRow) {
                    $row = preg_replace('/^\x{EF}\x{BB}\x{BF}/', '', $row);
                    $isFirstRow = false;
                }

                // 1. ignore empty string and comment row
                if (trim($row) === '' || preg_match('/^\s*(#|--\s)/sUi', $row)) {
                    continue;
                }

                // 2. clear comments
                $row = trim(self::clearSQL($row, $isMultiLineComment));

                // 3. parse delimiter row
                if (preg_match('/^DELIMITER\s+[^ ]+/sUi', $row)) {
                    $delimiter = preg_replace('/^DELIMITER\s+([^ ]+)$/sUi', '$1', $row);
                    if (strpbrk($delimiter, '\'"`\\') !== false) {
                        throw new SQLImportException($row, 'A delimiter with a quote or backslash cannot be told apart from a value.');
                    }
                    continue;
                }

                // 4. separate sql queries by delimiter
                $offset = 0;
                while (strpos($row, (string) $delimiter, $offset) !== false) {
                    $delimiterOffset = strpos($row, (string) $delimiter, $offset);
                    if (self::isQuoted($delimiterOffset, $row)) {
                        $offset = $delimiterOffset + strlen($delimiter);
                    } else {
                        $sql = trim($sql . ' ' . trim(mb_substr($row, 0, $delimiterOffset)));
                        // A MariaDB 11 dump ends some lines with a stripped comment and its delimiter.
                        if ($sql !== '') {
                            self::query($sql, $connection);
                            self::assertBackslashEscapes($sql, $connection);
                        }
                        $row = mb_substr($row, $delimiterOffset + strlen($delimiter));
                        $offset = 0;
                        $sql = '';
                    }
                }
                $sql = trim($sql . ' ' . $row);
            }
            if (strlen($sql) > 0) {
                self::query($sql, $connection);
                self::assertBackslashEscapes($sql, $connection);
            }
        } finally {
            if ($disableForeignKeyChecks) {
                self::query('SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS', $connection);
            }
            fclose($fileHandle);
        }
    }

    /**
     * The splitter reads a backslash in a quoted value as an escape, so the server must too:
     * under NO_BACKSLASH_ESCAPES 'a\'; DROP ...; \'' would run the DROP it read as a value.
     */
    private static function assertBackslashEscapes(string $sql, $connection): void
    {
        if (stripos($sql, 'sql_mode') === false) {
            return;
        }
        $mode = (string) $connection->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        if (stripos($mode, 'NO_BACKSLASH_ESCAPES') !== false) {
            throw new SQLImportException($sql, 'The file turns off backslash escapes, which the importer reads values with.');
        }
    }

    /**
     * Remove comments from sql.
     *
     * @param bool $isMultiComment is multicomment line
     *
     * @return string
     */
    private static function clearSQL($sql, &$isMultiComment)
    {
        if ($isMultiComment) {
            if (preg_match('#\*/#sUi', $sql)) {
                $sql = preg_replace('#^.*\*/\s*#sUi', '', $sql);
                $isMultiComment = false;
            } else {
                $sql = '';
            }
            if (trim($sql) === '') {
                return $sql;
            }
        }

        $offset = 0;
        while (preg_match('{--\s|#|/\*[^!]}sUi', $sql, $matched, PREG_OFFSET_CAPTURE, $offset)) {
            [$comment, $foundOn] = $matched[0];
            if (self::isQuoted($foundOn, $sql)) {
                $offset = $foundOn + strlen($comment);
            } else {
                if (mb_substr($comment, 0, 2) == '/*') {
                    $closedOn = strpos($sql, '*/', $foundOn);
                    if ($closedOn !== false) {
                        // The server reads a comment as a space: cr/**/mrb is two words.
                        $sql = mb_substr($sql, 0, $foundOn) . ' ' . mb_substr($sql, $closedOn + 2);
                    } else {
                        $sql = mb_substr($sql, 0, $foundOn);
                        $isMultiComment = true;
                    }
                } else {
                    $sql = mb_substr($sql, 0, $foundOn);
                    break;
                }
            }
        }

        return $sql;
    }

    /**
     * Check if "offset" position is quoted.
     */
    private static function isQuoted(int $offset, string $text): bool
    {
        if ($offset > strlen($text)) {
            $offset = strlen($text);
        }

        $isQuoted = false;
        for ($i = 0; $i < $offset; $i++) {
            if ($text[$i] === "'") {
                $isQuoted = !$isQuoted;
            }
            if ($text[$i] == '\\' && $isQuoted) {
                $i++;
            }
        }

        return $isQuoted;
    }

    private static function query(string $sql, $connection): void
    {
        if (preg_match("/DEFINER\s*=.*@.*/", $sql)) {
            return;
        }
        try {
            $result = $connection->query($sql);
        } catch (\PDOException $e) {
            throw new SQLImportException($sql, $e->getMessage(), $e);
        }
        if ($result === false) {
            throw new SQLImportException($sql, (string) ($connection->errorInfo()[2] ?? ''));
        }
    }
}
