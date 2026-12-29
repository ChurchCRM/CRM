<?php

namespace ChurchCRM\Backup;

use ChurchCRM\Service\PhotoStorageService;
use ChurchCRM\Utils\ImageSupportUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\SchemaRebuildLock;
use ChurchCRM\Utils\SystemIdentity;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Propel;

/**
 * Keeps the live schema while a restore imports a backup into the same database.
 *
 * Every table and view moves to a crmrb_ name in one atomic RENAME TABLE, so the backup
 * imports into free names. Foreign keys, CHECK constraints and triggers keep names that are
 * unique across the database, so they are recorded, and dropped from the copies once nothing
 * live can write to them. A failed restore rebuilds them on the copies, triggers in their
 * recorded order and character set context, before one RENAME TABLE moves the copies back:
 * no live table is ever without them. The database's default character set and collation
 * are recorded too, and set back if the import changed them. The record is the crmrb__state
 * table in the same database: a request that dies part way leaves enough behind for the next
 * page load to finish the restore's decision.
 *
 * The record moves through these marks, each written before the step it allows:
 * - no 'ready' row: the list of objects is incomplete and nothing has moved yet;
 * - 'ready': objects may have moved, and the restore is undecided;
 * - 'upgrading': the restored database is in use while its schema upgrades over the next
 *   page loads; the copies stay until the upgrade reaches the running version, and come
 *   back if an upgrade file fails or stops part way;
 * - 'committed': the restored database is kept, and only the recorded copies are dropped.
 * Objects named crmrb_ are touched only through that record. Every method runs while the
 * caller holds SchemaRebuildLock.
 */
final class LiveSchemaSetAside
{
    public const string PREFIX = 'crmrb_';
    private const string STATE = 'crmrb__state';
    private const string PROBE = 'crmrb__probe';
    private const array PROBE_TABLES = [self::PROBE, self::PROBE . '_moved'];
    private const string PROBE_COMMENT = 'ChurchCRM restore privilege probe';
    private const string READY = 'ready';
    private const string UPGRADING = 'upgrading';
    private const string SWEEP_PHOTOS = 'sweep_photos';
    private const string HELD_IMAGE = 'held_image';
    private const string REPLACED_IMAGES = 'images';
    private const string PUTTING_BACK = 'putting_back';
    public const string HELD_FOLDER = '.crmrb_held';
    private const string COMMITTED = 'committed';
    private const string DEFAULTS = 'database';
    // A rollback reads a trigger's text in UTF-8 and sends it back in the character set it was created with.
    private const array ENCODINGS = ['utf8mb4' => 'UTF-8', 'utf8mb3' => 'UTF-8', 'utf8' => 'UTF-8', 'latin1' => 'Windows-1252', 'ascii' => 'ASCII'];

    private readonly string $database;

    private readonly bool $isMariaDb;

    private bool $recorded = false;

    /**
     * @param \PDO|\Propel\Runtime\Connection\ConnectionInterface $connection
     */
    private function __construct(private $connection)
    {
        $this->database = (string) $connection->query('SELECT DATABASE()')->fetchColumn();
        $this->isMariaDb = str_contains((string) $connection->query('SELECT VERSION()')->fetchColumn(), 'MariaDB');
    }

    /**
     * Move every live table and view aside.
     *
     * @throws RestorePrivilegeException when the database user cannot move tables; nothing changed
     * @throws RestoreReservedNameException when crmrb_ objects exist outside a restore; nothing changed
     * @throws RestoreRolledBackException when moving failed part way and the live schema was put back
     */
    public static function begin($connection): self
    {
        $setAside = new self($connection);
        $setAside->finishAbandoned();
        $leftByProbe = $setAside->probeLeftovers();
        // A live _state would be moved onto the record's own name, and _probe onto the probe's.
        $ownNames = array_map(strtolower(...), [self::STATE, ...self::PROBE_TABLES]);
        $reserved = array_filter(
            array_keys($setAside->allObjects()),
            static fn (string $name): bool => (self::isReserved($name) && !in_array($name, $leftByProbe, true))
                || in_array(strtolower(self::PREFIX . $name), $ownNames, true),
        );
        if ($reserved !== []) {
            throw new RestoreReservedNameException('Objects use the reserved crmrb_ prefix: ' . implode(', ', $reserved));
        }
        $setAside->probePrivileges();

        try {
            $objects = $setAside->liveObjects();
            $setAside->record($objects);
            if ($objects !== []) {
                $connection->exec('RENAME TABLE ' . implode(', ', array_map(
                    static fn (string $name): string => self::quote($name) . ' TO ' . self::quote(self::PREFIX . $name),
                    array_keys($objects),
                )));
            }
            $setAside->stripCopies();
        } catch (\Throwable $e) {
            $setAside->putBack();

            throw new RestoreRolledBackException('Could not set the live schema aside: ' . $e->getMessage(), 0, $e);
        }
        LoggerUtils::getAppLogger()->info('Live schema set aside for the restore', ['objects' => count($objects)]);

        return $setAside;
    }

