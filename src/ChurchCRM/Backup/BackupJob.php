<?php

namespace ChurchCRM\Backup;

use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\SystemService;
use ChurchCRM\Utils\ExecutionTime;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\PhpCurl;
use ChurchCRM\Utils\SchemaRebuildLock;
use ChurchCRM\Utils\VersionUtils;
use Exception;
use FilesystemIterator;
use Ifsnop\Mysqldump\Mysqldump;
use PharData;
use Propel\Runtime\Propel;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

class BackupJob extends JobBase
{
    public const array DUMP_SETTINGS = ['add-drop-table' => true];

    private readonly string $BackupFileBaseName;
    private ?\SplFileInfo $BackupFile = null;
    public string $BackupDownloadFileName;
    public bool $ExceedsUploadLimit = false;

    private readonly string $tempDir;

    public function __construct(string $BaseName, string $BackupType)
    {
        $this->BackupType = $BackupType;
        // Private per-job temp directory (0700) with random name
        $this->tempDir = sys_get_temp_dir() . '/churchcrm_backup_' . bin2hex(random_bytes(8));
        if (!mkdir($this->tempDir, 0700, true) && !is_dir($this->tempDir)) {
            throw new Exception('Failed to create private temp directory for backup');
        }
        $this->BackupFileBaseName = $this->tempDir . '/' . $BaseName;
        $_SESSION['backup_job_temp_dir'] = $this->tempDir;
        LoggerUtils::getAppLogger()->debug(
            "Backup job created; ready to execute: Type: '" .
                $this->BackupType .
                "' BaseName: '" . $this->BackupFileBaseName . "'"
        );
    }

