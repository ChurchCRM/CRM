<?php

namespace ChurchCRM\Backup;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\InstallSetupService;
use ChurchCRM\Service\PhotoStorageService;
use ChurchCRM\Service\TelemetryService;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\Utils\FileSystemUtils;
use ChurchCRM\Service\SystemService;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\SystemIdentity;
use ChurchCRM\Utils\VersionUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\ImageSupportUtils;
use Exception;
use PharData;
use Propel\Runtime\Propel;

class RestoreJob extends JobBase
{
    private readonly \SplFileInfo $RestoreFile;
    public array $Messages = [];
    private bool $databaseReplaced = false;

    // The previous database, and a full archive's previous images, wait here until the restored data is in place.
    private ?LiveSchemaSetAside $previousData = null;

    private string $upgradeFrom = '';

    private function isIncomingFileFailed(): bool
    {
        // Not actually sure what this is supposed to do, but it was working before??
        return $_SERVER['REQUEST_METHOD'] == 'POST' && empty($_POST) && empty($_FILES) && $_SERVER['CONTENT_LENGTH'] > 0;
    }

    public function __construct()
    {
        LoggerUtils::getAppLogger()->info('Beginning to process incoming archive for restoration');
        if ($this->isIncomingFileFailed() || ($_FILES['restoreFile']['error'] ?? null) === UPLOAD_ERR_INI_SIZE) {
            $message = "The selected file exceeds this server's maximum upload size of: " . SystemService::getMaxUploadFileSize();
            LoggerUtils::getAppLogger()->error('Restore file exceeds the maximum upload size', ['maxUploadSize' => SystemService::getMaxUploadFileSize()]);

            throw new \Exception($message, 500);
        }
        $rawUploadedFile = $_FILES['restoreFile'];
        
        // Security: Validate file extension and MIME type before processing
        $backupExtension = $this->backupExtension($rawUploadedFile['name']);
        $this->validateUploadedFile($rawUploadedFile['tmp_name']);
        
        // The uploaded name is only used for its type; the staged copy gets a generated name.
        $this->RestoreFile = new \SplFileInfo(sys_get_temp_dir() . '/churchcrm_restore_upload_' . bin2hex(random_bytes(8)) . '.' . $backupExtension);
        LoggerUtils::getAppLogger()->debug('Moving ' . $rawUploadedFile['tmp_name'] . ' to ' . $this->RestoreFile);
        move_uploaded_file($rawUploadedFile['tmp_name'], $this->RestoreFile);
        LoggerUtils::getAppLogger()->debug('File move complete');
        $this->discoverBackupType();
        LoggerUtils::getAppLogger()->debug('Detected backup type: ' . $this->BackupType);
        LoggerUtils::getAppLogger()->info('Restore job created; ready to execute');
    }

    /**
     * The backup type the uploaded name ends with: sql, sql.gz or tar.gz.
     *
     * @throws \Exception If the name ends with any other extension
     */
    private function backupExtension(string $filename): string
    {
        if (!preg_match('/\.(sql|sql\.gz|tar\.gz)$/i', $filename, $match)) {
            LoggerUtils::getAppLogger()->warning('Blocked invalid backup filename', ['file' => $filename]);
            throw new \Exception(gettext('Invalid backup file. Only .sql, .sql.gz, .tar.gz files are allowed.'), 400);
        }

        return strtolower($match[1]);
    }