    /**
     * Finish a restore that stopped part way: put the live schema back, or drop what a kept
     * restore left. A restore waiting on its upgrade is kept once the upgrade is done, and put
     * back once an upgrade file has failed or stopped. Skipped while another request holds the
     * rebuild lock: that request is still restoring or upgrading.
     *
     * @param bool $restoreUndone set to true when a restore that waited on its upgrade was put back
     *
     * @return bool true when the database can serve requests
     */
    public static function recoverAbandoned(bool &$restoreUndone = false): bool
    {
        $restoreUndone = false;
        if (!SchemaRebuildLock::acquire()) {
            return false;
        }
        try {
            $restoreUndone = (new self(Propel::getConnection()))->finishAbandoned();
        } finally {
            SchemaRebuildLock::release();
        }

        return true;
    }

    /**
     * The upgrade of a restored database failed: put the previous database back.
     *
     * @return bool true when the previous database is back; false when no restore was waiting on the upgrade
     */
    public static function putBackFailedUpgrade(): bool
    {
        if (!SchemaRebuildLock::acquire()) {
            return false;
        }
        try {
            $setAside = new self(Propel::getConnection());
            if (!$setAside->exists(self::STATE) || $setAside->stateRows([self::UPGRADING]) === [] || $setAside->stateRows([self::COMMITTED]) !== []) {
                return false;
            }
            $setAside->putBackAfterUpgrade();
        } finally {
            SchemaRebuildLock::release();
        }

        return true;
    }

    /**
     * The rule a dump is held to as well: any letter case, because names can be case-insensitive.
     */
    public static function isReserved(string $name): bool
    {
        return stripos($name, self::PREFIX) === 0;
    }

    /**
     * @param string[] $tableNames
     */
    public static function restoreRecorded(array $tableNames): bool
    {
        return in_array(self::STATE, $tableNames, true);
    }

    /**
     * The record, the copies it lists and the scratch tables a stopped privilege probe left,
     * which no backup includes.
     *
     * @param \PDO|\Propel\Runtime\Connection\ConnectionInterface $connection
     *
     * @return string[]
     */
    public static function recordedNames($connection): array
    {
        $setAside = new self($connection);
        if (!$setAside->exists(self::STATE)) {
            return $setAside->probeLeftovers();
        }

        return [self::STATE, ...$setAside->copyNames(), ...$setAside->probeLeftovers()];
    }

    /**
     * The restored database must let staff sign in before the live schema is discarded:
     * startup reads the schema version and settings, sign-in reads a user and that user's person.
     *
     * Every other table it needs must be there too, so a partial export is not kept.
     *
     * @return string the restored schema version
     *
     * @throws RestoreNewerBackupException when the backup comes from a newer ChurchCRM than $runningVersion
     * @throws RestoreMissingTablesException when the backup lacks tables that neither the upgrade creates nor the replaced database lacked
     */
    public function confirmRestored(string $runningVersion): string
    {
        $this->resetConnection('COMMIT');
        $users = (int) $this->connection->query('SELECT COUNT(*) FROM `user_usr` INNER JOIN `person_per` ON `per_ID` = `usr_per_ID`')->fetchColumn();
        $settings = (int) $this->connection->query('SELECT COUNT(*) FROM `config_cfg`')->fetchColumn();
        if ($users < 1) {
            throw new \RuntimeException('The restored database has no user account with a person');
        }
        if ($settings < 1) {
            throw new \RuntimeException('The restored database has no settings');
        }
        $version = $this->exists('version_ver') ? (string) $this->connection->query('SELECT `ver_version` FROM `version_ver` ORDER BY `ver_id` DESC LIMIT 1')->fetchColumn() : '';
        if ($version === '') {
            throw new \RuntimeException('The restored database has no schema version');
        }
        // An older schema upgrades on the next page load; a newer one only shows the version mismatch page.
        if (version_compare($version, $runningVersion, '>')) {
            throw new RestoreNewerBackupException($version, $runningVersion);
        }
        $missing = RestoreRequiredTables::missing(
            $version,
            $this->liveNamesOf('BASE TABLE'),
            array_column($this->stateRows(['table']), 'name'),
        );
        if ($missing !== []) {
            throw new RestoreMissingTablesException($missing);
        }

        return $version;
    }

