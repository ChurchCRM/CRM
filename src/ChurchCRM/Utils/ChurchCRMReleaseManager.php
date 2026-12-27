<?php

namespace ChurchCRM\Utils;

use ChurchCRM\dto\ChurchCRMRelease;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Remote\CentralServices;
use ChurchCRM\Utils\FileSystemUtils;
use ChurchCRM\Service\AppIntegrityService;
use ChurchCRM\Service\ReleaseEmailService;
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

    private const string RELEASE_DOWNLOAD_PREFIX = 'churchcrm-release-';
    private const int RELEASE_DOWNLOAD_TTL = 86400;

    /** @var bool true when an upgrade is in progress */
    private static ?bool $isUpgradeInProgress = null;

    private const int RELEASE_CACHE_TTL = 3600;
    private const int RELEASE_RETRY_DELAY = 900;
    private const string ALL_STABLE_CACHE = 'releases-all-stable';
    private const string RELEASE_SUMMARY_CACHE = 'release-summary';
    private const int RELEASE_SUMMARY_TTL = 300;

    public static function refreshReleaseSummary(): void
    {
        $url = CentralServices::RELEASE_SUMMARY_URL;
        if (InstallCache::get(self::RELEASE_SUMMARY_CACHE, $url) !== null) {
            return;
        }

        InstallCache::put(self::RELEASE_SUMMARY_CACHE, self::fetchReleaseSummary($url), self::RELEASE_SUMMARY_TTL, $url);
    }

    private static function fetchReleaseSummary(string $url): array
    {
        $context = stream_context_create(['http' => ['timeout' => 5]]);
        $contents = @file_get_contents($url, false, $context);
        $releases = $contents === false ? null : (json_decode($contents, true)['releases'] ?? null);
        if (!is_array($releases) || !array_is_list($releases)) {
            return [];
        }

        $byVersion = [];
        foreach ($releases as $release) {
            $version = $release['version'] ?? null;
            $headlines = $release['headlines'] ?? null;
            if (!is_string($version) || preg_match('/\A\d+\.\d+\.\d+\z/', $version) !== 1
                || isset($byVersion[$version])
                || DateTimeUtils::parseIsoDate($release['date'] ?? null) === ''
                || !is_bool($release['security'] ?? null)
                || !is_array($headlines) || !array_is_list($headlines) || $headlines === [] || count($headlines) > 4
                || !array_all($headlines, fn ($headline): bool => is_string($headline) && trim($headline) !== '')
            ) {
                return [];
            }
            $byVersion[$version] = [
                'version' => $version,
                'date' => $release['date'],
                'security' => $release['security'],
                'headlines' => $headlines,
            ];
        }

        uksort($byVersion, fn (string $a, string $b): int => version_compare($b, $a));

        return array_values($byVersion);
    }

    /**
     * Keep the last fetched summary available during a session. Sign-in refreshes expired data.
     *
     * @return array{releasesBehind: int, security: bool, releases: list<array{version: string, date: string, security: bool, headlines: list<string>}>}|null
     */
    public static function getCachedReleaseSummary(?string $installedVersion = null): ?array
    {
        $releases = InstallCache::get(self::RELEASE_SUMMARY_CACHE, CentralServices::RELEASE_SUMMARY_URL, allowExpired: true) ?? [];
        if ($releases === []) {
            return null;
        }
        $installedVersion = ltrim($installedVersion ?? VersionUtils::getInstalledVersion(), 'vV');
        $missed = array_values(array_filter($releases, fn (array $release): bool => version_compare($release['version'], $installedVersion, '>')));
        if ($missed === []) {
            return null;
        }

        return [
            'releasesBehind' => count($missed),
            'security' => array_any($missed, fn (array $release): bool => $release['security']),
            'releases' => $missed,
        ];
    }

    public static function getCachedReleaseDate(string $version): ?string
    {
        $releases = InstallCache::get(self::RELEASE_SUMMARY_CACHE, CentralServices::RELEASE_SUMMARY_URL, allowExpired: true) ?? [];
        foreach ($releases as $release) {
            if ($release['version'] === $version) {
                return $release['date'];
            }
        }
        return null;
    }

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
    private static function readReleaseCache(string $file): array
    {
        $contents = is_file($file) ? @file_get_contents($file) : false;
        $cached = $contents === false ? [] : @unserialize($contents, ['allowed_classes' => [ChurchCRMRelease::class]]);
        if (!is_array($cached) || !array_is_list($cached) || !array_all($cached, fn ($release): bool => $release instanceof ChurchCRMRelease)) {
            return [];
        }

        return $cached;
    }

    /**
     * The newest release in the shared cache. Never fetches.
     */
    public static function getCachedLatestRelease(): ?ChurchCRMRelease
    {
        return self::readReleaseCache(self::releaseCacheFile(SystemConfig::getBooleanValue('bAllowPrereleaseUpgrade')))[0] ?? null;
    }

    /**
     * The upgrade the installed version should take according to the shared
     * cache. Never fetches, so it is safe on every page render.
     */
    public static function getCachedUpdate(): ?ChurchCRMRelease
    {
        $releases = self::readReleaseCache(self::releaseCacheFile(SystemConfig::getBooleanValue('bAllowPrereleaseUpgrade')));
        if ($releases === []) {
            return null;
        }

        $installed = new ChurchCRMRelease(['name' => VersionUtils::getInstalledVersion()]);
        if ($releases[0]->equals($installed)) {
            return null;
        }

        return self::getReleaseNextPatch($releases, $installed)
            ?? self::getReleaseNextMinor($releases, $installed)
            ?? self::getReleaseNextMajor($releases, $installed);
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
            $cached = self::readReleaseCache($file);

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
            LoggerUtils::getAppLogger()->warning('Failed to fetch releases from GitHub API', ['allowPrerelease' => $allowPrerelease, 'error' => $e->getMessage()]);
            return null;
        }
    }

    public static function getLatestRelease(): ?ChurchCRMRelease
    {
        return self::populateReleases()[0] ?? null;
    }

    public static function checkForUpdates(): void
    {
        $logger = LoggerUtils::getAppLogger();
        $logger->debug('checkForUpdates() called');
        $releases = self::populateReleases(forceRefresh: true);
        if (isset($releases[0])) {
            ReleaseEmailService::recordAvailableVersion(VersionUtils::getInstalledVersion(), (string) $releases[0]);
        }
        InstallCache::forget(self::ALL_STABLE_CACHE);
        $logger->debug('checkForUpdates() complete - ' . count($releases) . ' releases cached');
    }

    public static function isReleaseCurrent(ChurchCRMRelease $Release): bool
    {
        $releases = self::populateReleases();

        if ($releases === []) {
            // If still empty (no releases found), assume current
            return true;
        }
        
        $CurrentRelease = $releases[0];
        $isEqual = $CurrentRelease->equals($Release);
        
        LoggerUtils::getAppLogger()->debug('isReleaseCurrent comparison: Release=' . $Release->__toString() 
            . ' (MAJOR=' . $Release->MAJOR . ' MINOR=' . $Release->MINOR . ' PATCH=' . $Release->PATCH . ')'
            . ' vs CurrentRelease=' . $CurrentRelease->__toString()
            . ' (MAJOR=' . $CurrentRelease->MAJOR . ' MINOR=' . $CurrentRelease->MINOR . ' PATCH=' . $CurrentRelease->PATCH . ')'
            . ' equals=' . ($isEqual ? 'true' : 'false'));

        return $isEqual;
    }

    /**
     * @param array<int, mixed> $eligibleUpgradeTargetReleases
     */
    private static function getHighestReleaseInArray(array $eligibleUpgradeTargetReleases)
    {
        if (count($eligibleUpgradeTargetReleases) > 0) {
            usort($eligibleUpgradeTargetReleases, fn (ChurchCRMRelease $a, ChurchCRMRelease $b): int => version_compare($b->__toString(), $a->__toString()));
            return $eligibleUpgradeTargetReleases[0];
        }

        return null;
    }

    /**
     * @param ChurchCRMRelease[] $rs
     */
    private static function getReleaseNextPatch(array $rs, ChurchCRMRelease $currentRelease)
    {
        $eligibleUpgradeTargetReleases = array_values(array_filter($rs, function (ChurchCRMRelease $r) use ($currentRelease): bool {
            return ($r->MAJOR === $currentRelease->MAJOR) && ($r->MINOR === $currentRelease->MINOR) && ($r->PATCH > $currentRelease->PATCH);
        }));

        return self::getHighestReleaseInArray($eligibleUpgradeTargetReleases);
    }

    /**
     * @param ChurchCRMRelease[] $rs
     */
    private static function getReleaseNextMinor(array $rs, ChurchCRMRelease $currentRelease)
    {
        $eligibleUpgradeTargetReleases = array_values(array_filter($rs, function (ChurchCRMRelease $r) use ($currentRelease): bool {
            return ($r->MAJOR === $currentRelease->MAJOR) && ($r->MINOR > $currentRelease->MINOR);
        }));

        return self::getHighestReleaseInArray($eligibleUpgradeTargetReleases);
    }

    /**
     * @param ChurchCRMRelease[] $rs
     */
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
        
        $rs = self::populateReleases();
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
            $logger->warning('Could not identify a suitable upgrade target release', ['current' => (string) $currentRelease, 'highest' => !empty($rs) ? (string) $rs[0] : null]);
            return null;
        }

        return $nextStepRelease;
    }

    public static function downloadLatestRelease(): array
    {
        // Get the latest release (first in the array since it's sorted)
        $releases = self::populateReleases();
        if ($releases === []) {
            throw new \Exception('No releases available from GitHub.');
        }

        $latestRelease = $releases[0];
        LoggerUtils::getAppLogger()->info('Downloading latest release: ' . $latestRelease);

        return ChurchCRMReleaseManager::downloadRelease($latestRelease);
    }

    public static function downloadRelease(ChurchCRMRelease $release): array
    {
        $logger = LoggerUtils::getAppLogger();
        $logger->info('Downloading release: ' . $release);
        self::assertNotDowngrade((string) $release);
        $publishedSha256 = $release->getPublishedSha256();
        if ($publishedSha256 === null) {
            throw new \RuntimeException(gettext('This release has no published checksum, so it cannot be verified. Download it from GitHub and upgrade manually.'));
        }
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
        $sha256 = false;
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
                $logger->warning('Download attempt failed, retrying', ['attempt' => $attempt, 'url' => $url, 'error' => $error]);
                sleep($attempt);
            }

            $hash = hash_init('sha256');
            if (!rewind($file) || @hash_update_stream($hash, $file) !== $downloadSize) {
                throw new \RuntimeException($saveError);
            }
            $sha256 = hash_final($hash);
            if (!hash_equals($publishedSha256, $sha256)) {
                $logger->error('Downloaded release does not match its published checksum', [
                    'url' => $url,
                    'expectedHash' => $publishedSha256,
                    'actualHash' => $sha256,
                ]);
                $sha256 = false;
                throw new \RuntimeException(gettext('The downloaded release does not match its published checksum. Please try again.'));
            }
        } finally {
            if ($sha256 === false) {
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
        $returnFile['version'] = (string) $release;
        $returnFile['sha256'] = $sha256;
        $_SESSION['upgrade_expected_sha256'][$destPath] = $sha256;
        $_SESSION['upgrade_target_version'][$destPath] = (string) $release;
        $logger->info('SHA-256 hash for ' . $returnFile['fullPath'] . ': ' . $returnFile['sha256']);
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
                    unset($_SESSION['upgrade_expected_sha256'][$path], $_SESSION['upgrade_target_version'][$path]);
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
            $logger = LoggerUtils::getAppLogger();
            // The fatal-telemetry shutdown callback runs before this one and
            // its work can overwrite error_get_last() with a suppressed
            // warning, so prefer the fatal snapshot it captured first.
            $error = TelemetryService::lastFatalError() ?? error_get_last();
            if ($error !== null && in_array($error['type'], TelemetryService::FATAL_ERROR_TYPES, true)) {
                $reason = 'Fatal error: ' . TelemetryService::scrubFatalMessage($error['message']);
                $logger->error('Upgrade stopped by a fatal error', ['error' => $error['message']]);
            } else {
                $reason = 'Maximum execution time threshold exceeded: ' . ini_get('max_execution_time') . '.';
                $logger->warning('Maximum execution time threshold exceeded', ['maxExecutionTime' => ini_get('max_execution_time')]);
            }

            // Discard any output already buffered (e.g. by the do-upgrade route's
            // output-buffering guard) so this is the only thing in the response body.
            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            echo \json_encode([
                'code'    => 500,
                'message' => $reason . '  This ChurchCRM installation may now be in an unstable state.  Please review the Documentation at https://docs.churchcrm.io/administration/troubleshooting',
            ]);
        }
    }

    private static function assertNotDowngrade(string $targetVersion): void
    {
        if (version_compare($targetVersion, VersionUtils::getInstalledVersion()) < 0) {
            throw new \RuntimeException(gettext('This release is older than the installed version. Downgrades are not supported.'));
        }
    }

    /**
     * Apply an archive downloaded in this session. The digest and version recorded at download
     * are the only accepted values; the request names the version the administrator chose.
     */
    public static function doUpgrade(string $zipFilename, string $chosenVersion): void
    {
        if (\ChurchCRM\Service\UpgradeService::isContainerInstall()) {
            throw new \RuntimeException(gettext('This installation runs in a container. Pull the new image instead of upgrading in place.'));
        }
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
        $startedVersion = null;
        $codeDeploySuccessful = false;
        try {
            if ($archive === false || !@flock($archive, LOCK_SH | LOCK_NB)) {
                throw new \RuntimeException('Could not lock the upgrade archive: ' . $zipFilename);
            }
            clearstatcache(true, $zipFilename);
            $expectedSha256 = $_SESSION['upgrade_expected_sha256'][$zipFilename] ?? null;
            $targetVersion = $_SESSION['upgrade_target_version'][$zipFilename] ?? null;
            if (!is_string($expectedSha256) || !is_string($targetVersion)) {
                throw new \RuntimeException('No verified download is recorded for this archive in this session');
            }
            if ($targetVersion !== $chosenVersion) {
                throw new \RuntimeException('The archive was downloaded for version ' . $targetVersion . ', not ' . $chosenVersion);
            }
            self::assertNotDowngrade($targetVersion);

            $logger->info('Beginning hash validation on ' . $zipFilename);
            $actualSha256 = hash_file('sha256', $zipFilename);
            if ($actualSha256 === false || !hash_equals($expectedSha256, $actualSha256)) {
                $logger->error('hash validation failure', [
                    'zipFilename' => $zipFilename,
                    'expectedHash' => $expectedSha256,
                    'actualHash' => $actualSha256,
                    'lastError' => error_get_last()['message'] ?? 'none',
                ]);
                throw new \Exception('hash validation failure');
            }
            $logger->info('Hash validation succeeded on ' . $zipFilename . ' Got: ' . $actualSha256);

            // Sent before the code is replaced, while the installed version is still the old one.
            TelemetryService::captureUpgradeStarted($targetVersion);
            $startedVersion = $targetVersion;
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

            $zip = new \ZipArchive();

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
            unset($_SESSION['upgrade_expected_sha256'][$zipFilename], $_SESSION['upgrade_target_version'][$zipFilename]);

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
                    $logger->error('Automatic database upgrade failed', ['exception' => $e]);
                    // rethrow so the API caller is made aware of the failure
                    throw $e;
                }
            } else {
                $logger->warning('Skipping automatic database upgrade because code deployment did not complete successfully');
            }
        } catch (\Throwable $e) {
            if ($startedVersion !== null && !$codeDeploySuccessful) {
                TelemetryService::captureUpgradeFailure($startedVersion, 'files_not_replaced');
            }
            throw $e;
        } finally {
            if ($archive !== false) {
                fclose($archive);
            }
            ini_set('display_errors', $displayErrors);
            self::$isUpgradeInProgress = false;
        }
    }

    /**
     * Fetch all stable releases from GitHub, cached install-wide.
     * Returns releases sorted descending (newest first).
     *
     * @return ChurchCRMRelease[]
     */
    private static function fetchAllStableReleasesForPreview(): array
    {
        $cached = InstallCache::get(self::ALL_STABLE_CACHE, allowedClasses: [ChurchCRMRelease::class]);
        if ($cached !== null && $cached !== []) {
            return $cached;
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
                self::populateReleases(),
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
        InstallCache::put(self::ALL_STABLE_CACHE, $stableReleases, self::RELEASE_CACHE_TTL);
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
        foreach (self::populateReleases() as $release) {
            if ($release->__toString() === $version) {
                return $release;
            }
        }
        return null;
    }

    /**
     * Download a specific release by version string.
     *
     * @return array Upgrade file information (fileName, fullPath, releaseNotes, version, sha256)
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

        $nextRelease = self::getNextReleaseStep($installedRelease);
        $releasesAhead = self::getReleasesAhead($installedVersionStr);

        // Detect the prerelease/dev-build case: installed version is strictly
        // ahead of the latest stable release known from GitHub.  In that case
        // getReleasesAhead() returns [] (nothing is strictly ahead of the
        // installed build) and getNextReleaseStep() also returns null, leaving
        // the wizard blank.  We treat latest stable as the "reinstall" target.
        $latestStable = self::populateReleases()[0] ?? null;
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

        $nextVersionStr = $nextRelease?->__toString();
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
            
            $installedVersion = new ChurchCRMRelease(['name' => $installedVersionString]);

            // Get the latest release from GitHub
            $latestRelease = self::populateReleases()[0] ?? null;
            if ($latestRelease !== null) {
                ReleaseEmailService::recordAvailableVersion($installedVersionString, (string) $latestRelease);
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