    /**
     * Validate uploaded file MIME type
     * Files are stored in temp directory and cannot be executed
     *
     * @param string $tmpPath Path to temporary uploaded file
     * @throws \Exception If file MIME type is invalid
     */
    private function validateUploadedFile(string $tmpPath): void
    {
        // Validate MIME type to prevent web shell uploads
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mimeType = finfo_file($finfo, $tmpPath);
            
            // Allow common backup file MIME types
            $allowedMimeTypes = ['application/gzip', 'application/x-gzip', 'text/plain', 'text/x-sql', 'application/sql', 'application/x-tar'];
            // A short or truncated gzip is still a gzip. libmagic reports that as
            // application/octet-stream, and decompress is what reports the damage.
            if (!in_array($mimeType, $allowedMimeTypes, true) && !$this->hasGzipMagic($tmpPath)) {
                LoggerUtils::getAppLogger()->warning('Blocked file with invalid MIME type', ['mimeType' => $mimeType]);
                throw new \Exception(gettext('Invalid file type. The uploaded file does not appear to be a valid backup file.'), 400);
            }
        }
    }

    private function hasGzipMagic(string $tmpPath): bool
    {
        $handle = fopen($tmpPath, 'rb');
        if ($handle === false) {
            return false;
        }
        $magic = fread($handle, 2);
        fclose($handle);

        return $magic === "\x1f\x8b";
    }

    private function discoverBackupType(): void
    {
        $basename = $this->RestoreFile->getBasename();
        
        switch ($this->RestoreFile->getExtension()) {
            case 'gz':
                if (str_ends_with($basename, 'tar.gz')) {
                    $this->BackupType = BackupType::FULL_BACKUP;
                } elseif (str_ends_with($basename, 'sql.gz')) {
                    $this->BackupType = BackupType::GZSQL;
                }
                break;
            case 'sql':
                $this->BackupType = BackupType::SQL;
                break;
        }
    }

    /**
     * The schema is dropped before the import reads a statement, so content that is not
     * SQL (gzip bytes behind a .sql name, binary, prose) must fail while the tables still exist.
     */
    private function assertLooksLikeSql(string $path): void
    {
        $handle = fopen($path, 'rb');
        $head = $handle === false ? '' : (string) fread($handle, 65536);
        if ($handle !== false) {
            fclose($handle);
        }

        $head = preg_replace('/^\xEF\xBB\xBF/', '', $head);
        $withoutComments = preg_replace('/^\s*(?:--[^\n]*|#[^\n]*|\/\*(?!!).*?\*\/)\s*/s', '', $head);
        while ($withoutComments !== null && $withoutComments !== $head) {
            $head = $withoutComments;
            $withoutComments = preg_replace('/^\s*(?:--[^\n]*|#[^\n]*|\/\*(?!!).*?\*\/)\s*/s', '', $head);
        }

        $statement = '/^\s*(?:\/\*!\d*\s*)?(?:SET|DROP|CREATE|INSERT|REPLACE|USE|LOCK|UNLOCK|START|BEGIN|COMMIT|ALTER|DELIMITER|SELECT|TRUNCATE|UPDATE|DELETE|RENAME|GRANT|CALL)\b/i';
        if (str_contains($head, "\0") || !preg_match($statement, $head)) {
            LoggerUtils::getAppLogger()->warning('Restore refused: file content is not SQL', ['path' => $path]);

            throw new NotSqlException();
        }
    }

    /**
     * @param bool $imagesFollow a full archive's images come next: the previous data waits until they are in place
     */
    private function restoreSQLBackup(string $SQLFileInfo, bool $imagesFollow = false): void
    {
        $this->assertLooksLikeSql($SQLFileInfo);
        SqlDumpCompleteness::assertComplete($SQLFileInfo);
        $connection = Propel::getConnection();
        SqlDumpCompleteness::assertSafeToImport($SQLFileInfo, (string) $connection->query('SELECT DATABASE()')->fetchColumn());

        // A restore REPLACES the database. The live schema moves aside first, so the dump
        // imports into free names: ChurchInfo 1.x dumps and phpMyAdmin exports without
        // "Add DROP TABLE" would otherwise die on the first colliding CREATE TABLE.
        $setAside = LiveSchemaSetAside::begin($connection);
        try {
            LoggerUtils::getAppLogger()->debug('Restoring SQL file from: ' . $SQLFileInfo);
            // The importer and the scan read a backslash in a value as an escape; so must the server.
            $connection->exec("SET SESSION sql_mode = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', @@SESSION.sql_mode, ','), ',NO_BACKSLASH_ESCAPES,', ','))");
            SQLUtils::sqlImport($SQLFileInfo, $connection);
            $runningVersion = VersionUtils::getInstalledVersion();
            $restoredVersion = $setAside->confirmRestored($runningVersion);
            if (version_compare($restoredVersion, $runningVersion, '<')) {
                $this->previousData = $setAside;
                $this->upgradeFrom = $restoredVersion;
            } elseif ($imagesFollow) {
                $this->previousData = $setAside;
            } else {
                $setAside->discard();
            }
        } catch (\Throwable $importError) {
            try {
                $setAside->putBack();
            } catch (\Throwable $putBackError) {
                $this->databaseReplaced = true;
                LoggerUtils::getAppLogger()->error('Could not put the previous database back', ['error' => $putBackError]);

                throw new RestorePutBackException('Import failed and the previous database was not put back', 0, $importError);
            }

            throw new RestoreRolledBackException('Import failed; the previous database was put back', 0, $importError);
        }
        $this->databaseReplaced = true;
        LoggerUtils::getAppLogger()->debug('Finished restoring SQL table');
    }

    private function restoreFullBackup(): void
    {
        LoggerUtils::getAppLogger()->debug('Restoring full archive');
        $phar = new PharData($this->RestoreFile);
        
        // Create a unique extraction directory for full backup restore
        $extractDir = sys_get_temp_dir() . '/churchcrm_restore_' . bin2hex(random_bytes(8));
        mkdir($extractDir, 0700, true);
        
        LoggerUtils::getAppLogger()->debug('Extracting ' . $this->RestoreFile . ' to ' . $extractDir);
        $phar->extractTo($extractDir);
        LoggerUtils::getAppLogger()->debug('Finished extraction');
        $this->rejectSymlinksAndDotDot($extractDir);

        try {
            $sqlFile = $extractDir . '/ChurchCRM-Database.sql';
            if (file_exists($sqlFile)) {
                $this->restoreSQLBackup($sqlFile, true);

                try {
                    // Security: Validate extracted images before copying to live webroot
                    $imagesDir = $extractDir . '/Images';
                    if (is_dir($imagesDir)) {
                        $this->validateExtractedImages($imagesDir);
                    }

                    $this->replaceImages($imagesDir, SystemURLs::getImagesRoot());
                } catch (\Throwable $imageError) {
                    $this->putBackPreviousData($imageError);
                }
                LoggerUtils::getAppLogger()->debug('Finished restoring images');
            } else {
                throw new Exception(gettext('Backup archive does not contain a database') . ': ' . $this->RestoreFile);
            }
        } finally {
            // Always clean up extraction directory, even on validation failure
            FileSystemUtils::recursiveRemoveDirectory($extractDir, false);
            LoggerUtils::getAppLogger()->debug('Cleaned up extraction directory');
        }
        LoggerUtils::getAppLogger()->debug('Finished restoring full archive');
    }


    // A symlinked file or folder (the persistent disk) keeps its link: the files behind it are replaced.
    // While the previous database waits, its images are held for a put-back instead of deleted.
    private function replaceImages(string $restored, string $live): void
    {
        if (is_dir($restored)) {
            $this->rejectFoldersOverImages($restored, $live);
        }
        $this->removeImageFiles($live);
        $this->previousData?->replacingImages($live);
        if (is_dir($restored)) {
            $this->copyImages($restored, $live);
        }
    }

    // A put-back renames each held image to its old path, so the archive must not make that path a folder.
    private function rejectFoldersOverImages(string $restored, string $live): void
    {
        foreach (new \FilesystemIterator($restored) as $entry) {
            if (!$entry->isDir()) {
                continue;
            }
            $target = $live . '/' . $entry->getFilename();
            if (is_file($target)) {
                throw new Exception('Restore aborted: the backup has a folder where the image ' . $entry->getFilename() . ' is.');
            }
            if (is_dir($target)) {
                $this->rejectFoldersOverImages($entry->getPathname(), $target);
            }
        }
    }

    // Only image files go: the restore brings back images, so access guards such as .htaccess stay.
    private function removeImageFiles(string $dir): void
    {
        foreach (new \FilesystemIterator($dir) as $entry) {
            $path = $entry->getPathname();
            if (is_dir($path)) {
                if ($entry->getFilename() !== LiveSchemaSetAside::HELD_FOLDER) {
                    $this->removeImageFiles($path);
                }
            } elseif (is_file($path) && ImageSupportUtils::isAllowedExtension($entry->getExtension())) {
                if ($this->previousData !== null) {
                    $this->previousData->holdImage($path);
                } elseif (!unlink(realpath($path))) {
                    throw new Exception('Restore aborted: could not remove image ' . $entry->getFilename() . '. Check file permissions.');
                }
            }
        }
    }

    private function copyImages(string $source, string $target): void
    {
        if (!is_dir($target) && !mkdir($target, 0755, true)) {
            throw new Exception('Restore aborted: could not create folder ' . basename($target) . '. Check file permissions.');
        }
        foreach (new \FilesystemIterator($source) as $entry) {
            $to = $target . '/' . $entry->getFilename();
            if ($entry->isDir()) {
                if ($entry->getFilename() !== LiveSchemaSetAside::HELD_FOLDER) {
                    $this->copyImages($entry->getPathname(), $to);
                }
            } elseif (!copy($entry->getPathname(), $to)) {
                throw new Exception('Restore aborted: could not write image ' . $entry->getFilename() . '. Check file permissions.');
            }
        }
    }

    /**
     * Reject symlinks and path traversal (..) entries after extraction.
     * Aborts the restore if any are found.
     */
    private function rejectSymlinksAndDotDot(string $dir): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $file) {
            $pathname = $file->getPathname();
            if (is_link($pathname)) {
                LoggerUtils::getAppLogger()->warning('Restore: rejecting symlink in archive', ['path' => $pathname]);
                throw new Exception('Restore aborted: archive contains a symlink which is not allowed.');
            }
            if (str_contains($file->getFilename(), '..') || str_contains($pathname, '/../') || str_contains($pathname, '/..')) {
                LoggerUtils::getAppLogger()->warning('Restore: rejecting path traversal entry', ['path' => $pathname]);
                throw new Exception('Restore aborted: archive contains a path traversal entry which is not allowed.');
            }
        }
    }

    /**
     * Keep only files with a known image extension and image MIME type;
     * everything else is removed before the directory is copied into the webroot.
     *
     * @param string $dir Path to the extracted Images directory
     * @throws Exception If a rejected file cannot be removed (aborts restore)
     */
    private function validateExtractedImages(string $dir): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        // Create finfo instance once outside loop
        $finfo = new \finfo(FILEINFO_MIME_TYPE);

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $filePath = $file->getPathname();
            if (!ImageSupportUtils::isAllowedExtension($file->getExtension())) {
                LoggerUtils::getAppLogger()->warning('Restore: removing file with non-image extension from backup', ['path' => $filePath]);
                if (!unlink($filePath)) {
                    throw new Exception('Restore aborted: could not remove non-image file from backup (' . $file->getFilename() . '). Check file permissions.');
                }
                continue;
            }

            // Check MIME type for all other files — remove non-images (see ImageSupportUtils for allowed types)
            $mimeType = $finfo->file($filePath);
            if (!ImageSupportUtils::isAllowedMimeType($mimeType)) {
                LoggerUtils::getAppLogger()->warning('Restore: removing non-image file from backup', ['path' => $filePath, 'mimeType' => $mimeType]);
                if (!unlink($filePath)) {
                    // Cannot remove non-image file — abort to prevent it reaching the webroot
                    throw new Exception('Restore aborted: could not remove non-image file from backup (' . $file->getFilename() . '). Check file permissions.');
                }
            }
        }

        LoggerUtils::getAppLogger()->debug('Image validation passed for: ' . $dir);
    }

    private function restoreGZSQL(): void
    {
        LoggerUtils::getAppLogger()->debug('Decompressing gzipped SQL file: ' . $this->RestoreFile);
        $sqlFile = sys_get_temp_dir() . '/churchcrm_restore_sql_' . bin2hex(random_bytes(8)) . '.sql';
        try {
            GzipFile::decompress($this->RestoreFile->getPathname(), $sqlFile);
            $this->restoreSQLBackup($sqlFile);
        } finally {
            if (file_exists($sqlFile)) {
                unlink($sqlFile);
            }
        }
    }

    private function postRestoreCleanup(): void
    {
        //When restoring a database, do NOT let the database continue to create remote backups.
        //This can be very troublesome for users in a testing environment.
        LoggerUtils::getAppLogger()->debug('Starting post-restore cleanup');

        // SystemConfig still caches the replaced database, so read the restored ID from the table. A dump
        // without one (ChurchInfo 1.x, an old schema) keeps this server's identity.
        try {
            SystemIdentity::adopt((string) ConfigQuery::create()->findOneByName('sSystemID')?->getValue());
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->debug('Restored database has no system ID: ' . $e->getMessage());
        }

        // Disable the external backup plugin if it was enabled
        try {
            SystemConfig::setValue('plugin.external-backup.enabled', '0');
            $this->Messages[] = gettext('As part of the restore, external backups have been disabled. If you wish to continue automatic backups, re-enable the External Backup plugin in Admin > Plugins.');
            LoggerUtils::getAppLogger()->debug('Reset System Settings for: plugin.external-backup.enabled');
        } catch (\Throwable $e) {
            // Config key might not exist in restored database - that's OK
            LoggerUtils::getAppLogger()->debug('Could not disable external backup plugin (config may not exist): ' . $e->getMessage());
        }
    }

    /**
     * Map a restore failure onto a message that tells the admin what to do next.
     * The raw exception is always written to the app log for diagnosis.
     */
    private function getUserFacingError(\Throwable $ex): string
    {
        if ($ex instanceof RestorePrivilegeException) {
            return gettext('Restore failed: the database user cannot move tables aside during a restore.') . ' ' . gettext('It needs the ALTER, CREATE, DROP, INSERT and REFERENCES privileges on this database.') . ' ' . gettext('The database was not changed.') . ' ' . gettext('Ask your hosting provider to grant them, then try again.');
        }

        if ($ex instanceof RestoreReservedNameException) {
            return gettext('Restore failed: the backup or this database has tables whose names start with crmrb_, or a table named _state, _probe or _probe_moved, which ChurchCRM keeps for restores.') . ' ' . gettext('The database was not changed.') . ' ' . gettext('Rename or remove those tables, then try again.');
        }

        if ($ex instanceof RestoreDatabaseStatementException) {
            return match ($ex->kind) {
                RestoreDatabaseStatementException::OTHER_DATABASE => sprintf(
                    gettext('Restore failed: the backup loads into a database named "%s", and this ChurchCRM uses "%s".') . ' ' . gettext('This is common for a backup from another host.') . ' ' . gettext('The database was not changed.') . ' ' . gettext('Make the backup again without the database name: with mysqldump or mariadb-dump, leave out --databases; in phpMyAdmin, untick "Add CREATE DATABASE / USE statement".') . ' ' . gettext('Or delete the CREATE DATABASE and USE lines near the top of the file.') . ' ' . gettext('Then try again.'),
                    $ex->backupDatabase,
                    $ex->liveDatabase,
                ),
                RestoreDatabaseStatementException::REPLACES_DATABASE => gettext('Restore failed: the backup deletes and re-creates the whole database (DROP DATABASE).') . ' ' . gettext('ChurchCRM keeps your current data until the backup has loaded, so it cannot run that.') . ' ' . gettext('The database was not changed.') . ' ' . gettext('Make the backup again without it: with mysqldump or mariadb-dump, leave out --add-drop-database; in phpMyAdmin, untick the DROP DATABASE option.') . ' ' . gettext('Then try again.'),
                RestoreDatabaseStatementException::ROUTINES => gettext('Restore failed: the backup contains stored procedures, functions or events.') . ' ' . gettext('ChurchCRM does not use them, and a restore that stopped part way could not put them back.') . ' ' . gettext('The database was not changed.') . ' ' . gettext('Make the backup again without them: with mysqldump or mariadb-dump, leave out --routines and --events; in phpMyAdmin, untick the procedure, function and event options.') . ' ' . gettext('Then try again.'),
                default => gettext('Restore failed: the backup runs SQL that cannot be checked before it runs (PREPARE, EXECUTE IMMEDIATE, CALL, or a DELIMITER set to a quote).') . ' ' . gettext('Backups made by ChurchCRM, mysqldump, mariadb-dump and phpMyAdmin do not do this.') . ' ' . gettext('The database was not changed.'),
            };
        }

        if ($ex instanceof RestoreRolledBackException) {
            $cause = $ex->getPrevious();
            if ($cause instanceof RestoreNewerBackupException) {
                return sprintf(
                    gettext('Restore failed: the backup is from ChurchCRM %s, and this server runs ChurchCRM %s. Your previous data was put back, so ChurchCRM works as before. Upgrade ChurchCRM to %s or later, then try again.'),
                    $cause->backupVersion,
                    $cause->runningVersion,
                    $cause->backupVersion,
                );
            }
            if ($cause instanceof RestoreMissingTablesException) {
                $shown = array_slice($cause->tables, 0, 10);
                $more = count($cause->tables) - count($shown);
                $list = implode(', ', $shown);
                if ($more > 0) {
                    $list = sprintf(ngettext('%s and %d more', '%s and %d more', $more), $list, $more);
                }

                return sprintf(gettext('Restore failed: the backup does not have these tables: %s. It looks like only part of the database was exported.'), $list) . ' ' . gettext('Your previous data was put back, so ChurchCRM works as before.') . ' ' . gettext('Make the backup again with every table (Admin → Backup Database, or export the whole database in phpMyAdmin), then try again.');
            }
            if ($cause instanceof RestoreTriggerCharsetException) {
                return sprintf(
                    gettext('Restore failed: this database has a custom trigger, "%s", created with the character set %s.') . ' ' . gettext('ChurchCRM could not put its text back unchanged if the restore stopped part way, so it did not start.') . ' ' . gettext('The cause is this database, not the backup file.') . ' ' . gettext('The database was not changed.') . ' ' . gettext('Ask whoever added the trigger to re-create it from a utf8mb4 connection, or to remove it, then try again.'),
                    $cause->trigger,
                    $cause->characterSet,
                );
            }
            if (preg_match("/Unknown collation: '([A-Za-z0-9_]{1,64})'/", (string) $cause?->getMessage(), $collation) === 1) {
                return sprintf(
                    gettext('Restore failed: the backup uses the collation "%s", which this database server does not have.') . ' ' . gettext('This happens when a backup from MySQL 8 is restored on MariaDB.') . ' ' . gettext('Your previous data was put back, so ChurchCRM works as before.') . ' ' . gettext('In the backup file, replace "%s" with "utf8mb4_unicode_ci", then try again.'),
                    $collation[1],
                    $collation[1],
                );
            }

            return gettext('Restore failed: the backup could not be loaded. Your previous data was put back, so ChurchCRM works as before. Check that the file is a complete ChurchCRM backup, then try again.');
        }

        if ($ex instanceof RestorePutBackException) {
            return gettext('Restore failed, and the previous data could not be put back yet.') . ' ' . gettext('It is kept in this database in tables whose names start with crmrb_.') . ' ' . gettext('Reload ChurchCRM: it puts the data back when the page loads.') . ' ' . gettext('If this message comes back, contact your hosting provider and do not delete those tables.');
        }

        if ($ex instanceof GzipException) {
            return gettext('Restore failed: the compressed backup file is damaged or incomplete. The database was not changed.');
        }

        if ($ex instanceof NotSqlException) {
            return gettext('Restore failed: the file is not a SQL backup. The database was not changed.');
        }

        if ($ex instanceof IncompleteBackupException) {
            return gettext('Restore failed: the backup file is incomplete. The database was not changed. Use a complete copy of the backup, or make a new one.');
        }

        return gettext('Restore failed and the database may be in an incomplete state. Check the application log for details, then restore a known-good backup before using the system.');
    }

    /**
     * The restored database and its images are in place: the previous data goes, or waits on
     * the upgrade, which a page load runs instead of putting the previous data back.
     */
    private function keepRestoredData(): void
    {
        if ($this->upgradeFrom !== '') {
            $this->previousData?->keepUntilUpgraded($this->upgradeFrom, $this->sweepsPhotos());
        } else {
            $this->previousData?->discard();
            $this->previousData = null;
        }
    }

    private function putBackPreviousData(\Throwable $error): never
    {
        if ($this->previousData === null) {
            throw $error;
        }
        try {
            $this->previousData->putBack();
        } catch (\Throwable $putBackError) {
            LoggerUtils::getAppLogger()->error('Could not put the previous database back', ['error' => $putBackError]);

            throw new RestorePutBackException('Restoring the images failed and the previous database was not put back', 0, $error);
        }
        $this->previousData = null;
        $this->upgradeFrom = '';
        $this->databaseReplaced = false;

        throw new RestoreRolledBackException('Restoring the images failed; the previous database was put back', 0, $error);
    }

    private function sweepsPhotos(): bool
    {
        return in_array((int) $this->BackupType, [BackupType::SQL, BackupType::GZSQL], true);
    }

    public function databaseWasReplaced(): bool
    {
        return $this->databaseReplaced;
    }

    public function execute(): void
    {
        LoggerUtils::getAppLogger()->info('Executing restore job');

        // Read before the restore replaces the database.
        $intoFreshInstall = InstallSetupService::needsChurchSetup();

        try {
            switch ($this->BackupType) {
                case BackupType::SQL:
                    $this->restoreSQLBackup($this->RestoreFile);
                    break;
                case BackupType::GZSQL:
                    $this->restoreGZSQL();
                    break;
                case BackupType::FULL_BACKUP:
                    $this->restoreFullBackup();
                    break;
            }
            $this->keepRestoredData();
            if ($this->sweepsPhotos() && $this->upgradeFrom === '') {
                PhotoStorageService::removeUnreferencedGuidPhotos();
            }
            $this->postRestoreCleanup();
            TelemetryService::captureRestoreCompleted($intoFreshInstall);
            LoggerUtils::getAppLogger()->info('Finished executing restore job.');
        } catch (\Throwable $ex) {
            LoggerUtils::getAppLogger()->error('Error restoring backup', ['exception' => $ex]);

            // Re-throw so the caller returns a failure status. Swallowing this made a
            // failed restore render as "Database Restored Successfully!" in the UI.
            throw new Exception($this->getUserFacingError($ex), 500, $ex);
        } finally {
            // Clean up the uploaded restore file
            if (file_exists($this->RestoreFile->getPathname())) {
                unlink($this->RestoreFile->getPathname());
                LoggerUtils::getAppLogger()->debug('Cleaned up restore file: ' . $this->RestoreFile->getPathname());
            }
        }
    }
}