    /**
     * Use the restored database while its schema upgrades over the next page loads, and keep
     * the previous one aside until the upgrade reaches the running version.
     *
     * @param bool $sweepPhotos remove photo files the restored people and families do not use, once the restore is kept
     */
    public function keepUntilUpgraded(string $restoredVersion, bool $sweepPhotos): void
    {
        $insert = $this->connection->prepare('INSERT INTO ' . self::quote(self::STATE) . ' (`kind`, `tbl`, `name`, `definition`) VALUES (?, \'\', \'\', ?)');
        if ($sweepPhotos) {
            $insert->execute([self::SWEEP_PHOTOS, '']);
        }
        $insert->execute([self::UPGRADING, $restoredVersion]);
        LoggerUtils::getAppLogger()->info('Restored database in use; the previous database stays aside until the upgrade finishes', ['from' => $restoredVersion]);
    }

    /**
     * The archive's images replace the live ones under $root: a put-back removes them before it returns the held images.
     */
    public function replacingImages(string $root): void
    {
        $this->connection->prepare('INSERT INTO ' . self::quote(self::STATE) . ' (`kind`, `tbl`, `name`, `definition`) VALUES (?, \'\', \'\', ?)')->execute([self::REPLACED_IMAGES, $root]);
    }

    /**
     * Move a live image into a held folder beside it, so a put-back can return it. A symlinked
     * file is held behind its link, on the disk it lives on.
     */
    public function holdImage(string $path): void
    {
        $original = realpath($path) ?: $path;
        $folder = dirname($original) . '/' . self::HELD_FOLDER;
        if (!is_dir($folder) && !mkdir($folder, 0755) && !is_dir($folder)) {
            throw new \RuntimeException('Could not create the held image folder');
        }
        $this->connection->prepare('INSERT INTO ' . self::quote(self::STATE) . ' (`kind`, `tbl`, `name`, `definition`) VALUES (?, \'\', \'\', ?)')->execute([self::HELD_IMAGE, $original]);
        if (!rename($original, $folder . '/' . basename($original))) {
            throw new \RuntimeException('Could not hold image ' . basename($original));
        }
    }

    /**
     * Keep the restored database: mark the record committed, then drop the recorded copies.
     */
    public function discard(): void
    {
        $this->mark(self::COMMITTED);
        $this->dropCommitted();
        LoggerUtils::getAppLogger()->info('Restored database kept; set-aside schema dropped');
    }

    /**
     * Drop whatever the import created, rebuild the copies' foreign keys, CHECK constraints
     * and triggers, and move the copies back. Safe to run again after it stops part way.
     *
     * @throws \RuntimeException when the record this restore wrote is gone, or the restore was already kept
     */
    public function putBack(): void
    {
        $this->resetConnection('ROLLBACK');
        if (!$this->exists(self::STATE)) {
            if ($this->recorded) {
                throw new \RuntimeException('The restore record ' . self::STATE . ' is missing');
            }

            return;
        }
        // A record from an earlier version has no context column; its triggers come back under the saved SQL mode only.
        $columns = $this->connection->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE `TABLE_SCHEMA` = ? AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?');
        $columns->execute([$this->database, self::STATE, 'context']);
        $context = (int) $columns->fetchColumn() === 1 ? '`context`' : 'NULL AS `context`';
        $rows = $this->connection->query("SELECT `kind`, `tbl`, `name`, `definition`, `sql_mode`, $context FROM " . self::quote(self::STATE) . ' ORDER BY `id`')->fetchAll(\PDO::FETCH_ASSOC);
        // A kept restore is only cleaned up: the imported database, its defaults included, stays.
        if (in_array(self::COMMITTED, array_column($rows, 'kind'), true)) {
            $this->dropCommitted();

            throw new \RuntimeException('The restore was already kept; the previous database is gone');
        }
        if (!in_array(self::READY, array_column($rows, 'kind'), true)) {
            $this->connection->exec('DROP TABLE ' . self::quote(self::STATE));

            return;
        }
        // From here the previous database comes back: a page load that finds this mark finishes the put-back.
        if (!in_array(self::PUTTING_BACK, array_column($rows, 'kind'), true)) {
            $this->mark(self::PUTTING_BACK);
        }
        $objects = array_values(array_filter($rows, static fn (array $row): bool => in_array($row['kind'], ['table', 'view'], true)));
        $putDefaultsBack = function () use ($rows): void {
            foreach ($rows as $row) {
                if ($row['kind'] === self::DEFAULTS) {
                    $this->setDefaults($row['name'], $row['definition']);
                }
            }
        };

        $this->connection->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            // No copies: nothing moved, or the copies are back with everything rebuilt.
            if ($objects !== [] && $this->exists(self::PREFIX . $objects[0]['name'])) {
                foreach ($this->liveNamesOf('VIEW') as $view) {
                    $this->connection->exec('DROP VIEW ' . self::quote($view));
                }
                foreach ($this->liveNamesOf('BASE TABLE') as $table) {
                    $this->connection->exec('DROP TABLE ' . self::quote($table));
                }
                $this->stripCopies();
                try {
                    $this->rebuildCopies($rows);
                } finally {
                    // A trigger replay changes the defaults; a failed one must not leave them changed.
                    $putDefaultsBack();
                }
                $this->connection->exec('RENAME TABLE ' . implode(', ', array_map(
                    static fn (array $row): string => self::quote(self::PREFIX . $row['name']) . ' TO ' . self::quote($row['name']),
                    $objects,
                )));
            }
            $putDefaultsBack();
            $this->putBackImages($rows);
            if (in_array(self::UPGRADING, array_column($rows, 'kind'), true)) {
                $this->adoptPreviousSystemId();
            }
            $this->connection->exec('DROP TABLE ' . self::quote(self::STATE));
        } finally {
            $this->connection->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
        LoggerUtils::getAppLogger()->warning('Restore did not complete; the previous database was put back');
    }

