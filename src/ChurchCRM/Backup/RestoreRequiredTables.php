<?php

namespace ChurchCRM\Backup;

use ChurchCRM\dto\SystemURLs;

/**
 * The tables a restored database needs: every table a fresh install creates, less those the
 * upgrade from the backup's version creates on the next page load. A database that never had
 * a table cannot back it up, so tables the replaced database lacks are not required either.
 */
final class RestoreRequiredTables
{
    /**
     * @param string[] $present tables in the restored database
     * @param string[] $replaced tables in the database the restore replaces
     *
     * @return string[] the required tables the restored database lacks, in Install.sql order
     */
    public static function missing(string $backupVersion, array $present, array $replaced): array
    {
        $have = array_flip(array_map('strtolower', $present));
        $hadBefore = array_flip(array_map('strtolower', $replaced));
        $createdByUpgrade = array_flip(self::createdByUpgradeFrom($backupVersion));

        return array_values(array_filter(
            self::createdBy(self::read('/mysql/install/Install.sql')),
            static fn (string $table): bool => !isset($have[$table]) && !isset($createdByUpgrade[$table]) && isset($hadBefore[$table]),
        ));
    }

    /**
     * Walks upgrade.json in order, as the upgrader does.
     *
     * @return string[]
     */
    private static function createdByUpgradeFrom(string $version): array
    {
        $tables = [];
        foreach (json_decode(self::read('/mysql/upgrade.json'), true, 512, JSON_THROW_ON_ERROR) as $step) {
            if (!in_array($version, $step['versions'], true)) {
                continue;
            }
            foreach ($step['scripts'] as $script) {
                $tables = [...$tables, ...self::createdBy(self::read($script))];
            }
            $version = $step['dbVersion'];
        }

        return $tables;
    }

    /**
     * @return string[] lowercase names of the tables the SQL creates or renames into place
     */
    private static function createdBy(string $sql): array
    {
        $code = preg_replace(['~/\*.*?\*/~s', '~(^|\n)\s*(--|#)[^\n]*~'], ['', '$1'], $sql);
        preg_match_all('~\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?|\bRENAME\s+TABLE\s+`?\w+`?\s+TO\s+`?(\w+)`?~i', (string) $code, $matches, PREG_SET_ORDER);

        return array_values(array_unique(array_map(static fn (array $match): string => strtolower($match[2] ?? '') ?: strtolower($match[1]), $matches)));
    }

    private static function read(string $path): string
    {
        $contents = file_get_contents(SystemURLs::getDocumentRoot() . $path);
        if ($contents === false) {
            throw new \RuntimeException('Cannot read ' . $path);
        }

        return $contents;
    }
}
