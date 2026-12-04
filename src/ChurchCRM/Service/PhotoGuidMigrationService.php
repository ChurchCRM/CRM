<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\Photo;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\ImageSupportUtils;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Renames every Person and Family photo still stored under its legacy {id}.ext name to its
 * record's {guid}.ext name (#12156), so no photo file is named by a sequential record number.
 *
 * Each rename goes through Photo::adoptGuidName(), the same copy, verify, then delete step a
 * photo request uses (#10195), so a failure leaves the photo on its legacy name, where the
 * legacy fallback still serves it. Running it again finishes a half-migrated install and
 * changes nothing on a migrated one.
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
     * Rename every legacy-named photo and log a summary.
     *
     * @return array{migrated: int, alreadyMigrated: int, skipped: int, failed: int, orphaned: int}
     */
    public static function run(ConnectionInterface $connection): array
    {
        $logger = LoggerUtils::getAppLogger();
        $summary = ['migrated' => 0, 'alreadyMigrated' => 0, 'skipped' => 0, 'failed' => 0, 'orphaned' => 0];

        foreach (self::TABLES as $type => $columns) {
            $directory = SystemURLs::getImagesRoot() . '/' . $type;
            $stems = self::photoStems($directory);
            $recordIds = [];

            $records = $connection->query(
                "SELECT `{$columns['id']}` AS id, `{$columns['guid']}` AS guid FROM `{$columns['table']}`"
            );
            while (($record = $records->fetch(\PDO::FETCH_ASSOC)) !== false) {
                $id = (int) $record['id'];
                $guid = is_string($record['guid']) ? $record['guid'] : null;
                $recordIds[$id] = true;

                $hasLegacyFile = isset($stems[(string) $id]);
                $hasGuidFile = $guid !== null && isset($stems[$guid]);
                if (!$hasLegacyFile && !$hasGuidFile) {
                    // No photo file under either name: nothing to move.
                    $summary['skipped']++;
                    $logger->debug('Photo GUID migration skipped a record with no photo file', ['type' => $type, 'id' => $id]);
                    continue;
                }
                if (!Photo::isGuid($guid)) {
                    $summary['skipped']++;
                    $logger->warning('Photo GUID migration skipped a photo: the record has no valid GUID', ['type' => $type, 'id' => $id]);
                    continue;
                }

                $outcome = (new Photo($type, $id, $guid))->adoptGuidName();
                switch ($outcome) {
                    case Photo::RENAME_MIGRATED:
                        $summary['migrated']++;
                        $logger->debug('Photo GUID migration renamed a photo', ['type' => $type, 'id' => $id]);
                        break;
                    case Photo::RENAME_ALREADY_MIGRATED:
                        $summary['alreadyMigrated']++;
                        break;
                    case Photo::RENAME_FAILED:
                        $summary['failed']++;
                        $logger->warning('Photo GUID migration could not rename a photo; it stays on its legacy name', ['type' => $type, 'id' => $id]);
                        break;
                    default:
                        // The file disappeared between the directory scan and the rename.
                        $summary['skipped']++;
                        $logger->info('Photo GUID migration skipped a photo whose file is missing', ['type' => $type, 'id' => $id, 'reason' => $outcome]);
                        break;
                }
            }
            $records->closeCursor();

            foreach (array_keys($stems) as $stem) {
                if (ctype_digit((string) $stem) && !isset($recordIds[(int) $stem])) {
                    // A legacy-named file with no record has no GUID to move to; leave it in place.
                    $summary['orphaned']++;
                    $logger->warning('Photo GUID migration found a legacy photo with no matching record; left in place', ['type' => $type, 'id' => (int) $stem]);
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
            // Photos left on legacy names still display through the legacy fallback.
            $logger->warning('Photo GUID migration after restore failed: ' . $e->getMessage(), ['exception' => $e]);
        }
    }

    /**
     * File name stems (the part before the extension) of the photos in one folder.
     *
     * @return array<string, true>
     */
    private static function photoStems(string $directory): array
    {
        $stems = [];
        $entries = is_dir($directory) ? scandir($directory) : false;
        foreach ($entries ?: [] as $entry) {
            $extension = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (!in_array($extension, ImageSupportUtils::ALLOWED_EXTENSIONS, true) || !is_file($directory . '/' . $entry)) {
                continue;
            }
            $stems[pathinfo($entry, PATHINFO_FILENAME)] = true;
        }

        return $stems;
    }
}