    /**
     * @return bool true when a restore that waited on its upgrade was put back
     */
    private function finishAbandoned(): bool
    {
        if (!$this->exists(self::STATE)) {
            return false;
        }
        if ($this->stateRows([self::COMMITTED]) !== []) {
            $this->dropCommitted();

            return false;
        }
        $upgrading = $this->stateRows([self::UPGRADING]);
        if ($this->stateRows([self::PUTTING_BACK]) !== []) {
            LoggerUtils::getAppLogger()->warning('Found a put-back that stopped part way; finishing it');
            $this->putBack();

            return $upgrading !== [];
        }
        if ($upgrading !== []) {
            return $this->settleUpgrade((string) $upgrading[0]['definition']);
        }
        LoggerUtils::getAppLogger()->warning('Found a restore that stopped part way; putting the previous database back');
        $this->putBack();

        return false;
    }

    /**
     * @return bool true when the restored database was put back
     */
    private function settleUpgrade(string $restoredVersion): bool
    {
        $version = $this->exists('version_ver') ? (string) $this->connection->query('SELECT `ver_version` FROM `version_ver` ORDER BY `ver_id` DESC LIMIT 1')->fetchColumn() : '';
        if ($version !== '' && version_compare($version, VersionUtils::getInstalledVersion(), '>=')) {
            $sweepPhotos = $this->stateRows([self::SWEEP_PHOTOS]) !== [];
            $this->discard();
            if ($sweepPhotos) {
                PhotoStorageService::removeUnreferencedGuidPhotos();
            }

            return false;
        }
        if (!$this->upgradeStopped($restoredVersion)) {
            return false;
        }
        $this->putBackAfterUpgrade();

        return true;
    }

    /**
     * An upgrade file of this restore failed, or its request ended before the file finished.
     * Rows for versions up to the restored one come with the backup.
     */
    private function upgradeStopped(string $restoredVersion): bool
    {
        if (!$this->exists('database_upgrade_progress')) {
            return false;
        }
        foreach ($this->connection->query("SELECT `target_version` FROM `database_upgrade_progress` WHERE `status` <> 'complete'")->fetchAll(\PDO::FETCH_COLUMN) as $target) {
            if (version_compare((string) $target, $restoredVersion, '>')) {
                return true;
            }
        }

        return false;
    }

    private function putBackAfterUpgrade(): void
    {
        LoggerUtils::getAppLogger()->warning('The restored database did not upgrade; putting the previous database back');
        $this->putBack();
    }

    /**
     * The restored database ran under its own system ID; the previous one is back, and so is its ID.
     */
    private function adoptPreviousSystemId(): void
    {
        $systemId = $this->connection->query("SELECT `cfg_value` FROM `config_cfg` WHERE `cfg_name` = 'sSystemID'")->fetchColumn();
        if (is_string($systemId)) {
            SystemIdentity::adopt($systemId);
        }
    }

    private function dropCommitted(): void
    {
        try {
            $this->connection->exec('SET FOREIGN_KEY_CHECKS = 0');
            try {
                $present = $this->allObjects();
                foreach (['VIEW', 'BASE TABLE'] as $type) {
                    foreach ($this->copyNames() as $copy) {
                        if (($present[$copy] ?? null) === $type) {
                            $this->connection->exec('DROP ' . ($type === 'VIEW' ? 'VIEW ' : 'TABLE ') . self::quote($copy));
                        }
                    }
                }
            } finally {
                $this->connection->exec('SET FOREIGN_KEY_CHECKS = 1');
            }
            foreach (array_column($this->stateRows([self::HELD_IMAGE]), 'definition') as $original) {
                $held = self::heldPath($original);
                if (is_file($held) && !unlink($held)) {
                    throw new \RuntimeException('Could not delete held image ' . basename($original));
                }
                @rmdir(dirname($held));
            }
            $this->connection->exec('DROP TABLE ' . self::quote(self::STATE));
        } catch (\Throwable $e) {
            // The restore is kept; the next page load drops what is left.
            LoggerUtils::getAppLogger()->warning('Could not drop the set-aside schema yet', ['exception' => $e]);
        }
    }

