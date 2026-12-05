<?php

namespace ChurchCRM\Utils;

use ChurchCRM\dto\ChurchCRMRelease;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\FileSystemUtils;
use ChurchCRM\Service\AppIntegrityService;
use ChurchCRM\Service\TelemetryService;
use ChurchCRM\Utils\ExecutionTime;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\VersionUtils;
use Github\Client;
use Github\ResultPager;
use Http\Adapter\Guzzle7\Client as GuzzleAdapter;

class ChurchCRMReleaseManager
{
    public const GITHUB_USER_NAME = 'ChurchCRM';
    public const GITHUB_REPOSITORY_NAME = 'CRM';

    private const RELEASE_DOWNLOAD_PREFIX = 'churchcrm-release-';
    private const RELEASE_DOWNLOAD_TTL = 86400;

    /** @var bool true when an upgrade is in progress */
    private static ?bool $isUpgradeInProgress = null;

    public static function getReleaseFromString(string $releaseString): ChurchCRMRelease
    {
        if (empty($_SESSION['ChurchCRMReleases'])) {
            return new ChurchCRMRelease(@['name' => $releaseString]);
        } else {
            $requestedRelease = array_values(array_filter($_SESSION['ChurchCRMReleases'], fn ($r): bool => $r->__toString() === $releaseString));
            if (count($requestedRelease) === 1 && $requestedRelease[0] instanceof ChurchCRMRelease) {
                return $requestedRelease[0];
            } elseif (count($requestedRelease) === 0) {
                return new ChurchCRMRelease(@['name' => $releaseString]);
            } else {
                // This should _never_ happen.
                throw new \Exception('Provided string matched more than one ChurchCRM Release: ' . \json_encode($requestedRelease));
            }
        }
    }

    private const RELEASE_CACHE_TTL = 3600;
    private const RELEASE_RETRY_DELAY = 900;

    private static function gitHubClient(): Client
    {
        return Client::createWithHttpClient(GuzzleAdapter::createWithConfig(['timeout' => 5, 'connect_timeout' => 3]));
    }

    private static function releaseCacheFile(bool $allowPrerelease): string
    {
        return rtrim(SystemURLs::getDocumentRoot(), '/\\') . '/Include/cache/releases' . ($allowPrerelease ? '-prerelease' : '') . '.ser';
    }

