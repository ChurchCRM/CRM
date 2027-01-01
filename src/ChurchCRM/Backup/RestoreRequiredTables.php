<?php

namespace ChurchCRM\Backup;

use ChurchCRM\dto\SystemURLs;

/**
 * The tables a restored database needs: every table a fresh install creates, less those the
 * upgrade from the backup's version creates on the next page load. A rename creates its target
 * only when the source is there. A database that never had a table cannot back it up, so tables
 * the replaced database lacks are not required either.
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
        $afterUpgrade = self::afterUpgradeFrom($backupVersion, array_flip(array_map(strtolower(...), $present)));
        $hadBefore = array_flip(array_map(strtolower(...), $replaced));

        return array_values(array_filter(
            array_unique(array_column(self::tableStatements(self::read('/mysql/install/Install.sql')), 'table')),
            static fn (string $table): bool => !isset($afterUpgrade[$table]) && isset($hadBefore[$table]),
        ));
    }

    /**
     * Walks upgrade.json in order, as the upgrader does.
     *
     * @param array<string, int> $tables lowercase table names as keys
     *
     * @return array<string, int> the tables after the upgrade's CREATE and RENAME TABLE statements
     */
    private static function afterUpgradeFrom(string $version, array $tables): array
    {
        foreach (json_decode(self::read('/mysql/upgrade.json'), true, 512, JSON_THROW_ON_ERROR) as $step) {
            if (!in_array($version, $step['versions'], true)) {
                continue;
            }
            foreach ($step['scripts'] as $script) {
                foreach (self::tableStatements(self::read($script)) as ['table' => $table, 'from' => $from]) {
                    if ($from === null) {
                        $tables[$table] = 1;
                    } elseif (isset($tables[$from])) {
                        unset($tables[$from]);
                        $tables[$table] = 1;
                    }
                }
            }
            $version = $step['dbVersion'];
        }

        return $tables;
    }

    /**
     * @return list<array{table: string, from: ?string}> lowercase names, in order: a created table, or a rename's target and source
     */
    private static function tableStatements(string $sql): array
    {
        $code = preg_replace(['~/\*.*?\*/~s', '~(^|\n)\s*(--|#)[^\n]*~'], ['', '$1'], $sql);
        preg_match_all('~\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?|\bRENAME\s+TABLE\s+`?(\w+)`?\s+TO\s+`?(\w+)`?~i', (string) $code, $matches, PREG_SET_ORDER);

        return array_map(
            static fn (array $match): array => isset($match[3])
                ? ['table' => strtolower($match[3]), 'from' => strtolower($match[2])]
                : ['table' => strtolower($match[1]), 'from' => null],
            $matches,
        );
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