    private static function heldPath(string $original): string
    {
        return dirname($original) . '/' . self::HELD_FOLDER . '/' . basename($original);
    }

    /**
     * Remove the images the archive brought, then return the held ones to their places.
     * Safe to run again: an image already returned has no held copy left.
     */
    private function putBackImages(array $rows): void
    {
        $originals = array_column(array_filter($rows, static fn (array $row): bool => $row['kind'] === self::HELD_IMAGE), 'definition');
        foreach ($rows as $row) {
            if ($row['kind'] === self::REPLACED_IMAGES) {
                $this->removeArchiveImages($row['definition'], $originals);
            }
        }
        foreach ($originals as $original) {
            $held = self::heldPath($original);
            if (!is_file($held)) {
                continue;
            }
            if (!@rename($held, $original)) {
                throw new \RuntimeException('Could not put back image ' . basename($original));
            }
            @rmdir(dirname($held));
        }
    }

    /**
     * @param string[] $originals
     */
    private function removeArchiveImages(string $dir, array $originals): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \FilesystemIterator($dir) as $entry) {
            $path = $entry->getPathname();
            if (is_dir($path)) {
                if ($entry->getFilename() !== self::HELD_FOLDER) {
                    $this->removeArchiveImages($path, $originals);
                }
                continue;
            }
            if (!is_file($path) || !ImageSupportUtils::isAllowedExtension($entry->getExtension())) {
                continue;
            }
            $file = realpath($path) ?: $path;
            if (in_array($file, $originals, true) && !is_file(self::heldPath($file))) {
                continue;
            }
            if (!@unlink($file)) {
                throw new \RuntimeException('Could not remove restored image ' . basename($file));
            }
        }
    }

    /**
     * @return string[] the crmrb_ names the record lists for its tables and views
     */
    private function copyNames(): array
    {
        return array_map(static fn (array $row): string => self::PREFIX . $row['name'], $this->stateRows(['table', 'view']));
    }

    private function mark(string $kind): void
    {
        $this->connection->prepare('INSERT INTO ' . self::quote(self::STATE) . ' (`kind`, `tbl`, `name`, `definition`) VALUES (?, \'\', \'\', \'\')')->execute([$kind]);
    }

    /**
     * Do on a scratch table what a restore does to every table, before anything live changes.
     */
    private function probePrivileges(): void
    {
        [$probe, $moved] = array_map(self::quote(...), self::PROBE_TABLES);
        try {
            // The server checks DROP before it looks for the table, so a user without DROP
            // stops here, before it creates a scratch table it could not remove.
            $this->connection->exec("DROP TABLE IF EXISTS $probe, $moved");
            $this->connection->exec("CREATE TABLE $probe (`id` INT PRIMARY KEY, `parent` INT NULL, CONSTRAINT `crmrb__probe_fk` FOREIGN KEY (`parent`) REFERENCES $probe (`id`)) ENGINE=InnoDB COMMENT='" . self::PROBE_COMMENT . "'");
            $this->connection->exec("INSERT INTO $probe (`id`, `parent`) VALUES (1, NULL)");
            $this->connection->exec("ALTER TABLE $probe DROP FOREIGN KEY `crmrb__probe_fk`");
            $this->connection->exec("RENAME TABLE $probe TO $moved");
            $this->connection->exec("ALTER TABLE $moved ADD CONSTRAINT `crmrb__probe_fk` FOREIGN KEY (`parent`) REFERENCES $moved (`id`)");
            // A trigger comes back under its own definer, which only some accounts may name.
            $definers = $this->connection->prepare('SELECT DISTINCT `DEFINER` FROM information_schema.TRIGGERS WHERE `TRIGGER_SCHEMA` = ?');
            $definers->execute([$this->database]);
            foreach ($definers->fetchAll(\PDO::FETCH_COLUMN) as $definer) {
                $this->connection->exec('CREATE DEFINER=' . $this->account((string) $definer) . " TRIGGER `crmrb__probe_trigger` BEFORE INSERT ON $moved FOR EACH ROW SET @crmrb_probe = 1");
                $this->connection->exec('DROP TRIGGER `crmrb__probe_trigger`');
            }
            // A trigger created under another database collation comes back under it for a moment.
            [$charset, $collation] = $this->defaults();
            $others = $this->connection->prepare('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE `TRIGGER_SCHEMA` = ? AND `DATABASE_COLLATION` <> ?');
            $others->execute([$this->database, $collation]);
            if ((int) $others->fetchColumn() > 0) {
                $this->setDefaults($charset, $collation, true);
            }
            $this->connection->exec("DROP TABLE $moved");
        } catch (\Throwable $e) {
            try {
                $this->connection->exec("DROP TABLE IF EXISTS $probe, $moved");
            } catch (\Throwable) {
                // The next restore's probe drops it, and backups leave it out.
            }

            throw new RestorePrivilegeException('The database user cannot move tables aside: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Probe-named tables that carry the probe's comment. A table that only shares the name
     * belongs to the church: begin() refuses it and backups keep it.
     *
     * @return string[]
     */
    private function probeLeftovers(): array
    {
        $statement = $this->connection->prepare('SELECT `TABLE_NAME` FROM information_schema.TABLES WHERE `TABLE_SCHEMA` = ? AND `TABLE_NAME` IN (?, ?) AND `TABLE_COMMENT` = ?');
        $statement->execute([$this->database, ...self::PROBE_TABLES, self::PROBE_COMMENT]);

        return $statement->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * @return array<string, string> name => 'BASE TABLE' or 'VIEW'
     */
    private function liveObjects(): array
    {
        return array_filter($this->allObjects(), static fn (string $name): bool => !self::isReserved($name), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @return array<string, string> name => 'BASE TABLE' or 'VIEW'
     */
    private function allObjects(): array
    {
        $objects = [];
        foreach ($this->connection->query('SHOW FULL TABLES')->fetchAll(\PDO::FETCH_NUM) as [$name, $type]) {
            $objects[(string) $name] = strtoupper((string) $type) === 'VIEW' ? 'VIEW' : 'BASE TABLE';
        }

        return $objects;
    }

    /**
     * @param array<string, string> $objects
     */
    private function record(array $objects): void
    {
        $this->connection->exec('CREATE TABLE ' . self::quote(self::STATE) . ' (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `kind` VARCHAR(16) NOT NULL,
            `tbl` VARCHAR(64) NOT NULL,
            `name` VARCHAR(64) NOT NULL,
            `definition` LONGTEXT NOT NULL,
            `sql_mode` TEXT NULL,
            `context` TEXT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $this->recorded = true;
        $insert = $this->connection->prepare('INSERT INTO ' . self::quote(self::STATE) . ' (`kind`, `tbl`, `name`, `definition`, `sql_mode`, `context`) VALUES (?, ?, ?, ?, ?, ?)');

        foreach ($objects as $name => $type) {
            $insert->execute([$type === 'VIEW' ? 'view' : 'table', $name, $name, '', null, null]);
        }
        [$charset, $collation] = $this->defaults();
        $insert->execute([self::DEFAULTS, '', $charset, $collation, null, null]);
        // Each definition is written for the copies: a put-back adds it to them, then moves them back.
        // Under ANSI_QUOTES, and the modes that include it, SHOW CREATE TABLE quotes names with double quotes.
        $sessionMode = (string) $this->connection->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $backtickMode = array_diff(explode(',', $sessionMode), ['ANSI_QUOTES', 'ANSI', 'ORACLE', 'MSSQL', 'DB2', 'POSTGRESQL', 'MAXDB']);
        $recordedConstraints = [];
        $toCopy = static fn (array $match): string => isset($objects[str_replace('``', '`', $match[1])])
            ? 'REFERENCES ' . self::quote(self::PREFIX . str_replace('``', '`', $match[1])) . ' ('
            : $match[0];
        $this->connection->prepare('SET SESSION sql_mode = ?')->execute([implode(',', $backtickMode)]);
        try {
            $creates = [];
            foreach ($objects as $table => $type) {
                if ($type === 'BASE TABLE') {
                    $creates[$table] = (string) $this->connection->query('SHOW CREATE TABLE ' . self::quote($table))->fetchColumn(1);
                }
            }
        } finally {
            $this->connection->prepare('SET SESSION sql_mode = ?')->execute([$sessionMode]);
        }
        foreach ($creates as $table => $create) {
            preg_match_all('/^\s*(CONSTRAINT `((?:[^`]|``)+)` (FOREIGN KEY|CHECK) .*?),?$/m', $create, $constraints, PREG_SET_ORDER);
            foreach ($constraints as [, $definition, $name, $type]) {
                // MariaDB scopes CHECK names to their table; MySQL and both servers' foreign keys do not.
                if ($type === 'CHECK' && $this->isMariaDb) {
                    continue;
                }
                $definition = (string) preg_replace_callback('/REFERENCES `((?:[^`]|``)+)` \(/', $toCopy, $definition);
                $insert->execute([$type === 'CHECK' ? 'check' : 'foreign key', $table, str_replace('``', '`', $name), $definition, null, null]);
                $recordedConstraints[] = $table . "\0" . str_replace('``', '`', $name);
            }
        }
        // Every constraint the copies lose must be one the record can add back.
        $missing = array_diff($this->strippableConstraints(array_keys($creates)), $recordedConstraints);
        if ($missing !== []) {
            throw new \RuntimeException('Constraints the restore could not record: ' . str_replace("\0", '.', implode(', ', $missing)));
        }
        // In action order, and without FOLLOWS or PRECEDES: each trigger is added after the ones before it.
        $triggers = $this->connection->prepare('SELECT `TRIGGER_NAME`, `EVENT_OBJECT_TABLE`, `ACTION_TIMING`, `EVENT_MANIPULATION`, `ACTION_STATEMENT`, `DEFINER`, `SQL_MODE`, `CHARACTER_SET_CLIENT`, `COLLATION_CONNECTION`, `DATABASE_COLLATION` FROM information_schema.TRIGGERS WHERE `TRIGGER_SCHEMA` = ? ORDER BY `EVENT_OBJECT_TABLE`, `ACTION_TIMING`, `EVENT_MANIPULATION`, `ACTION_ORDER`');
        $triggers->execute([$this->database]);
        $readAs = $this->encoding((string) $this->connection->query('SELECT @@SESSION.character_set_results')->fetchColumn());
        foreach ($triggers->fetchAll(\PDO::FETCH_NUM) as [$trigger, $table, $timing, $event, $body, $definer, $sqlMode, $client, $connectionCollation, $databaseCollation]) {
            $create = 'CREATE DEFINER=' . $this->account((string) $definer) . ' TRIGGER ' . self::quote($trigger) . " $timing $event ON " . self::quote(self::PREFIX . $table) . ' FOR EACH ROW ' . $body;
            if (!mb_check_encoding($create, 'ASCII') && !$this->canResend($create, $readAs, $this->encoding((string) $client))) {
                throw new RestoreTriggerCharsetException((string) $trigger, (string) $client);
            }
            $context = ['client' => $client, 'collation' => $connectionCollation, 'database' => $databaseCollation];
            $insert->execute(['trigger', $table, $trigger, $create, $sqlMode, json_encode($context, JSON_THROW_ON_ERROR)]);
        }
        $this->mark(self::READY);
    }

    /**
     * Drop every foreign key, database-wide CHECK and trigger the copies hold, whatever the
     * server renamed them to: RENAME TABLE renames generated names such as person_per_ibfk_1.
     */
    private function stripCopies(): void
    {
        $copies = array_flip($this->copyNames());
        $triggers = $this->connection->prepare('SELECT `TRIGGER_NAME`, `EVENT_OBJECT_TABLE` FROM information_schema.TRIGGERS WHERE `TRIGGER_SCHEMA` = ?');
        $triggers->execute([$this->database]);
        foreach ($triggers->fetchAll(\PDO::FETCH_NUM) as [$trigger, $table]) {
            if (isset($copies[$table])) {
                $this->connection->exec('DROP TRIGGER ' . self::quote($trigger));
            }
        }
        $drops = [];
        foreach ($this->constraintsOf(array_keys($copies)) as [$table, $name, $type]) {
            $drops[$table][] = ($type === 'CHECK' ? 'DROP CHECK ' : 'DROP FOREIGN KEY ') . self::quote($name);
        }
        foreach ($drops as $table => $clauses) {
            $this->connection->exec('ALTER TABLE ' . self::quote($table) . ' ' . implode(', ', $clauses));
        }
    }

    /**
     * Foreign keys, and on MySQL CHECK constraints: the names a moved table keeps database-wide.
     *
     * @param string[] $tables
     *
     * @return array<int, array{0: string, 1: string, 2: string}> table, name, type
     */
    private function constraintsOf(array $tables): array
    {
        $tables = array_flip($tables);
        $statement = $this->connection->prepare('SELECT `TABLE_NAME`, `CONSTRAINT_NAME`, `CONSTRAINT_TYPE` FROM information_schema.TABLE_CONSTRAINTS WHERE `CONSTRAINT_SCHEMA` = ?');
        $statement->execute([$this->database]);

        return array_values(array_filter(
            $statement->fetchAll(\PDO::FETCH_NUM),
            fn (array $row): bool => isset($tables[$row[0]]) && ($row[2] === 'FOREIGN KEY' || ($row[2] === 'CHECK' && !$this->isMariaDb)),
        ));
    }

    /**
     * @param string[] $tables
     *
     * @return string[] table and name, joined by a NUL byte
     */
    private function strippableConstraints(array $tables): array
    {
        return array_map(static fn (array $row): string => $row[0] . "\0" . $row[1], $this->constraintsOf($tables));
    }

    /**
     * @param array<int, array<string, ?string>> $rows
     */
    private function rebuildCopies(array $rows): void
    {
        $adds = [];
        foreach ($rows as $row) {
            if (in_array($row['kind'], ['foreign key', 'check'], true)) {
                $adds[self::PREFIX . $row['tbl']][] = 'ADD ' . $row['definition'];
            }
        }
        foreach ($adds as $copy => $clauses) {
            $this->connection->exec('ALTER TABLE ' . self::quote($copy) . ' ' . implode(', ', $clauses));
        }

        // Each trigger comes back under the session and database collation it was created with:
        // the server keeps them with the trigger and compares strings by them.
        // The record is read in UTF-8, the character set resetConnection() set.
        $session = $this->connection->query('SELECT @@SESSION.sql_mode, @@SESSION.character_set_client, @@SESSION.collation_connection')->fetch(\PDO::FETCH_NUM);
        $set = $this->connection->prepare('SET SESSION sql_mode = ?, character_set_client = ?, collation_connection = ?');
        foreach ($rows as $row) {
            if ($row['kind'] !== 'trigger') {
                continue;
            }
            $definition = (string) $row['definition'];
            if ($row['context'] === null) {
                $set->execute([$row['sql_mode'], $session[1], $session[2]]);
            } else {
                $context = json_decode((string) $row['context'], true, 4, JSON_THROW_ON_ERROR);
                $this->setDefaults(null, $context['database']);
                $sendAs = $this->encoding($context['client']);
                if ($sendAs !== null && $sendAs !== 'UTF-8') {
                    $definition = mb_convert_encoding($definition, $sendAs, 'UTF-8');
                }
                $set->execute([$row['sql_mode'], $context['client'], $context['collation']]);
            }
            try {
                $this->connection->exec($definition);
            } finally {
                $set->execute($session);
            }
        }
    }

    /**
     * @return array{0: string, 1: string} the database's default character set and collation
     */
    private function defaults(): array
    {
        $statement = $this->connection->prepare('SELECT `DEFAULT_CHARACTER_SET_NAME`, `DEFAULT_COLLATION_NAME` FROM information_schema.SCHEMATA WHERE `SCHEMA_NAME` = ?');
        $statement->execute([$this->database]);

        return array_map(strval(...), $statement->fetch(\PDO::FETCH_NUM));
    }

    /**
     * Change the database defaults when they differ, or always, to check that the user may.
     * A collation alone also sets its character set.
     */
    private function setDefaults(?string $charset, string $collation, bool $always = false): void
    {
        [$currentCharset, $currentCollation] = $this->defaults();
        if (!$always && $currentCollation === $collation && ($charset === null || $currentCharset === $charset)) {
            return;
        }
        foreach ([$charset ?? '', $collation] as $name) {
            if (preg_match('/^\w*$/', $name) !== 1) {
                throw new \RuntimeException('Unexpected character set or collation name: ' . $name);
            }
        }
        $this->connection->exec('ALTER DATABASE ' . self::quote($this->database)
            . ($charset === null ? '' : ' CHARACTER SET ' . $this->connection->quote($charset))
            . ' COLLATE ' . $this->connection->quote($collation));
    }

    /**
     * Whether text read in $readAs comes back unchanged after a rollback sends it in $sendAs.
     */
    private function canResend(string $text, ?string $readAs, ?string $sendAs): bool
    {
        if ($readAs === null || $sendAs === null) {
            return false;
        }
        $unicode = mb_convert_encoding($text, 'UTF-8', $readAs);

        return mb_convert_encoding(mb_convert_encoding($unicode, $sendAs, 'UTF-8'), 'UTF-8', $sendAs) === $unicode;
    }

    private function encoding(string $charset): ?string
    {
        return self::ENCODINGS[strtolower($charset)] ?? null;
    }

    /**
     * @param string[] $kinds
     *
     * @return array<int, array<string, ?string>>
     */
    private function stateRows(array $kinds): array
    {
        $rows = $this->connection->query('SELECT `kind`, `tbl`, `name`, `definition` FROM ' . self::quote(self::STATE) . ' ORDER BY `id`')->fetchAll(\PDO::FETCH_ASSOC);

        return array_values(array_filter($rows, static fn (array $row): bool => in_array($row['kind'], $kinds, true)));
    }

    /**
     * @return string[] names of that type without the set-aside prefix
     */
    private function liveNamesOf(string $type): array
    {
        return array_keys(array_filter($this->liveObjects(), static fn (string $objectType): bool => $objectType === $type));
    }

    private function exists(string $name): bool
    {
        $statement = $this->connection->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE `TABLE_SCHEMA` = ? AND `TABLE_NAME` = ?');
        $statement->execute([$this->database, $name]);

        return (int) $statement->fetchColumn() > 0;
    }

    /**
     * A dump leaves its session behind: an open transaction, LOCK TABLES, autocommit off,
     * another character set, even another database selected with USE.
     */
    private function resetConnection(string $transactionEnd): void
    {
        $this->connection->exec($transactionEnd);
        $this->connection->exec('UNLOCK TABLES');
        $this->connection->exec('SET autocommit = 1');
        $this->connection->exec('SET NAMES utf8mb4');
        $this->connection->exec('USE ' . self::quote($this->database));
    }

    private function account(string $definer): string
    {
        $at = (int) strrpos($definer, '@');

        return $this->connection->quote(substr($definer, 0, $at)) . '@' . $this->connection->quote(substr($definer, $at + 1));
    }

    private static function quote(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }
}