    public function copyToWebDAV(string $Endpoint, string $Username, string $Password): bool
    {
        if (!PhpCurl::available()) {
            throw new Exception(PhpCurl::requiredMessage());
        }

        LoggerUtils::getAppLogger()->info('Beginning to copy backup to: ' . $Endpoint);

        try {
            // Ensure endpoint ends with / for proper URL construction
            $normalizedEndpoint = rtrim($Endpoint, '/') . '/';
            $remoteUrl = $normalizedEndpoint . urlencode($this->BackupFile->getFilename());
            LoggerUtils::getAppLogger()->debug('Full remote URL: ' . $remoteUrl);

            // Get file size for headers and streaming
            $fileSize = filesize($this->BackupFile->getPathname());
            if ($fileSize === false) {
                throw new \Exception('Failed to get backup file size');
            }

            // Open file for streaming upload (avoids loading entire file into memory)
            $fileHandle = fopen($this->BackupFile->getPathname(), 'rb');
            if ($fileHandle === false) {
                throw new \Exception('Failed to open backup file for reading');
            }

            $ch = curl_init($remoteUrl);
            // Use CURLAUTH_ANY to let cURL negotiate the best auth method (Basic or Digest)
            curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_ANY);
            curl_setopt($ch, CURLOPT_USERPWD, $Username . ':' . $Password);
            curl_setopt($ch, CURLOPT_PUT, true);
            curl_setopt($ch, CURLOPT_INFILE, $fileHandle);
            curl_setopt($ch, CURLOPT_INFILESIZE, $fileSize);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/octet-stream',
                'User-Agent: ChurchCRM/' . VersionUtils::getInstalledVersion(),
            ]);
            curl_setopt($ch, CURLOPT_TIMEOUT, 300); // 5 minute timeout for large files
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true); // Follow redirects

            LoggerUtils::getAppLogger()->debug('Beginning to stream file (' . $fileSize . ' bytes)');
            $time = new ExecutionTime();
            $result = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $effectiveUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
            $authUsed = curl_getinfo($ch, CURLINFO_HTTPAUTH_AVAIL);
            $error_msg = curl_error($ch);
            fclose($fileHandle);

            LoggerUtils::getAppLogger()->debug('cURL info - HTTP: ' . $httpCode . ', Auth available: ' . $authUsed . ', Effective URL: ' . $effectiveUrl);

            if (!empty($error_msg)) {
                throw new \Exception('Error backing up to remote: ' . $error_msg);
            }

            // HTTP 201 Created or 204 No Content are success for WebDAV PUT
            $success = in_array($httpCode, [200, 201, 204], true);
            if (!$success) {
                throw new \Exception('WebDAV upload failed with HTTP ' . $httpCode);
            }

            LoggerUtils::getAppLogger()->debug('File send complete. Took: ' . $time->getMilliseconds() . 'ms. HTTP: ' . $httpCode);

            return true;
        } catch (\Exception $e) {
            LoggerUtils::getAppLogger()->error('Error copying backup', ['exception' => $e]);

            throw $e;
        }
    }

    /**
     * Dump the database while no restore can move its tables. A restore that stopped part
     * way is finished first, so the dump holds the previous database or the restored one.
     * Copies it could not drop yet are left out.
     *
     * @throws \RuntimeException code 409 while a restore or upgrade runs
     */
    public static function dumpDatabase(string $dsn, string $user, string $password, string $path): void
    {
        SchemaRebuildLock::runBackup(static function () use ($dsn, $user, $password, $path): void {
            if (!LiveSchemaSetAside::recoverAbandoned()) {
                throw new \RuntimeException(gettext('Another database rebuild is already running. Try again shortly.'), 409);
            }
            $exclude = LiveSchemaSetAside::recordedNames(Propel::getConnection());
            (new Mysqldump($dsn, $user, $password, self::DUMP_SETTINGS + ['exclude-tables' => $exclude]))->start($path);
        });
    }

    private function captureSQLFile(\SplFileInfo $SqlFilePath): void
    {
        global $sSERVERNAME, $sDATABASE, $sUSER, $sPASSWORD;
        LoggerUtils::getAppLogger()->debug('Beginning to backup database to: ' . $SqlFilePath->getPathname());

        try {
            self::dumpDatabase(Bootstrapper::getDSN(), (string) $sUSER, (string) $sPASSWORD, $SqlFilePath->getPathname());
            LoggerUtils::getAppLogger()->debug('Finished backing up database to ' . $SqlFilePath->getPathname());
        } catch (\Exception $e) {
            if ($e->getCode() === 409) {
                throw $e;
            }
            $message = 'Failed to backup database to: ' . $SqlFilePath->getPathname() . ' Exception: ' . $e;
            LoggerUtils::getAppLogger()->error('Database backup failed', ['exception' => $e]);

            throw new Exception($message, 500);
        }
    }

    private function shouldBackupImageFile(SplFileInfo $ImageFile): bool
    {
        // Always exclude extraneous files (can be regenerated): initials or remote images
        $isExtraneousFile = str_contains($ImageFile->getFileName(), '-initials') ||
            str_contains($ImageFile->getFileName(), '-remote');

        // A photo heal publishes {guid}.ext through a {guid}.ext.{pid}.tmp file that vanishes
        // once renamed; archiving it would fail the backup or capture a half-written copy.
        $isInFlightCopy = str_ends_with($ImageFile->getFileName(), '.tmp');

        return $ImageFile->isFile() && !$isExtraneousFile && !$isInFlightCopy;
    }

    // Entries keep their Images/ path, so a linked file or folder restores where the app reads it.
    private function addImages(PharData $phar): void
    {
        $imagesAddedToArchive = [];
        $directoriesAddedToArchive = [];
        $imageFiles = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(SystemURLs::getImagesRoot(), FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($imageFiles as $imageFile) {
            if (str_contains($imageFile->getPathname(), '/' . LiveSchemaSetAside::HELD_FOLDER)) {
                continue;
            }
            $localName = substr(str_replace(SystemURLs::getDocumentRoot(), '', $imageFile->getPathname()), 1);
            if ($imageFile->isDir()) {
                $phar->addEmptyDir($localName);
                $directoriesAddedToArchive[] = $localName;
            } elseif ($this->shouldBackupImageFile($imageFile)) {
                $phar->addFile($imageFile->getRealPath(), $localName);
                $imagesAddedToArchive[] = $localName;
            }
        }
        LoggerUtils::getAppLogger()->debug('Directories added to archive: ' . join(';', $directoriesAddedToArchive));
        LoggerUtils::getAppLogger()->debug('Images files added to archive: ' . join(';', $imagesAddedToArchive));
    }

    private function createFullArchive(): void
    {
        $this->BackupFile = new \SplFileInfo($this->BackupFileBaseName . '.tar');
        $phar = new PharData($this->BackupFile->getPathname());
        LoggerUtils::getAppLogger()->debug('Archive opened at: ' . $this->BackupFile->getPathname());

        $SqlFile = new \SplFileInfo($this->tempDir . '/ChurchCRM-Database.sql');
        $this->captureSQLFile($SqlFile);
        $phar->addFile($SqlFile, 'ChurchCRM-Database.sql');
        LoggerUtils::getAppLogger()->debug('Database added to archive');
        $this->addImages($phar);
        LoggerUtils::getAppLogger()->debug('Finished creating archive.  Beginning to compress');
        $phar->compress(\Phar::GZ);
        LoggerUtils::getAppLogger()->debug('Archive compressed; should now be a .gz file');
        unset($phar);
        unlink($this->BackupFile->getPathname());
        LoggerUtils::getAppLogger()->debug('Initial .tar archive deleted: ' . $this->BackupFile->getPathname());
        $this->BackupFile = new \SplFileInfo($this->BackupFileBaseName . '.tar.gz');
        LoggerUtils::getAppLogger()->debug('New backup file: ' . $this->BackupFile);
        unlink($SqlFile);
        LoggerUtils::getAppLogger()->debug('Temp Database backup deleted: ' . $SqlFile);
    }

    private function createGZSql(): void
    {
        $SqlFile = new \SplFileInfo($this->tempDir . '/ChurchCRM-Database.sql');
        $this->captureSQLFile($SqlFile);
        $this->BackupFile = new \SplFileInfo($this->BackupFileBaseName . '.sql.gz');
        try {
            GzipFile::compress($SqlFile->getPathname(), $this->BackupFile->getPathname());
        } finally {
            unlink($SqlFile->getPathname());
        }
    }

    public function execute(): bool
    {
        $time = new ExecutionTime();
        LoggerUtils::getAppLogger()->info('Beginning backup job. Type: ' . $this->BackupType . '. BaseName: ' . $this->BackupFileBaseName);
        if ($this->BackupType == BackupType::FULL_BACKUP) {
            $this->createFullArchive();
        } elseif ($this->BackupType == BackupType::SQL) {
            $this->BackupFile = new \SplFileInfo($this->BackupFileBaseName . '.sql');
            $this->captureSQLFile($this->BackupFile);
        } elseif ($this->BackupType == BackupType::GZSQL) {
            $this->createGZSql();
        }
        $time->end();
        $percentExecutionTime = (($time->getMilliseconds() / 1000) / ini_get('max_execution_time')) * 100;
        LoggerUtils::getAppLogger()->info('Completed backup job.  Took : ' . $time->getMilliseconds() . 'ms. ' . $percentExecutionTime . '% of max_execution_time');
        if ($percentExecutionTime > 80) {
            // if the backup took more than 80% of the max_execution_time, then write a warning to the log
            LoggerUtils::getAppLogger()->warning('Backup task took more than 80% of max_execution_time. Consider increasing this time to avoid a failure', ['maxExecutionTime' => ini_get('max_execution_time')]);
        }
        $this->BackupDownloadFileName = $this->BackupFile->getFilename();
        $this->ExceedsUploadLimit = filesize($this->BackupFile->getPathname()) > SystemService::getMaxUploadFileSize(false);
        if (!isset($_SESSION['backup_job_files']) || !is_array($_SESSION['backup_job_files'])) {
            $_SESSION['backup_job_files'] = [];
        }
        $_SESSION['backup_job_files'][] = $this->BackupDownloadFileName;

        return true;
    }
}
