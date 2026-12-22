<?php

namespace ChurchCRM\Backup;

/**
 * Reads a whole SQL dump before a restore changes the database, and refuses one that
 * stops early.
 *
 * - Any dump must close what it opens: a file that ends inside a quoted string, a quoted
 *   name or a block comment was cut off.
 * - A dump whose header names mysqldump (ChurchCRM's own backups, mysqldump, mariadb-dump)
 *   must end with the "-- Dump completed" line those tools write last. phpMyAdmin and
 *   ChurchInfo 1.x dumps have no such header and no footer, so only the first rule applies.
 *
 * The file is read in fixed-size chunks, so memory use does not grow with its size.
 */
final class SqlDumpCompleteness
{
    private const int CHUNK_BYTES = 1048576;
    private const int HEAD_BYTES = 65536;
    private const int TAIL_BYTES = 4096;

    private const string NORMAL = 'statement';
    private const string SINGLE_QUOTE = 'quoted string';
    private const string DOUBLE_QUOTE = 'double-quoted string';
    private const string BACKTICK = 'quoted name';
    private const string LINE_COMMENT = 'line comment';
    private const string BLOCK_COMMENT = 'block comment';

    /**
     * @throws IncompleteBackupException when the dump was cut off
     */
    public static function assertComplete(string $path): void
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new IncompleteBackupException('Unable to read ' . $path);
        }

        try {
            $openAtEnd = self::stateAtEnd($handle);
            if ($openAtEnd !== self::NORMAL && $openAtEnd !== self::LINE_COMMENT) {
                throw new IncompleteBackupException('The dump ends inside a ' . $openAtEnd . ': ' . $path);
            }
            if (self::hasMysqldumpHeader($handle) && !self::hasDumpCompletedFooter($handle)) {
                throw new IncompleteBackupException('The mysqldump file has no "-- Dump completed" footer: ' . $path);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * A dump that names crmrb_ objects could rewrite the record a restore keeps of the live schema.
     *
     * @throws RestoreReservedNameException
     */
    public static function assertNoReservedNames(string $path): void
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new IncompleteBackupException('Unable to read ' . $path);
        }

        try {
            $overlap = strlen(LiveSchemaSetAside::PREFIX) - 1;
            $carry = '';
            while (($chunk = fread($handle, self::CHUNK_BYTES)) !== false && $chunk !== '') {
                if (stripos($carry . $chunk, LiveSchemaSetAside::PREFIX) !== false) {
                    throw new RestoreReservedNameException('The dump names crmrb_ objects: ' . $path);
                }
                $carry = substr($carry . $chunk, -$overlap);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Scan the file and return the lexical state it ends in.
     *
     * @param resource $handle
     */
    private static function stateAtEnd($handle): string
    {
        $state = self::NORMAL;
        $buffer = '';
        do {
            $chunk = fread($handle, self::CHUNK_BYTES);
            if ($chunk === false) {
                throw new IncompleteBackupException('Unable to read the dump');
            }
            $atEnd = $chunk === '';
            $buffer .= $chunk;
            $length = strlen($buffer);
            // Two bytes of lookahead ("-- " opens a comment); keep them for the next chunk.
            $limit = $atEnd ? $length : $length - 2;
            $i = 0;
            while ($i < $limit) {
                switch ($state) {
                    case self::NORMAL:
                        $i += strcspn($buffer, "'\"`#-/", $i, $limit - $i);
                        if ($i >= $limit) {
                            break;
                        }
                        $char = $buffer[$i];
                        $next = $buffer[$i + 1] ?? '';
                        if ($char === "'") {
                            $state = self::SINGLE_QUOTE;
                        } elseif ($char === '"') {
                            $state = self::DOUBLE_QUOTE;
                        } elseif ($char === '`') {
                            $state = self::BACKTICK;
                        } elseif ($char === '#') {
                            $state = self::LINE_COMMENT;
                        } elseif ($char === '-' && $next === '-' && ctype_space($buffer[$i + 2] ?? ' ')) {
                            $state = self::LINE_COMMENT;
                            $i++;
                        } elseif ($char === '/' && $next === '*') {
                            $state = self::BLOCK_COMMENT;
                            $i++;
                        }
                        $i++;
                        break;
                    case self::SINGLE_QUOTE:
                    case self::DOUBLE_QUOTE:
                        $quote = $state === self::SINGLE_QUOTE ? "'" : '"';
                        $i += strcspn($buffer, $quote . '\\', $i, $limit - $i);
                        if ($i >= $limit) {
                            break;
                        }
                        if ($buffer[$i] === '\\') {
                            // The escaped byte is skipped; a doubled quote closes and reopens.
                            $i += 2;
                        } else {
                            $state = self::NORMAL;
                            $i++;
                        }
                        break;
                    case self::BACKTICK:
                        $i += strcspn($buffer, '`', $i, $limit - $i);
                        if ($i < $limit) {
                            $state = self::NORMAL;
                            $i++;
                        }
                        break;
                    case self::LINE_COMMENT:
                        $i += strcspn($buffer, "\n", $i, $limit - $i);
                        if ($i < $limit) {
                            $state = self::NORMAL;
                            $i++;
                        }
                        break;
                    case self::BLOCK_COMMENT:
                        $close = strpos($buffer, '*/', $i);
                        if ($close === false) {
                            // A trailing "*" may be closed by the next chunk.
                            $i = $atEnd ? $length : max($i, $length - 1);
                            break 2;
                        }
                        $state = self::NORMAL;
                        $i = $close + 2;
                        break;
                }
            }
            $buffer = (string) substr($buffer, min($i, $length));
        } while (!$atEnd);

        return $state;
    }

    /**
     * True when the leading comment block names mysqldump, mysqldump-php or mariadb-dump.
     * ChurchCRM's demo dumps put their own comment lines above that header.
     *
     * @param resource $handle
     */
    private static function hasMysqldumpHeader($handle): bool
    {
        rewind($handle);
        $head = (string) fread($handle, self::HEAD_BYTES);
        $head = preg_replace('/^\xEF\xBB\xBF/', '', $head);
        foreach (preg_split('/\r?\n/', $head) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!str_starts_with($line, '--') && !str_starts_with($line, '#')) {
                return false;
            }
            if (preg_match('/^--\s*(?:mysqldump-php\b|MySQL dump\b|MariaDB dump\b)/i', $line)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param resource $handle
     */
    private static function hasDumpCompletedFooter($handle): bool
    {
        $size = fstat($handle)['size'] ?? 0;
        fseek($handle, -min($size, self::TAIL_BYTES), SEEK_END);
        $tail = rtrim((string) fread($handle, self::TAIL_BYTES));
        $lastLine = substr($tail, (int) strrpos("\n" . $tail, "\n"));

        return str_starts_with(trim($lastLine), '-- Dump completed');
    }
}
