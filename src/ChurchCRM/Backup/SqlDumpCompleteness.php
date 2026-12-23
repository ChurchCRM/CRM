<?php

namespace ChurchCRM\Backup;

/**
 * Reads a whole SQL dump before a restore changes the database, and refuses one that
 * stops early.
 *
 * - Any dump must close what it opens: a file that ends inside a quoted string, a quoted
 *   name or a block comment was cut off.
 * - A dump whose header names mysqldump (ChurchCRM's own backups, mysqldump, mariadb-dump)
 *   must end with the "-- Dump completed" line those tools write last.
 * - A phpMyAdmin export must end with the line that closes what its header opened: the
 *   restore of the saved connection collation, or COMMIT after START TRANSACTION.
 * - ChurchInfo 1.x dumps have no header and no last line of their own, so only the first rule applies.
 *
 * A version comment (slash, star, bang, version) runs on the server, so its text is read as statements.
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
            $openAtEnd = self::scan($handle);
            if ($openAtEnd !== self::NORMAL && $openAtEnd !== self::LINE_COMMENT) {
                throw new IncompleteBackupException('The dump ends inside a ' . $openAtEnd . ': ' . $path);
            }
            if (self::hasMysqldumpHeader($handle) && !str_starts_with(self::lastLine($handle), '-- Dump completed')) {
                throw new IncompleteBackupException('The mysqldump file has no "-- Dump completed" footer: ' . $path);
            }
            $closing = self::phpMyAdminClosing($handle);
            if ($closing !== null && !str_contains(self::lastLine($handle), $closing)) {
                throw new IncompleteBackupException('The phpMyAdmin export does not end with ' . $closing . ': ' . $path);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * A dump must not drop the database a restore keeps the live schema in, leave it for
     * another one, or name the crmrb_ objects that record the live schema.
     *
     * @throws RestoreReservedNameException
     * @throws RestoreDatabaseStatementException
     */
    public static function assertSafeToImport(string $path, string $database): void
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new IncompleteBackupException('Unable to read ' . $path);
        }

        try {
            $statements = new SqlDumpStatements($database);
            self::scan($handle, $statements);
            $statements->assertSafe($path);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Scan the file and return the lexical state it ends in.
     *
     * @param resource $handle
     */
    private static function scan($handle, ?SqlDumpStatements $statements = null): string
    {
        $state = self::NORMAL;
        $inVersionComment = false;
        $buffer = '';
        do {
            $chunk = fread($handle, self::CHUNK_BYTES);
            if ($chunk === false) {
                throw new IncompleteBackupException('Unable to read the dump');
            }
            $atEnd = $chunk === '';
            $buffer .= $chunk;
            $length = strlen($buffer);
            // Three bytes of lookahead ("/*M!" opens a version comment); keep them for the next chunk.
            $limit = $atEnd ? $length : $length - 3;
            $i = 0;
            while ($i < $limit) {
                switch ($state) {
                    case self::NORMAL:
                        $span = strcspn($buffer, $inVersionComment ? "'\"`#-/*" : "'\"`#-/", $i, $limit - $i);
                        $statements?->code(substr($buffer, $i, $span));
                        $i += $span;
                        if ($i >= $limit) {
                            break;
                        }
                        $char = $buffer[$i];
                        $next = $buffer[$i + 1] ?? '';
                        $versionMarker = match (true) {
                            $char !== '/' || $next !== '*' => 0,
                            ($buffer[$i + 2] ?? '') === '!' => 3,
                            ($buffer[$i + 2] ?? '') === 'M' && ($buffer[$i + 3] ?? '') === '!' => 4,
                            default => 0,
                        };
                        if ($char === "'") {
                            $state = self::SINGLE_QUOTE;
                            $statements?->value();
                        } elseif ($char === '"') {
                            $state = self::DOUBLE_QUOTE;
                        } elseif ($char === '`') {
                            $state = self::BACKTICK;
                        } elseif ($char === '#') {
                            $state = self::LINE_COMMENT;
                            $statements?->gap();
                        } elseif ($char === '-' && $next === '-' && ctype_space($buffer[$i + 2] ?? ' ')) {
                            $state = self::LINE_COMMENT;
                            $statements?->gap();
                            $i++;
                        } elseif ($versionMarker > 0) {
                            $inVersionComment = true;
                            $statements?->versionComment();
                            $i += $versionMarker - 1;
                        } elseif ($char === '/' && $next === '*') {
                            $state = self::BLOCK_COMMENT;
                            $statements?->gap();
                            $i++;
                        } elseif ($inVersionComment && $char === '*' && $next === '/') {
                            $inVersionComment = false;
                            $statements?->gap();
                            $i++;
                        } else {
                            $statements?->code($char);
                        }
                        $i++;
                        break;
                    case self::SINGLE_QUOTE:
                    case self::DOUBLE_QUOTE:
                        $quote = $state === self::SINGLE_QUOTE ? "'" : '"';
                        $span = strcspn($buffer, $quote . '\\', $i, $limit - $i);
                        if ($state === self::DOUBLE_QUOTE) {
                            // ANSI_QUOTES makes a double-quoted string a name.
                            $statements?->name(substr($buffer, $i, $span));
                        }
                        $i += $span;
                        if ($i >= $limit) {
                            break;
                        }
                        if ($buffer[$i] === '\\') {
                            // The escaped byte is skipped; a doubled quote closes and reopens.
                            $i += 2;
                        } else {
                            if ($state === self::DOUBLE_QUOTE) {
                                $statements?->endName();
                            }
                            $state = self::NORMAL;
                            $i++;
                        }
                        break;
                    case self::BACKTICK:
                        $span = strcspn($buffer, '`', $i, $limit - $i);
                        $statements?->name(substr($buffer, $i, $span));
                        $i += $span;
                        if ($i < $limit) {
                            $statements?->endName();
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

        return $state === self::NORMAL && $inVersionComment ? self::BLOCK_COMMENT : $state;
    }

    /**
     * True when the leading comment block names mysqldump, mysqldump-php or mariadb-dump.
     * ChurchCRM's demo dumps put their own comment lines above that header, and mariadb-dump
     * opens with its "enable the sandbox mode" line.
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
            if ($line === '' || str_starts_with($line, '/*M!999999')) {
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
    private static function lastLine($handle): string
    {
        $size = fstat($handle)['size'] ?? 0;
        fseek($handle, -min($size, self::TAIL_BYTES), SEEK_END);
        $tail = rtrim((string) fread($handle, self::TAIL_BYTES));

        return trim(substr($tail, (int) strrpos("\n" . $tail, "\n")));
    }

    /**
     * The last line a phpMyAdmin export writes, from what its header opened; null for any other dump.
     *
     * @param resource $handle
     */
    private static function phpMyAdminClosing($handle): ?string
    {
        rewind($handle);
        $head = preg_replace('/^\xEF\xBB\xBF/', '', (string) fread($handle, self::HEAD_BYTES));
        if (!preg_match('/^\s*-- phpMyAdmin SQL Dump\b/', $head)) {
            return null;
        }
        if (str_contains($head, 'SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION')) {
            return 'SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION';
        }
        if (preg_match('/^START TRANSACTION;\s*$/m', $head)) {
            return 'COMMIT;';
        }

        return null;
    }
}
