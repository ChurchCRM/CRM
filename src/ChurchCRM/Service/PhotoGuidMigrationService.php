<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\Photo;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\ImageSupportUtils;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Moves recoverable Person and Family photos to their records' GUID names and reports
 * orphaned or conflicting legacy files in the app log.
 *
 * Reads ids and GUIDs with plain SQL so it runs inside a database upgrade, before the ORM
 * classes match the schema.
 */
class PhotoGuidMigrationService
{
    private const TABLES = [
        'Person' => ['table' => 'person_per', 'id' => 'per_ID', 'guid' => 'per_Guid'],
        'Family' => ['table' => 'family_fam', 'id' => 'fam_ID', 'guid' => 'fam_Guid'],
    ];

    /**
     * Whether this database has the GUID columns the photo names come from (#12117).
     */
    public static function hasGuidColumns(ConnectionInterface $connection): bool
    {
        $statement = $connection->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        foreach (self::TABLES as $columns) {
            $statement->execute([$columns['table'], $columns['guid']]);
            $found = (int) $statement->fetchColumn();
            $statement->closeCursor();
            if ($found === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Migrate recoverable legacy photos and log a summary.
     *
     * @return array{migrated: int, alreadyMigrated: int, skipped: int, failed: int, orphaned: int}
     */
    public static function run(ConnectionInterface $connection): array
    {
        $logger = LoggerUtils::getAppLogger();
        $summary = ['migrated' => 0, 'alreadyMigrated' => 0, 'skipped' => 0, 'failed' => 0, 'orphaned' => 0];

        foreach (self::TABLES as $type => $columns) {
            $directory = SystemURLs::getImagesRoot() . '/' . $type;
            $extensionsByStem = self::photoExtensionsByStem($directory);

            $records = $connection->query(
                "SELECT `{$columns['id']}` AS id, `{$columns['guid']}` AS guid FROM `{$columns['table']}`"
            );
            while (($record = $records->fetch(\PDO::FETCH_ASSOC)) !== false) {
                $id = (int) $record['id'];
                $guid = is_string($record['guid']) ? $record['guid'] : null;
                $legacyExtensions = $extensionsByStem[$id] ?? [];
                unset($extensionsByStem[$id]);

                $hasGuidFile = $guid !== null && isset($extensionsByStem[$guid]);
                if ($legacyExtensions === [] && !$hasGuidFile) {
                    $summary['skipped']++;
                    $logger->debug('Photo GUID migration skipped a record with no photo file', ['type' => $type, 'id' => $id]);
                    continue;
                }
                if (!Photo::isGuid($guid)) {
                    $summary['skipped']++;
                    $logger->warning('Photo GUID migration skipped a photo: the record has no valid GUID', ['type' => $type, 'id' => $id]);
                    continue;
                }

                if ($legacyExtensions === []) {
                    $summary['alreadyMigrated']++;
                    continue;
                }

                // The lowercase name takes precedence if two extensions normalize to the same name.
                usort($legacyExtensions, static fn (string $a, string $b): int =>
                    (strtolower($a) !== $a) <=> (strtolower($b) !== $b));
                $photo = new Photo($type, $id, $guid);
                foreach ($legacyExtensions as $extension) {
                    $context = ['file' => "Images/$type/$id.$extension"];
                    switch ($photo->adoptLegacyFile($extension)) {
                        case Photo::RENAME_MIGRATED:
                            $summary['migrated']++;
                            $logger->debug('Photo GUID migration renamed a photo', $context);
                            break;
                        case Photo::RENAME_ALREADY_MIGRATED:
                            $summary['alreadyMigrated']++;
                            break;
                        case Photo::RENAME_FAILED:
                            $summary['failed']++;
                            $logger->warning('Photo GUID migration could not verify or move a photo; left in place', $context);
                            break;
                        default:
                            $summary['skipped']++;
                            $logger->info('Photo GUID migration skipped a photo whose file is missing', $context);
                            break;
                    }
                }
            }
            $records->close();

            foreach ($extensionsByStem as $stem => $extensions) {
                if (!ctype_digit((string) $stem)) {
                    continue;
                }
                foreach ($extensions as $extension) {
                    $summary['orphaned']++;
                    $logger->warning('Photo GUID migration found a legacy photo with no matching record; left in place', [
                        'file' => "Images/$type/$stem.$extension",
                    ]);
                }
            }
        }

        $logger->info('Photo GUID migration summary', $summary);

        return $summary;
    }

    /**
     * After a restore, rename the restored photos when the restored database already has GUIDs.
     * An older database gets them from the upgrade that runs next, which renames the photos then.
     */
    public static function runAfterRestore(ConnectionInterface $connection): void
    {
        $logger = LoggerUtils::getAppLogger();
        try {
            if (!self::hasGuidColumns($connection)) {
                $logger->info('Photo GUID migration deferred: the restored database is upgraded first, and the upgrade renames the photos');

                return;
            }
            self::run($connection);
        } catch (\Throwable $e) {
            $logger->warning('Photo GUID migration after restore failed: ' . $e->getMessage(), ['exception' => $e]);
        }
    }

    /**
     * @return array<int|string, list<string>>
     */
    private static function photoExtensionsByStem(string $directory): array
    {
        $extensionsByStem = [];
        $entries = is_dir($directory) ? scandir($directory) : false;
        foreach ($entries ?: [] as $entry) {
            $extension = pathinfo($entry, PATHINFO_EXTENSION);
            if (!ImageSupportUtils::isAllowedExtension($extension) || !is_file($directory . '/' . $entry)) {
                continue;
            }
            $extensionsByStem[pathinfo($entry, PATHINFO_FILENAME)][] = $extension;
        }

        return $extensionsByStem;
    }
}