    /**
     * @return ChurchCRMRelease[]
     */
    private static function populateReleases(bool $forceRefresh = false, ?Client $client = null): array
    {
        $allowPrerelease = SystemConfig::getBooleanValue('bAllowPrereleaseUpgrade');
        $file = self::releaseCacheFile($allowPrerelease);
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0o775, true);
        }

        // The retry file also serializes refreshes across staff sessions.
        $retry = @fopen($file . '.retry', 'c+');
        if ($retry !== false && !flock($retry, LOCK_EX)) {
            fclose($retry);
            $retry = false;
        }

        try {
            clearstatcache(true, $file);
            $contents = is_file($file) ? @file_get_contents($file) : false;
            $cached = $contents === false ? [] : @unserialize($contents, ['allowed_classes' => [ChurchCRMRelease::class]]);
            if (!is_array($cached) || !array_is_list($cached) || !array_all($cached, fn ($release): bool => $release instanceof ChurchCRMRelease)) {
                $cached = [];
            }

            if (!$forceRefresh && $cached !== [] && time() - (int) filemtime($file) < self::RELEASE_CACHE_TTL) {
                return $cached;
            }

            if ($retry !== false && (int) stream_get_contents($retry) > time()) {
                return $cached;
            }

            $releases = self::fetchReleases($client ?? self::gitHubClient(), $allowPrerelease);
            if ($releases !== null) {
                if ($releases !== []) {
                    @file_put_contents($file, serialize($releases), LOCK_EX);
                }
                return $releases;
            }

            if ($retry !== false) {
                rewind($retry);
                @ftruncate($retry, 0);
                @fwrite($retry, (string) (time() + self::RELEASE_RETRY_DELAY));
            }

            return $cached;
        } finally {
            if ($retry !== false) {
                fclose($retry);
            }
        }
    }

    /**
     * @return ChurchCRMRelease[]|null null on fetch failure
     */
    private static function fetchReleases(Client $client, bool $allowPrerelease): ?array
    {
        $api = $client->repo()->releases();
        $warning = $allowPrerelease ? 'Failed to fetch all releases from GitHub API' : 'Failed to fetch latest release from GitHub API';

        try {
            if (!$allowPrerelease) {
                $latestRelease = $api->latest(self::GITHUB_USER_NAME, self::GITHUB_REPOSITORY_NAME);
                if (!is_array($latestRelease) || $latestRelease === []) {
                    return [];
                }

                $release = new ChurchCRMRelease($latestRelease);
                if ($release->hasVersion()) {
                    return $release->isPreRelease() ? [] : [$release];
                }

                $warning = 'Failed to fetch earlier releases from GitHub API';
            }

            $eligibleReleases = [];
            foreach ($api->all(self::GITHUB_USER_NAME, self::GITHUB_REPOSITORY_NAME) as $data) {
                $release = new ChurchCRMRelease($data);
                if (!$release->hasVersion() || (!$allowPrerelease && $release->isPreRelease())) {
                    continue;
                }
                if (!$allowPrerelease) {
                    return [$release];
                }
                $eligibleReleases[] = $release;
            }

            usort($eligibleReleases, fn (ChurchCRMRelease $a, ChurchCRMRelease $b): int => version_compare($b->__toString(), $a->__toString()));
            return $eligibleReleases;
        } catch (\Exception $e) {
            LoggerUtils::getAppLogger()->warning($warning, ['error' => $e->getMessage()]);
            return null;
        }
    }

    public static function checkForUpdates(): void
    {
        $logger = LoggerUtils::getAppLogger();
        $logger->debug('checkForUpdates() called');
        $_SESSION['ChurchCRMReleases'] = self::populateReleases(forceRefresh: true);
        unset($_SESSION['ChurchCRMAllStableReleases']);
        $logger->debug('checkForUpdates() complete - ' . count($_SESSION['ChurchCRMReleases']) . ' releases cached');
    }

    public static function isReleaseCurrent(ChurchCRMRelease $Release): bool
    {
        if (empty($_SESSION['ChurchCRMReleases'])) {
            // If we don't have cached releases, populate them first
            $_SESSION['ChurchCRMReleases'] = self::populateReleases();
        }
        
        if (empty($_SESSION['ChurchCRMReleases'])) {
            // If still empty (no releases found), assume current
            return true;
        }
        
        $CurrentRelease = $_SESSION['ChurchCRMReleases'][0];
        $isEqual = $CurrentRelease->equals($Release);
        
        LoggerUtils::getAppLogger()->debug('isReleaseCurrent comparison: Release=' . $Release->__toString() 
            . ' (MAJOR=' . $Release->MAJOR . ' MINOR=' . $Release->MINOR . ' PATCH=' . $Release->PATCH . ')'
            . ' vs CurrentRelease=' . $CurrentRelease->__toString()
            . ' (MAJOR=' . $CurrentRelease->MAJOR . ' MINOR=' . $CurrentRelease->MINOR . ' PATCH=' . $CurrentRelease->PATCH . ')'
            . ' equals=' . ($isEqual ? 'true' : 'false'));

        return $isEqual;
    }

    private static function getHighestReleaseInArray(array $eligibleUpgradeTargetReleases)
    {
        if (count($eligibleUpgradeTargetReleases) > 0) {
            usort($eligibleUpgradeTargetReleases, fn (ChurchCRMRelease $a, ChurchCRMRelease $b): int => version_compare($b->__toString(), $a->__toString()));
            return $eligibleUpgradeTargetReleases[0];
        }

        return null;
    }

    private static function getReleaseNextPatch(array $rs, ChurchCRMRelease $currentRelease)
    {
        $eligibleUpgradeTargetReleases = array_values(array_filter($rs, function (ChurchCRMRelease $r) use ($currentRelease): bool {
            return ($r->MAJOR === $currentRelease->MAJOR) && ($r->MINOR === $currentRelease->MINOR) && ($r->PATCH > $currentRelease->PATCH);
        }));

        return self::getHighestReleaseInArray($eligibleUpgradeTargetReleases);
    }

    private static function getReleaseNextMinor(array $rs, ChurchCRMRelease $currentRelease)
    {
        $eligibleUpgradeTargetReleases = array_values(array_filter($rs, function (ChurchCRMRelease $r) use ($currentRelease): bool {
            return ($r->MAJOR === $currentRelease->MAJOR) && ($r->MINOR > $currentRelease->MINOR);
        }));

        return self::getHighestReleaseInArray($eligibleUpgradeTargetReleases);
    }

    private static function getReleaseNextMajor(array $rs, ChurchCRMRelease $currentRelease)
    {
        $eligibleUpgradeTargetReleases = array_values(array_filter($rs, function (ChurchCRMRelease $r) use ($currentRelease): bool {
            return $r->MAJOR > $currentRelease->MAJOR;
        }));

        return self::getHighestReleaseInArray($eligibleUpgradeTargetReleases);
    }

    public static function getNextReleaseStep(ChurchCRMRelease $currentRelease): ?ChurchCRMRelease
    {
        $logger = LoggerUtils::getAppLogger();
        
        if (empty($_SESSION['ChurchCRMReleases'])) {
            $_SESSION['ChurchCRMReleases'] = self::populateReleases();
        }
        $rs = array_values($_SESSION['ChurchCRMReleases']);
        $nextStepRelease = self::getReleaseNextPatch($rs, $currentRelease);
        if ($nextStepRelease !== null) {
            $logger->info('Update found (patch): next release is ' . $nextStepRelease);
            return $nextStepRelease;
        }
        $nextStepRelease = self::getReleaseNextMinor($rs, $currentRelease);
        if ($nextStepRelease !== null) {
            $logger->info('Update found (minor): next release is ' . $nextStepRelease);
            return $nextStepRelease;
        }
        $nextStepRelease = self::getReleaseNextMajor($rs, $currentRelease);
        if ($nextStepRelease !== null) {
            $logger->info('Update found (major): next release is ' . $nextStepRelease);
            return $nextStepRelease;
        }

        if (null === $nextStepRelease) {
            // Check if current version is at or ahead of all available releases (e.g., development version)
            if (!empty($rs) && $currentRelease->compareTo($rs[0]) >= 0) {
                $logger->debug('Current version ' . $currentRelease . ' is at or ahead of highest available release ' . $rs[0] . '. No upgrade available.');
                return null;
            }
            $logger->warning('Could not identify a suitable upgrade target release.  Current software version: ' . $currentRelease . '.  Highest available release: ' . (!empty($rs) ? $rs[0] : 'None'));
            return null;
        }

        return $nextStepRelease;
    }

    public static function downloadLatestRelease(): array
    {
        // Ensure releases are loaded
        if (empty($_SESSION['ChurchCRMReleases'])) {
            $_SESSION['ChurchCRMReleases'] = self::populateReleases();
        }

        // Get the latest release (first in the array since it's sorted)
        if (empty($_SESSION['ChurchCRMReleases'])) {
            throw new \Exception('No releases available from GitHub.');
        }

        $latestRelease = $_SESSION['ChurchCRMReleases'][0];
        LoggerUtils::getAppLogger()->info('Downloading latest release: ' . $latestRelease);

        return ChurchCRMReleaseManager::downloadRelease($latestRelease);
    }

    public static function downloadRelease(ChurchCRMRelease $release): array
    {
        LoggerUtils::getAppLogger()->info('Downloading release: ' . $release);
        $logger = LoggerUtils::getAppLogger();
        $url = $release->getDownloadURL();
        $tempDir = realpath(sys_get_temp_dir());
        if ($tempDir !== false) {
            self::cleanUpReleaseDownloads($tempDir);
        }
        $destPath = $tempDir === false ? false : @tempnam($tempDir, self::RELEASE_DOWNLOAD_PREFIX);
        $saveError = gettext('Failed to save the downloaded release file. Please check disk space and permissions.');
        if ($destPath === false) {
            throw new \RuntimeException($saveError);
        }

        $logger->info('Downloading release', ['url' => $url, 'destPath' => $destPath]);
        $executionTime = new ExecutionTime();
        $maxAttempts = 3;
        $sha1 = false;
        $file = @fopen($destPath, 'r+b');

        try {
            if ($file === false || !@flock($file, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException($saveError);
            }
            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                $logger->info('Download attempt ' . $attempt . ' of ' . $maxAttempts);
                if (!@ftruncate($file, 0) || !rewind($file)) {
                    throw new \RuntimeException($saveError);
                }
                if (function_exists('curl_init')) {
                    $error = self::streamReleaseWithCurl($url, $file);
                } else {
                    $error = self::streamReleaseWithPhp($url, $file);
                }

                if (!@fflush($file)) {
                    throw new \RuntimeException($saveError);
                }
                $downloadSize = fstat($file)['size'] ?? 0;
                if ($error === null && $downloadSize > 0) {
                    break;
                }

                $error ??= 'Empty response';
                if ($attempt === $maxAttempts) {
                    $logger->error('Failed to download release file', ['url' => $url, 'error' => $error]);
                    throw new \RuntimeException(gettext('Failed to download the release file from GitHub after multiple attempts. Please check your server\'s internet connection and try again.') . ' Error: ' . $error);
                }
                $logger->warning('Download attempt ' . $attempt . ' failed, retrying...', ['url' => $url, 'error' => $error]);
                sleep($attempt);
            }

            $hash = hash_init('sha1');
            if (!rewind($file) || @hash_update_stream($hash, $file) !== $downloadSize) {
                throw new \RuntimeException($saveError);
            }
            $sha1 = hash_final($hash);
        } finally {
            if ($sha1 === false) {
                @unlink($destPath);
            }
            if ($file !== false) {
                fclose($file);
            }
        }

        // Minimum expected size for a ChurchCRM release ZIP (at least 1MB)
        $minExpectedSize = 1024 * 1024;
        if ($downloadSize < $minExpectedSize) {
            $logger->warning('Downloaded file is smaller than expected', [
                'url' => $url,
                'size' => $downloadSize,
                'minExpectedSize' => $minExpectedSize,
            ]);
        }

        $logger->info('Finished downloading file.  Execution time: ' . $executionTime->getMilliseconds() . ' ms');
        $logger->info('Downloaded file size: ' . $downloadSize . ' bytes');

        $returnFile = [];
        $returnFile['fileName'] = basename($url);
        $returnFile['releaseNotes'] = $release->getReleaseNotes();
        $returnFile['fullPath'] = $destPath;
        $returnFile['sha1'] = $sha1;
        // Record server-side expected hash for later verification (do not trust client-supplied value alone)
        if (!isset($_SESSION['upgrade_expected_sha1']) || !is_array($_SESSION['upgrade_expected_sha1'])) {
            $_SESSION['upgrade_expected_sha1'] = [];
        }
        $_SESSION['upgrade_expected_sha1'][$destPath] = $returnFile['sha1'];
        $_SESSION['upgrade_target_version'][$destPath] = (string) $release;
        $logger->info('SHA1 hash for ' . $returnFile['fullPath'] . ': ' . $returnFile['sha1']);
        $logger->info('Release notes: ' . $returnFile['releaseNotes']);

        return $returnFile;
    }

    private static function cleanUpReleaseDownloads(string $tempDir): void
    {
        $cutoff = time() - self::RELEASE_DOWNLOAD_TTL;
        $owner = function_exists('posix_geteuid') ? posix_geteuid() : null;
        foreach (@scandir($tempDir, SCANDIR_SORT_NONE) ?: [] as $name) {
            if (!preg_match('/^' . self::RELEASE_DOWNLOAD_PREFIX . '[a-zA-Z0-9]+$/D', $name)) {
                continue;
            }
            $path = $tempDir . DIRECTORY_SEPARATOR . $name;
            clearstatcache(true, $path);
            if (is_link($path) || !is_file($path) || (@filemtime($path) ?: PHP_INT_MAX) >= $cutoff) {
                continue;
            }
            $file = @fopen($path, 'r+b');
            if ($file === false) {
                continue;
            }
            try {
                // Check the age under the same lock used by download and apply.
                if (!@flock($file, LOCK_EX | LOCK_NB)) {
                    continue;
                }
                $archive = fstat($file);
                clearstatcache(true, $path);
                $entry = @lstat($path);
                if ($archive !== false && $entry !== false
                    && $archive['mtime'] < $cutoff
                    && ($owner === null || $archive['uid'] === $owner)
                    && $entry['dev'] === $archive['dev'] && $entry['ino'] === $archive['ino']
                    && @unlink($path)
                ) {
                    unset($_SESSION['upgrade_expected_sha1'][$path]);
                }
            } finally {
                fclose($file);
            }
        }
    }

    /** @param resource $file */
    private static function streamReleaseWithPhp(string $url, $file): ?string
    {
        error_clear_last();
        $source = @fopen($url, 'rb');
        if ($source === false) {
            return error_get_last()['message'] ?? 'Could not open the release file';
        }
        try {
            return @stream_copy_to_stream($source, $file) === false
                ? (error_get_last()['message'] ?? 'Could not copy the release file')
                : null;
        } finally {
            fclose($source);
        }
    }

    /** @param resource $file */
    private static function streamReleaseWithCurl(string $url, $file): ?string
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return 'curl_init() failed to initialize (possibly malformed URL)';
        }
        curl_setopt_array($ch, [
            CURLOPT_FILE => $file,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'ChurchCRM/' . VersionUtils::getInstalledVersion(),
            CURLOPT_TIMEOUT => 300,
        ]);
        if (!@curl_exec($ch)) {
            return 'cURL error (' . curl_errno($ch) . '): ' . curl_error($ch);
        }

        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        return $httpCode >= 200 && $httpCode < 300 ? null : 'HTTP ' . $httpCode;
    }

    public static function preShutdown(): void
    {
        // this is kind of code-smell
        // since this callback will be invoked upon PHP timeout
        // we aren't guaranteed any of Slim's error handling
        // so we need to echo a JSON document that "looks like"
        // an exception the client-side JS can display to the user
        // so they know it actually timed out.
        if (self::$isUpgradeInProgress) {
            // the PHP script was stopped while an upgrade was still in progress.
            $logger = LoggerUtils::getAppLogger();
            $logger->warning('Maximum execution time threshold exceeded: ' . ini_get('max_execution_time'));

            // Discard any output already buffered (e.g. by the do-upgrade route's
            // output-buffering guard) so this is the only thing in the response body.
            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            echo \json_encode([
                'code'    => 500,
                'message' => 'Maximum execution time threshold exceeded: ' . ini_get('max_execution_time') . '.  This ChurchCRM installation may now be in an unstable state.  Please review the Documentation at https://docs.churchcrm.io/administration/troubleshooting',
            ]);
        }
    }

    public static function doUpgrade(string $zipFilename, string $sha1): void
    {
        self::$isUpgradeInProgress = true;
        // Disable PHP's error display for the entire upgrade (code deploy +
        // database migration + cleanup), not just the code-deploy phase. This
        // is what lets our custom timeout handler (preShutdown()) emit clean,
        // parsable JSON if this job times out, and it also stops any stray
        // PHP warning/notice/deprecation from the database migration step
        // (UpgradeService runs legacy .sql/.php upgrade scripts) from being
        // echoed directly into the HTTP response body ahead of the JSON the
        // wizard's AJAX call expects — which corrupts the response and
        // surfaces client-side as a "parsererror" even though the upgrade
        // itself succeeded. Restored exactly once, in the finally block
        // below, regardless of outcome.
        $displayErrors = ini_get('display_errors');
        ini_set('display_errors', 0);
        ini_set('max_execution_time', 50_000);
        register_shutdown_function(fn () => ChurchCRMReleaseManager::preShutdown());

        $logger = LoggerUtils::getAppLogger();
        $logger->info('Beginning upgrade process');
        $logger->info('PHP max_execution_time is now: ' . ini_get('max_execution_time'));

        $archive = @fopen($zipFilename, 'rb');
        try {
            if ($archive === false || !@flock($archive, LOCK_SH | LOCK_NB)) {
                throw new \RuntimeException('Could not lock the upgrade archive: ' . $zipFilename);
            }
            clearstatcache(true, $zipFilename);
            // Sent before the code is replaced, while the installed version is still the old one.
            $targetVersion = $_SESSION['upgrade_target_version'][$zipFilename] ?? null;
            if ($targetVersion !== null) {
                TelemetryService::captureUpgradeStarted($targetVersion);
            }
            // Pre-flight validation: Check if we can create the Upgrade directory
            $docRoot = SystemURLs::getDocumentRoot();
            $upgradeDir = $docRoot . '/Upgrade';
            $logger->info('Document root: ' . $docRoot);
            $logger->info('Upgrade directory will be: ' . $upgradeDir);

            // Check if document root is writable
            if (!is_writable($docRoot)) {
                // Safely determine the directory owner name, handling environments
                // where POSIX functions or lookups may fail.
                $ownerName = 'N/A';
                if (function_exists('posix_getpwuid')) {
                    $fileOwner = @fileowner($docRoot);
                    if ($fileOwner !== false) {
                        $ownerInfo = @posix_getpwuid($fileOwner);
                        if (is_array($ownerInfo) && isset($ownerInfo['name'])) {
                            $ownerName = $ownerInfo['name'];
                        } else {
                            $ownerName = 'unknown';
                        }
                    } else {
                        $ownerName = 'unknown';
                    }
                }

                $logger->error('Cannot write to ChurchCRM installation directory', [
                    'docRoot' => $docRoot,
                    'isWritable' => false,
                    'permissions' => substr(sprintf('%o', fileperms($docRoot)), -4),
                    'owner' => $ownerName,
                ]);
                throw new \Exception(gettext('Cannot write to ChurchCRM installation directory. Please check that the web server has write permissions.'));
            }

            // Create Upgrade directory if it doesn't exist
            if (!is_dir($upgradeDir)) {
                $logger->info('Creating Upgrade directory: ' . $upgradeDir);
                if (!@mkdir($upgradeDir, 0755, true)) {
                    $error = error_get_last();
                    $logger->error('Failed to create Upgrade directory', [
                        'upgradeDir' => $upgradeDir,
                        'lastError' => $error,
                    ]);
                    throw new \Exception(gettext('Failed to create Upgrade directory. Please check file permissions.'));
                }
            }

            $logger->info('Beginning hash validation on ' . $zipFilename);

            // Log detailed file information before attempting hash
            $fileExists = file_exists($zipFilename);
            $isReadable = is_readable($zipFilename);
            $fileSize = $fileExists ? filesize($zipFilename) : -1;
            $perms = $fileExists ? @fileperms($zipFilename) : false;
            $filePerms = ($perms !== false) ? substr(sprintf('%o', $perms), -4) : 'N/A';
            $currentUser = get_current_user();
            $fileOwner = 'unknown';
            // Only call posix_getpwuid if the function exists (not available on Windows)
            if ($fileExists && function_exists('posix_getpwuid')) {
                $pwuid = @posix_getpwuid(fileowner($zipFilename));
                $fileOwner = ($pwuid !== false && isset($pwuid['name'])) ? $pwuid['name'] : 'unknown';
            }
            $logger->debug('File pre-flight check', [
                'zipFilename' => $zipFilename,
                'fileExists' => $fileExists,
                'isReadable' => $isReadable,
                'fileSize' => $fileSize,
                'filePerms' => $filePerms,
                'fileOwner' => $fileOwner,
                'currentUser' => $currentUser,
                'currentUserId' => function_exists('posix_getuid') ? posix_getuid() : 'N/A',
                'fileOwnerId' => $fileExists ? fileowner($zipFilename) : -1,
            ]);

            $actualSha1 = sha1_file($zipFilename);

            // If sha1_file() returned false, log detailed diagnostic info
            if ($actualSha1 === false) {
                $lastError = error_get_last();
                $logger->error(
                    'sha1_file() returned false - hash calculation failed',
                    [
                        'zipFilename' => $zipFilename,
                        'expectedHash' => $sha1,
                        'actualHash' => false,
                        'fileExists' => $fileExists,
                        'isReadable' => $isReadable,
                        'fileSize' => $fileSize,
                        'filePerms' => $filePerms,
                        'fileOwner' => $fileOwner,
                        'currentUser' => $currentUser,
                        'lastError' => $lastError['message'] ?? 'none',
                        'lastErrorType' => $lastError['type'] ?? 'none',
                        'openBasedir' => ini_get('open_basedir') ?: 'not set',
                        'disabledFunctions' => ini_get('disable_functions') ?: 'none',
                        'memoryLimit' => ini_get('memory_limit'),
                        'uploadTmpDir' => ini_get('upload_tmp_dir') ?: sys_get_temp_dir(),
                    ]
                );
            }

            $serverSha1 = $_SESSION['upgrade_expected_sha1'][$zipFilename] ?? null;
            if ($serverSha1 !== null) {
                $sha1 = $serverSha1; // prefer server-recorded value
            }
            if ($sha1 !== $actualSha1) {
                $message = 'hash validation failure';
                $logger->error(
                    $message,
                    [
                        'zipFilename' => $zipFilename,
                        'expectedHash' => $sha1,
                        'actualHash' => $actualSha1,
                    ]
                );

                throw new \Exception($message);
            }

            $logger->info('Hash validation succeeded on ' . $zipFilename . ' Got: ' . $actualSha1);

            $zip = new \ZipArchive();
            $codeDeploySuccessful = false;

            $openResult = $zip->open($zipFilename);
            if ($openResult === true) {
                $logger->info('Extracting ' . $zipFilename . ' to: ' . $upgradeDir);

                $executionTime = new ExecutionTime();
                $isSuccessful = $zip->extractTo($upgradeDir);
                if (!$isSuccessful) {
                    $logger->error('Failed to extract upgrade archive', [
                        'zipFilename' => $zipFilename,
                        'upgradeDir' => $upgradeDir,
                        'diskFreeSpace' => disk_free_space($docRoot),
                    ]);
                    $zip->close();
                    throw new \Exception(gettext('Failed to extract upgrade archive. Please check disk space and file permissions.'));
                }

                $zip->close();

                $logger->info('Extraction completed.  Took:' . $executionTime->getMilliseconds());

                // Verify the extracted directory exists
                $extractedChurchCRM = $upgradeDir . '/churchcrm';
                if (!is_dir($extractedChurchCRM)) {
                    $logger->error('Extraction completed but expected directory not found', [
                        'upgradeDir' => $upgradeDir,
                        'expectedDir' => $extractedChurchCRM,
                        'upgradeDirContents' => @scandir($upgradeDir),
                    ]);
                    throw new \Exception(gettext('Extraction completed but upgrade files not found. The upgrade archive may be corrupted.'));
                }

                $logger->info('Moving extracted zip into place');

                $executionTime = new ExecutionTime();

                FileSystemUtils::moveDir($extractedChurchCRM, $docRoot);
                $codeDeploySuccessful = true;
                $logger->info('Move completed.  Took:' . $executionTime->getMilliseconds());

                // The move replaces every routing .htaccess with the packaged copy,
                // which has no RewriteBase. Stamp it from $sRootPath before the
                // database migration runs. See #10563.
                try {
                    HtaccessGenerator::generateAll();
                } catch (\Throwable $e) {
                    $logger->error('Failed to regenerate .htaccess RewriteBase', ['exception' => $e]);
                }
            } else {
                // ZipArchive::open() failed - log the error code and throw
                $logger->error('Failed to open upgrade archive', [
                    'zipFilename' => $zipFilename,
                    'errorCode' => $openResult,
                ]);
                throw new \Exception(gettext('Failed to open upgrade archive. The downloaded file may be corrupted.'));
            }
            $logger->info('Deleting zip archive: ' . $zipFilename);
            unlink($zipFilename);
            unset($_SESSION['upgrade_expected_sha1'][$zipFilename], $_SESSION['upgrade_target_version'][$zipFilename]);

            $logger->info('Upgrade process complete');

            // Only attempt to upgrade the database if the code deploy/move completed successfully
            if ($codeDeploySuccessful) {
                try {
                    $_SESSION['dbUpgradePending'] = true;
                    unset($_SESSION['dbUpgradeError']);
                    $logger->info('Database upgrade will continue in fresh requests after code deployment');

                    // Clean up the deployed tree before the database continuation requests.
                    $logger->info('Beginning automatic orphaned file cleanup');
                    $cleanupResult = AppIntegrityService::deleteOrphanedFiles();
                    $logger->info('Orphaned file cleanup completed', [
                        'deleted' => count($cleanupResult['deleted']),
                        'failed' => count($cleanupResult['failed']),
                    ]);

                    if (!empty($cleanupResult['failed'])) {
                        $logger->warning('Some orphaned files could not be deleted', [
                            'failedFiles' => $cleanupResult['failed'],
                            'errors' => $cleanupResult['errors'],
                        ]);
                    }
                } catch (\Exception $e) {
                    $logger->error('Automatic database upgrade failed: ' . $e->getMessage(), ['exception' => $e]);
                    // rethrow so the API caller is made aware of the failure
                    throw $e;
                }
            } else {
                $logger->warning('Skipping automatic database upgrade because code deployment did not complete successfully');
            }
        } finally {
            if ($archive !== false) {
                fclose($archive);
            }
            ini_set('display_errors', $displayErrors);
            self::$isUpgradeInProgress = false;
        }
    }

    /**
     * Fetch all stable releases from GitHub, cached in session under ChurchCRMAllStableReleases.
     * Returns releases sorted descending (newest first).
     *
     * @return ChurchCRMRelease[]
     */
    private static function fetchAllStableReleasesForPreview(): array
    {
        if (!empty($_SESSION['ChurchCRMAllStableReleases'])) {
            return $_SESSION['ChurchCRMAllStableReleases'];
        }

        $client = self::gitHubClient();
        try {
            $pager = new ResultPager($client);
            $gitHubReleases = $pager->fetchAll(
                $client->repo()->releases(),
                'all',
                [
                    self::GITHUB_USER_NAME,
                    self::GITHUB_REPOSITORY_NAME,
                    ['per_page' => 100],
                ]
            );
        } catch (\Exception $e) {
            LoggerUtils::getAppLogger()->warning('Failed to fetch all releases for preview', ['error' => $e->getMessage()]);
            return array_values(array_filter(
                $_SESSION['ChurchCRMReleases'] ?? [],
                fn (ChurchCRMRelease $r): bool => !$r->isPreRelease()
            ));
        }

        $stableReleases = [];
        foreach ($gitHubReleases as $r) {
            $release = new ChurchCRMRelease($r);
            if ($release->hasVersion() && !$release->isPreRelease()) {
                $stableReleases[] = $release;
            }
        }

        usort($stableReleases, fn (ChurchCRMRelease $a, ChurchCRMRelease $b): int => version_compare($b->__toString(), $a->__toString()));
        $_SESSION['ChurchCRMAllStableReleases'] = $stableReleases;
        return $stableReleases;
    }

    /**
     * Returns all stable releases newer than the installed version, sorted ascending.
     *
     * @return ChurchCRMRelease[]
     */
    public static function getReleasesAhead(string $installedVersionStr): array
    {
        $installedRelease = new ChurchCRMRelease(['name' => $installedVersionStr]);
        $allStable = self::fetchAllStableReleasesForPreview();

        $ahead = array_values(array_filter(
            $allStable,
            fn (ChurchCRMRelease $r): bool => version_compare($r->__toString(), $installedRelease->__toString()) > 0
        ));

        usort($ahead, fn (ChurchCRMRelease $a, ChurchCRMRelease $b): int => version_compare($a->__toString(), $b->__toString()));
        return $ahead;
    }

    /**
     * Find a fully-populated release object by version string (has download assets).
     */
    public static function getReleaseByVersion(string $version): ?ChurchCRMRelease
    {
        $allStable = self::fetchAllStableReleasesForPreview();
        foreach ($allStable as $release) {
            if ($release->__toString() === $version) {
                return $release;
            }
        }
        foreach ($_SESSION['ChurchCRMReleases'] ?? [] as $release) {
            if ($release->__toString() === $version) {
                return $release;
            }
        }
        return null;
    }

    /**
     * Download a specific release by version string.
     *
     * @return array Upgrade file information (fileName, fullPath, releaseNotes, sha1)
     * @throws \Exception
     */
    public static function downloadSpecificRelease(string $version): array
    {
        $release = self::getReleaseByVersion($version);
        if ($release === null) {
            throw new \Exception('Release ' . $version . ' not found in available releases.');
        }
        LoggerUtils::getAppLogger()->info('Downloading specific release: ' . $version);
        return self::downloadRelease($release);
    }

    /**
     * Build preview data for the "What's New" wizard step.
     * Returns next release notes, upgrade path (all releases ahead), version selector list,
     * and the latest known release's notes (shown when the system is already up to date).
     *
     * @return array{
     *   installedVersion: string,
     *   nextVersion: string|null,
     *   latestVersion: string,
     *   nextReleaseNotes: string,
     *   nextChangelogUrl: string|null,
     *   releasesAhead: int,
     *   upgradePath: array,
     *   latestReleaseNotes: string,
     *   latestChangelogUrl: string
     * }
     */
    public static function getUpgradePreviewData(): array
    {
        $installedVersionStr = \ChurchCRM\Utils\VersionUtils::getInstalledVersion();
        $installedRelease = new ChurchCRMRelease(['name' => $installedVersionStr]);

        if (empty($_SESSION['ChurchCRMReleases'])) {
            $_SESSION['ChurchCRMReleases'] = self::populateReleases();
        }

        $nextRelease = self::getNextReleaseStep($installedRelease);
        $releasesAhead = self::getReleasesAhead($installedVersionStr);

        // Detect the prerelease/dev-build case: installed version is strictly
        // ahead of the latest stable release known from GitHub.  In that case
        // getReleasesAhead() returns [] (nothing is strictly ahead of the
        // installed build) and getNextReleaseStep() also returns null, leaving
        // the wizard blank.  We treat latest stable as the "reinstall" target.
        $latestStable = !empty($_SESSION['ChurchCRMReleases']) ? $_SESSION['ChurchCRMReleases'][0] : null;
        $isAheadOfStable = false;

        if (empty($releasesAhead) && $latestStable !== null) {
            if (version_compare($installedVersionStr, $latestStable->__toString()) > 0) {
                // Running a prerelease/dev build ahead of latest stable.
                // Offer latest stable as a "reinstall" target.
                $isAheadOfStable = true;
                $nextRelease = $latestStable;
                // $releasesAhead stays [] — there truly are no releases strictly ahead.
            }
        }
        $githubBaseUrl = 'https://github.com/' . self::GITHUB_USER_NAME . '/' . self::GITHUB_REPOSITORY_NAME;
        $changelogBaseUrl = $githubBaseUrl . '/blob/master/changelog/';

        // Determine bump type relative to previous in the chain
        $pathEntries = [];
        $prevRelease = $installedRelease;
        foreach ($releasesAhead as $release) {
            if ($release->MAJOR > $prevRelease->MAJOR) {
                $type = 'major';
            } elseif ($release->MINOR > $prevRelease->MINOR) {
                $type = 'minor';
            } else {
                $type = 'patch';
            }
            $versionStr = $release->__toString();
            $pathEntries[] = [
                'version'      => $versionStr,
                'type'         => $type,
                'notes'        => $release->getReleaseNotes(),
                'changelogUrl' => $changelogBaseUrl . $versionStr . '.md',
                'isNext'       => $nextRelease !== null && $release->__toString() === $nextRelease->__toString(),
            ];
            $prevRelease = $release;
        }

        $nextVersionStr = $nextRelease !== null ? $nextRelease->__toString() : null;
        $latestVersionStr = !empty($releasesAhead)
            ? end($releasesAhead)->__toString()
            : ($latestStable !== null ? $latestStable->__toString() : $installedVersionStr);

        // Fetch notes for the latest known GitHub release so the frontend can display
        // them when the system is already up to date (releasesAhead === 0).
        // $latestStable is already computed above; reuse it here to avoid a redundant assignment.
        $latestReleaseNotes = $latestStable !== null ? $latestStable->getReleaseNotes() : '';
        // Use the version string from the actual latest release object so the changelog
        // URL stays accurate on dev builds where $installedVersionStr may be ahead of
        // any published stable release.
        $latestReleaseVersionStr = $latestStable !== null ? $latestStable->__toString() : $latestVersionStr;
        $latestChangelogUrl = $changelogBaseUrl . $latestReleaseVersionStr . '.md';

        return [
            'installedVersion' => $installedVersionStr,
            'nextVersion'      => $nextVersionStr,
            'latestVersion'    => $latestVersionStr,
            'nextReleaseNotes' => $nextRelease !== null ? $nextRelease->getReleaseNotes() : '',
            'nextChangelogUrl' => $nextVersionStr !== null ? $changelogBaseUrl . $nextVersionStr . '.md' : null,
            'releasesAhead'    => count($releasesAhead),
            'upgradePath'      => $pathEntries,
            'latestReleaseNotes' => $latestReleaseNotes,
            'latestChangelogUrl' => $latestChangelogUrl,
            'isAheadOfStable'    => $isAheadOfStable,
        ];
    }

    /**
     * Check if a system update is available for the current installation
     * Returns an array with 'available' (bool) and 'version' (ChurchCRMRelease|null) keys
     *
     * @return array{available: bool, version: ChurchCRMRelease|null, latestVersion: ChurchCRMRelease|null}
     */
    public static function checkSystemUpdateAvailable(): array
    {
        try {
            $logger = LoggerUtils::getAppLogger();
            $installedVersionString = VersionUtils::getInstalledVersion();
            
            $installedVersion = self::getReleaseFromString($installedVersionString);

            if (empty($_SESSION['ChurchCRMReleases'])) {
                $releases = self::populateReleases();
                $_SESSION['ChurchCRMReleases'] = $releases;
                $logger->debug('Populated releases cache with ' . count($releases) . ' releases');
            }
            
            // Get the latest release from GitHub
            $latestRelease = null;
            if (!empty($_SESSION['ChurchCRMReleases'])) {
                $latestRelease = $_SESSION['ChurchCRMReleases'][0] ?? null;
            }
            
            if ($latestRelease === null) {
                $logger->debug('No releases available from GitHub cache');
            }
            
            $logger->debug('Update check: installed=' . $installedVersion->__toString() 
                . ' (MAJOR=' . $installedVersion->MAJOR . ' MINOR=' . $installedVersion->MINOR . ' PATCH=' . $installedVersion->PATCH . ')'
                . ', latest=' . ($latestRelease ? $latestRelease->__toString() : 'null')
                . ($latestRelease ? ' (MAJOR=' . $latestRelease->MAJOR . ' MINOR=' . $latestRelease->MINOR . ' PATCH=' . $latestRelease->PATCH . ')' : ''));
            
            $isCurrent = self::isReleaseCurrent($installedVersion);
            $logger->debug('isCurrent=' . ($isCurrent ? 'true' : 'false'));
            
            if (!$isCurrent) {
                $nextRelease = self::getNextReleaseStep($installedVersion);
                if (null !== $nextRelease) {
                    $logger->info('System update available', [
                        'currentVersion' => $installedVersionString,
                        'availableVersion' => $nextRelease->__toString(),
                        'latestVersion' => $latestRelease ? $latestRelease->__toString() : null
                    ]);
                    return [
                        'available' => true,
                        'version' => $nextRelease,
                        'latestVersion' => $latestRelease
                    ];
                }
            } else {
                $logger->debug('System is current - no update needed. latestVersion=' . ($latestRelease ? $latestRelease->__toString() : 'null'));
            }

            return [
                'available' => false,
                'version' => null,
                'latestVersion' => $latestRelease
            ];
        } catch (\Exception $e) {
            LoggerUtils::getAppLogger()->warning('Failed to check for system updates', ['exception' => $e]);
            return [
                'available' => false,
                'version' => null,
                'latestVersion' => null
            ];
        }
    }
}
