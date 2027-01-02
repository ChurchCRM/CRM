<?php

namespace ChurchCRM\Service;

use ChurchCRM\data\Countries;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Plugin\ApprovedPluginRegistry;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Utils\SystemIdentity;
use ChurchCRM\Utils\VersionUtils;
use Monolog\Level;
use Monolog\LogRecord;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Ramsey\Uuid\Uuid;

require_once __DIR__ . '/../../Include/PostHogProject.php';

class TelemetryService
{
    // The shared PostHog project (src/Include/PostHogProject.php) — not user-configurable.
    public const POSTHOG_KEY      = \POSTHOG_PROJECT_KEY;
    public const POSTHOG_ENDPOINT = \POSTHOG_PROJECT_HOST;
    public const POSTHOG_CAPTURE_ENDPOINT = self::POSTHOG_ENDPOINT . '/i/v0/e/';

    // Collection levels stored in sTelemetryLevel.
    public const LEVEL_DEFAULT = 'default';
    public const LEVEL_FULL = 'full';

    // The shared development system ID: an install carrying it is a dev system,
    // never a church, whatever its stored profile says.
    private const string DEV_SYSTEM_ID = 'dev-churchcrm-testing';

    // Environment variable a channel that cannot write config itself (Docker, a
    // hosting panel) uses to name the install source at install time.
    private const string INSTALL_SOURCE_ENV_VAR = 'CHURCHCRM_INSTALL_SOURCE';
    private const int PLUGIN_ID_LIMIT = 100;
    private const int CAPTURE_TIMEOUT_SECONDS = 5;

    private static array $installProfileCache = [];
    private static ?string $logDedupeDirectory = null;
    private static ?string $fallbackMarkerDirectory = null;
    /** @var (\Closure(): ?string)|null */
    private static ?\Closure $containerResolver = null;
    private static ?bool $gitCheckoutOverride = null;
    private static ?string $captureEndpointOverride = null;
    /** @var list<callable(): void> */
    private static array $deferredQueue = [];
    private static bool $shutdownRegistered = false;
    /** @var array{type:int,message:string,file:string,line:int}|null */
    private static ?array $lastFatalError = null;

    /** Public demo hosts (Softaculous) run real installs without our demo data; classify them by host. */
    public static function isKnownDemoHost(string $host): bool
    {
        $host = strtolower(explode(':', $host, 2)[0]);

        return $host === 'softaculous.com' || str_ends_with($host, '.softaculous.com');
    }

    public static function resolveInstallProfile(string $storedProfile, bool $testOverride, bool $demoHost = false, bool $devSystemId = false, bool $gitCheckout = false): string
    {
        // CI sets CI or CONTINUOUS_INTEGRATION, and local checkouts carry .git; a shipped release has neither.
        if ($testOverride || $devSystemId || $gitCheckout || self::isContinuousIntegration()) {
            return 'test';
        }
        if ($demoHost && $storedProfile !== 'test') {
            return 'demo';
        }

        return in_array($storedProfile, ['production', 'demo', 'test'], true) ? $storedProfile : 'production';
    }

    public static function installProfile(): string
    {
        $testOverride = getenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY') === '1' || getenv('PHP_TEST_DISPOSABLE_DB') === '1';
        try {
            $storedProfile = SystemConfig::isInitialized() ? SystemConfig::getValue('sInstallDataProfile') : '';
        } catch (\Throwable) {
            $storedProfile = '';
        }
        $storedProfile = is_string($storedProfile) ? $storedProfile : '';

        // Config can initialize during setup or change during a demo import in this request.
        $demoHost = self::isKnownDemoHost((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $devSystemId = SystemIdentity::read() === self::DEV_SYSTEM_ID;
        $gitCheckout = self::isGitCheckout();
        $continuousIntegration = self::isContinuousIntegration();
        $key = ($testOverride ? 'test:' : 'stored:') . $storedProfile . ($demoHost ? ':host' : '') . ($devSystemId ? ':devid' : '') . ($gitCheckout ? ':git' : '') . ($continuousIntegration ? ':ci' : '');
        return self::$installProfileCache[$key] ??= self::resolveInstallProfile($storedProfile, $testOverride, $demoHost, $devSystemId, $gitCheckout);
    }

    private static function isGitCheckout(): bool
    {
        return self::$gitCheckoutOverride ?? file_exists(dirname(__DIR__, 3) . '/.git');
    }

    /** True when this process is a CI runner. Empty, 0, and false are not. */
    private static function isContinuousIntegration(): bool
    {
        foreach (['CI', 'CONTINUOUS_INTEGRATION'] as $name) {
            $value = self::environmentValue($name);
            if ($value !== null && !in_array(strtolower($value), ['', '0', 'false'], true)) {
                return true;
            }
        }

        return false;
    }

    private static function environmentValue(string $name): ?string
    {
        $value = getenv($name);
        if (!is_string($value)) {
            foreach ([$_ENV, $_SERVER] as $source) {
                if (isset($source[$name]) && is_string($source[$name])) {
                    $value = $source[$name];
                    break;
                }
            }
        }

        return is_string($value) ? trim($value) : null;
    }

    /**
     * Stamp the install source from the CHURCHCRM_INSTALL_SOURCE environment variable.
     *
     * Called from Bootstrapper until a marker exists: on the first bootstrap of a new
     * install, before the first lifecycle event, or on the first request after an
     * existing install gains the variable (such as a Docker image upgrade). A
     * marker an installer wrote itself (Softaculous writes sInstallSource directly)
     * always wins and is never overwritten: this is one-time install provenance, not
     * runtime configuration, and nothing reads the variable after the stamp.
     */
    public static function stampInstallSourceFromEnvironment(): void
    {
        try {
            if (!SystemConfig::isInitialized()) {
                return;
            }
            $stored = SystemConfig::getValue('sInstallSource');
            if (is_string($stored) && trim($stored) !== '') {
                return;
            }
            $source = self::environmentValue(self::INSTALL_SOURCE_ENV_VAR);
            if ($source === null || $source === '') {
                return;
            }
            SystemConfig::setValue('sInstallSource', $source);
        } catch (\Throwable) {
            // Provenance must never break bootstrap.
        }
    }

    public static function stampWizardInstallSource(): void
    {
        try {
            if (SystemConfig::isInitialized() && trim((string) SystemConfig::getValue('sInstallSource')) === '') {
                $fallback = self::environmentValue(self::INSTALL_SOURCE_ENV_VAR);
                if ($fallback === null || $fallback === '') {
                    $fallback = self::container() ?? 'wizard';
                }
                SystemConfig::setValue('sInstallSource', $fallback);
            }
        } catch (\Throwable) {
            // Lifecycle provenance is best-effort during bootstrap.
        }
    }

    private static function baseLevel(): string
    {
        try {
            return self::getLevel();
        } catch (\Throwable) {
            return self::LEVEL_DEFAULT;
        }
    }

    public static function getLevel(): string
    {
        return SystemConfig::getValue('sTelemetryLevel') === self::LEVEL_FULL
            ? self::LEVEL_FULL
            : self::LEVEL_DEFAULT;
    }

    public static function isEnabled(): bool
    {
        return true;
    }

    /** True only at 'full' level — page views are high-volume, opt-in extra. */
    public static function capturesPageViews(): bool
    {
        return self::getLevel() === self::LEVEL_FULL;
    }

    /** Until an administrator chooses a level it is empty, which means Default. */
    public static function isLevelChosen(): bool
    {
        return SystemConfig::getValue('sTelemetryLevel') !== '';
    }

    /** One a day per install: the version, server and size behind every count of ChurchCRM installs. */
    public static function captureHeartbeat(): void
    {
        self::captureDaily('heartbeat', 'heartbeat', static fn (): array =>
            self::heartbeatProperties(VersionUtils::getInstalledVersion()) + ['telemetry_level' => self::getLevel()]);
    }

    /** The database starts moving to the release whose files are in place, however they got there. */
    public static function captureUpgradeStarted(string $fromVersion, string $toVersion): void
    {
        self::captureDaily('upgrade_started', 'upgrade_started|' . $toVersion, static fn (): array =>
            ['from_version' => $fromVersion, 'to_version' => $toVersion] + self::lifecycleProperties($fromVersion));
    }

    /** The database has reached the installed release. */
    public static function captureUpgradeCompleted(string $fromVersion, string $toVersion): void
    {
        self::captureDaily('upgrade_completed', 'upgrade_completed|' . $toVersion, static fn (): array =>
            ['from_version' => $fromVersion, 'to_version' => $toVersion] + self::lifecycleProperties($toVersion) + self::pluginProperties());
    }

    /**
     * The wizard is shown; once a day, however often the page is reloaded.
     * Config is not loaded yet, so the shared payload cannot know the wizard's language.
     */
    public static function captureSetupStarted(string $renderedLocale): void
    {
        self::captureDaily('setup_started', 'setup_started', static fn (): array =>
            ['locale' => $renderedLocale] + self::lifecycleProperties(VersionUtils::getInstalledVersion()));
    }

    /** A request built the schema into an empty database. Every install method reports it, split by setup_method. */
    public static function captureSetupCompleted(bool $installedByWizard): void
    {
        $properties = ['setup_method' => self::setupMethod($installedByWizard)];
        $unconfiguredId = self::unconfiguredInstallId();
        if ($unconfiguredId !== null && $unconfiguredId !== self::installId()) {
            $properties['unconfigured_id'] = $unconfiguredId;
        }
        self::captureDaily('setup_completed', 'setup_completed', static fn (): array => $properties + self::lifecycleProperties(VersionUtils::getInstalledVersion()));
    }

    /**
     * How this install got its configuration: the setup wizard, environment values
     * (a Docker or PaaS image writes Config.php from CHURCHCRM_DB_HOST), or an
     * installer or hand-written config file.
     */
    private static function setupMethod(bool $installedByWizard): string
    {
        if ($installedByWizard) {
            return 'wizard';
        }
        $dbHost = self::environmentValue('CHURCHCRM_DB_HOST');
        if ($dbHost !== null && $dbHost !== '') {
            return 'env';
        }
        $source = strtolower(self::installSource() ?? '');
        if (in_array($source, ['docker', 'podman'], true) || self::container() !== null) {
            return 'env';
        }

        return 'installer';
    }

    /** The administrator cleared the database to start again. */
    public static function captureStartFresh(): void
    {
        self::captureDaily('start_fresh_completed', 'start_fresh_completed', static fn (): array => self::lifecycleProperties(VersionUtils::getInstalledVersion()));
    }

    public static function captureRestoreCompleted(bool $intoFreshInstall): void
    {
        self::captureDaily('restore_completed', 'restore_completed', static fn (): array => [
            'into_fresh_install' => $intoFreshInstall,
        ] + self::lifecycleProperties(VersionUtils::getInstalledVersion()));
    }

    /** Fixed values only: the import that completed. */
    public const IMPORT_TYPES = ['people', 'roster', 'finance'];

    public static function captureImportCompleted(string $importType): void
    {
        if (in_array($importType, self::IMPORT_TYPES, true)) {
            self::captureDaily('import_completed', 'import_completed|' . $importType, static fn (): array => [
                'import_type' => $importType,
            ] + self::lifecycleProperties(VersionUtils::getInstalledVersion()));
        }
    }

    /**
     * Fire a page_view event. Only sent at LEVEL_FULL.
     * Pass the Slim route pattern (e.g. /people/person/{id}), never a raw URL.
     */
    public static function capturePageView(string $routePattern): void
    {
        if (!self::capturesPageViews()) {
            return;
        }
        self::capture('page_view', array_merge(self::baseProperties(), [
            'route' => self::normalizePageRoute($routePattern, SystemURLs::getRootPath()),
        ]), isPageView: true);
    }

    private static function normalizePageRoute(string $route, string $rootPath): string
    {
        $path = parse_url($route, PHP_URL_PATH);
        $route = is_string($path) && $path !== '' ? rawurldecode($path) : '/';
        $rootPath = rtrim($rootPath, '/');

        if ($rootPath !== '' && ($route === $rootPath || str_starts_with($route, $rootPath . '/'))) {
            $route = substr($route, strlen($rootPath)) ?: '/';
        }

        return preg_replace('#(?<=/)[0-9]+(?=/|$)#', '{id}', $route) ?? '/';
    }

    public const UPDATE_NOTICE_TARGETS = ['upgrade', 'release_notes'];

    /** The header update notice rendered. The caller limits this to once per user session per version. */
    public static function captureUpdateNoticeShown(string $availableVersion, bool $isAdmin): void
    {
        self::captureUpdateNotice('update_notice_shown', $availableVersion, $isAdmin);
    }

    /** A user followed the notice to the upgrade page or the release notes. */
    public static function captureUpdateNoticeClicked(string $availableVersion, bool $isAdmin, string $target): void
    {
        if (!in_array($target, self::UPDATE_NOTICE_TARGETS, true)) {
            return;
        }
        self::captureUpdateNotice('update_notice_clicked', $availableVersion, $isAdmin, ['target' => $target]);
    }

    private static function captureUpdateNotice(string $event, string $availableVersion, bool $isAdmin, array $extra = []): void
    {
        try {
            if (in_array(self::installProfile(), ['test', 'demo'], true)) {
                return;
            }
            self::capture($event, array_merge(
                [
                    '$lib' => 'churchcrm-php',
                    'crm_version' => VersionUtils::getInstalledVersion(),
                    'available_version' => $availableVersion,
                    'is_admin' => $isAdmin,
                ],
                $extra,
            ));
        } catch (\Throwable $e) {
            error_log('TelemetryService::captureUpdateNotice failed: ' . $e->getMessage());
        }
    }

    /** Most page_not_found events one install sends in a UTC day. */
    private const int NOT_FOUND_DAILY_CAP = 50;

    /** Segments of a missing page's path that are kept; deeper ones are dropped. */
    private const int NOT_FOUND_MAX_SEGMENTS = 6;

    /**
     * The only path segments a missing page's path keeps as they are: the app's own route folders. Anything else
     * (a surname, a phone number, a record name) becomes {other}, so a church's data cannot reach telemetry.
     */
    private const array NOT_FOUND_KNOWN_SEGMENTS = [
        'account', 'admin', 'api', 'cli', 'event', 'external', 'finance', 'fundraiser', 'groups',
        'kiosk', 'locale', 'locations', 'logs', 'ministries', 'people', 'plugins', 'portal', 'search', 'session', 'setup',
        'skin', 'system', 'templates', 'v2',
    ];

    /** Fixed codes only: a free-text reason could carry details of a church's installation. */
    private const array INSTALL_FAILURE_REASONS = [
        'schema_import_failed',
        'database_unreachable',
        'database_host_unreachable',
        'database_login_rejected',
        'database_not_found',
        'database_access_denied',
        'config_not_writable',
        'config_invalid',
        'database_below_minimum',
    ];

    /** The MySQL error number behind a failed connection, or 0 when none is given. */
    public static function databaseErrorCode(\Throwable $e): int
    {
        // A failed host lookup raises a warning without a number beneath the exception that has one.
        do {
            if ($e instanceof \PDOException && isset($e->errorInfo[1])) {
                return (int) $e->errorInfo[1];
            }
            if (preg_match('/\[(\d{3,4})\]/', $e->getMessage(), $matches) === 1) {
                return (int) $matches[1];
            }
        } while ($e = $e->getPrevious());

        return 0;
    }

    /** Maps a MySQL client or server error number to a fixed failure reason. */
    public static function databaseFailureReason(int $errorCode): string
    {
        return match (true) {
            $errorCode === 1045 => 'database_login_rejected',
            // 1044: the password was accepted but the account has no rights on that database.
            $errorCode === 1044 => 'database_access_denied',
            $errorCode === 1049 => 'database_not_found',
            in_array($errorCode, [2001, 2002, 2003, 2005, 2006, 2013], true) => 'database_host_unreachable',
            default => 'database_unreachable',
        };
    }

    /**
     * A failed first install has no configuration yet, but it has the system ID file, so its attempts and the
     * install that finally succeeds share one ID. Sent at every level, once per install, reason and UTC day,
     * so a church that retries a typo five times counts once.
     */
    public static function captureInstallFailure(string $reason, ?string $serverVersion = null, ?int $databaseErrorCode = null): void
    {
        $reason = in_array($reason, self::INSTALL_FAILURE_REASONS, true) ? $reason : 'other';
        self::captureDaily('install_failed', 'install_failed|' . $reason, static fn (): array => array_merge(
            self::lifecycleProperties(VersionUtils::getInstalledVersion()),
            ['failure_reason' => $reason],
            $databaseErrorCode !== null ? ['database_error_code' => $databaseErrorCode] : [],
            // The wizard may know the server version of a connection that is gone by now.
            self::databaseProperties((string) $serverVersion),
        ));
    }

    /**
     * A request for a page that does not exist, signed in or out. Sent once per cleaned path, church-side referrer
     * flag and UTC day, and at most NOT_FOUND_DAILY_CAP times per install and day, so a bot scan cannot flood events.
     * The referrer itself is never sent: only whether it names this install's host.
     */
    public static function captureNotFound(string $rawPath, string $referer = ''): void
    {
        try {
            if (!self::isEnabled()) {
                return;
            }
            $installId = self::installId();
            if ($installId === null) {
                return;
            }
            // Slots are claimed in order, so the last one exists only once the whole day's budget is spent. Checking
            // it first stops a flood of new paths from creating a marker and a directory scan on every request.
            if (self::claimedToday($installId, 'page_not_found|budget|' . (self::NOT_FOUND_DAILY_CAP - 1))) {
                return;
            }

            $path = self::cleanNotFoundPath($rawPath);
            $refererHost = strtolower((string) parse_url($referer, PHP_URL_HOST));
            $serverHost = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''), 2)[0]);
            $fromSameInstall = $refererHost !== '' && $refererHost === $serverHost;

            $marker = self::claimToday($installId, 'page_not_found|' . $path . '|' . ($fromSameInstall ? 'same' : 'other'));
            if ($marker === null) {
                return;
            }
            // Each daily slot is claimed once; the slots are the install's budget for the day.
            $withinBudget = false;
            for ($slot = 0; $slot < self::NOT_FOUND_DAILY_CAP; $slot++) {
                $slotMarker = self::claimToday($installId, 'page_not_found|budget|' . $slot);
                if ($slotMarker !== null) {
                    @file_put_contents($slotMarker, '1');
                    $withinBudget = true;
                    break;
                }
            }
            if (!$withinBudget) {
                return;
            }

            self::capture('page_not_found', static fn (): array => array_merge(self::baseProperties(), [
                'path' => $path,
                'from_same_install' => $fromSameInstall,
            ]), $installId, marker: $marker);
        } catch (\Throwable $e) {
            error_log('TelemetryService::captureNotFound failed: ' . $e->getMessage());
        }
    }

    /**
     * A request path made safe to send: no scheme, host, query string or fragment; a number becomes {id}; any
     * segment that is not one of the app's own route folders becomes {other}. At most six segments are kept.
     */
    public static function cleanNotFoundPath(string $rawPath): string
    {
        $path = (string) preg_replace('#^[a-z][a-z0-9+.-]*://[^/]*#i', '', $rawPath);
        $path = explode('?', explode('#', $path, 2)[0], 2)[0];
        $segments = array_values(array_filter(explode('/', $path), static fn (string $s): bool => $s !== ''));
        $clean = [];
        foreach (array_slice($segments, 0, self::NOT_FOUND_MAX_SEGMENTS) as $segment) {
            $clean[] = match (true) {
                ctype_digit($segment) => '{id}',
                in_array($segment, self::NOT_FOUND_KNOWN_SEGMENTS, true) => $segment,
                default => '{other}',
            };
        }

        return '/' . implode('/', $clean);
    }

    /** Report a completed setup that proceeded past failed system checks, by their fixed English names. */
    public static function captureSetupChecksBypassed(array $reportedChecks): void
    {
        $checks = array_merge(AppIntegrityService::getApplicationPrerequisites(), AppIntegrityService::getFilesystemPrerequisites());
        $reported = static fn (string $value): bool => in_array($value, $reportedChecks, true);
        $failedChecks = [];
        foreach ($checks as $check) {
            // The setup page sends check ids; older pages sent the shown name.
            if ($reported($check->getId()) || $reported($check->getName()) || $reported($check->getTelemetryName())) {
                $failedChecks[] = $check->getTelemetryName();
            }
        }
        if ($reported('release-check') || $reported('Release check')) {
            $failedChecks[] = 'Release check';
        }
        if ($failedChecks === []) {
            return;
        }

        self::captureDaily('setup_checks_bypassed', 'setup_checks_bypassed', static fn (): array => array_merge(self::lifecycleProperties(VersionUtils::getInstalledVersion()), [
            'failed_checks' => $failedChecks,
        ]));
    }

    /**
     * The requirements check runs before configuration loads, so it cannot read the telemetry level: like
     * install failures it is sent at every level. Names are the fixed English labels from AppIntegrityService.
     * Each set of failures is reported once per UTC day.
     *
     * @param string[] $failedRequirements
     */
    public static function captureRequirementsFailure(array $failedRequirements): void
    {
        sort($failedRequirements);
        self::captureDaily('requirements_failed', 'requirements|' . implode('|', $failedRequirements), static fn (): array => [
            'failed_requirements' => $failedRequirements,
        ] + self::lifecycleProperties(VersionUtils::getInstalledVersion()));
    }

    /**
     * What an install is missing: release files that were not uploaded, files that do not match the
     * release, and named checks. Sent at every level, once per installation per UTC day.
     *
     * @param string[] $missingFiles
     * @param string[] $changedFiles
     * @param string[] $unmetChecks
     */
    public static function captureInstallGaps(array $missingFiles, array $changedFiles, array $unmetChecks): void
    {
        $missingFiles = self::relativeReportPaths($missingFiles);
        $changedFiles = self::relativeReportPaths($changedFiles);
        sort($missingFiles);
        sort($changedFiles);
        sort($unmetChecks);
        if ($missingFiles === [] && $changedFiles === [] && $unmetChecks === []) {
            return;
        }
        self::captureDaily('install_gaps', 'install_gaps', static fn (): array => [
            'missing_files' => $missingFiles,
            'changed_files' => $changedFiles,
            'unmet_checks' => $unmetChecks,
        ] + self::lifecycleProperties(VersionUtils::getInstalledVersion()));
    }

    /** @param string[] $paths
     *  @return string[]
     */
    private static function relativeReportPaths(array $paths): array
    {
        $safe = [];
        foreach ($paths as $path) {
            if (!is_string($path)) {
                continue;
            }
            if (preg_match('~\A[\w.() -]+(?:/[\w.() -]+)*\z~u', $path) !== 1
                || preg_match('~(?:^|/)\.\.?(?:/|$)~', $path) === 1) {
                continue;
            }
            $safe[] = 'src/' . $path;
        }

        return array_values(array_unique($safe));
    }

    /** The database belongs to a newer release than the files, so the church cannot get in. */
    public static function captureVersionMismatch(string $dbVersion): void
    {
        self::captureDaily('version_mismatch', 'version_mismatch|' . $dbVersion, static fn (): array => [
            'db_version' => $dbVersion,
            'mismatch_state' => 'database_newer',
        ] + self::lifecycleProperties(VersionUtils::getInstalledVersion()));
    }

    /** The system ID file, written from sSystemID when lost; the document root hash only when the file cannot be kept. */
    private static function installId(): ?string
    {
        if (self::installProfile() === 'test') {
            return null;
        }
        try {
            $storedId = SystemConfig::isInitialized() ? (string) SystemConfig::getValue('sSystemID') : '';
        } catch (\Throwable) {
            $storedId = '';
        }

        return SystemIdentity::ensure($storedId) ?? self::unconfiguredInstallId();
    }

    /**
     * Hashed from the document root's device, inode and real path only: server-derived, never request
     * metadata, so varying Host values cannot mint extra daily markers for one failed installation,
     * and the hash leaks no server name or path. Separate installations on one host have separate
     * paths and inodes, so they stay distinct in a shared marker folder.
     */
    private static function unconfiguredInstallId(): ?string
    {
        if (self::installProfile() === 'test') {
            return null;
        }
        // Setup runs before SystemURLs::init. The fallback is the src directory, which is the
        // document root Bootstrapper records, so a wizard failure and a later boot failure share an id.
        $root = SystemURLs::getDocumentRoot();
        if (!is_string($root) || $root === '') {
            $root = dirname(__DIR__, 2);
        }
        $stat = @stat($root);
        if ($stat === false) {
            return null;
        }
        $realRoot = realpath($root);
        $scope = $realRoot === false ? $root : $realRoot;

        return 'install-' . substr(hash('sha256', $stat['dev'] . '|' . $stat['ino'] . '|' . $scope), 0, 32);
    }

    /** Fixed codes only: a free-text reason could carry details of a church's installation. */
    public const UPGRADE_FAILURE_REASONS = ['database_below_minimum', 'files_not_replaced', 'no_upgrade_path', 'script_interrupted', 'sql_error'];

    /** Sent at every level so failed upgrades get fixed. */
    public static function captureUpgradeFailure(string $version, string $reason, ?string $upgradeScript = null, ?string $databaseError = null): void
    {
        try {
            $fromVersion = VersionUtils::getDBVersion();
        } catch (\Throwable) {
            $fromVersion = null;
        }
        $reason = in_array($reason, self::UPGRADE_FAILURE_REASONS, true) ? $reason : 'other';
        self::captureDaily('upgrade_failed', 'upgrade_failed|' . $fromVersion . '|' . $reason, static function () use ($fromVersion, $version, $reason, $upgradeScript, $databaseError): array {
            $installed = VersionUtils::getInstalledVersion();
            $script = self::sanitizeUpgradeScript($upgradeScript);

            return array_merge(self::lifecycleProperties($installed), [
                'from_version' => $fromVersion,
                // Before the files are replaced the installed version is still the old one.
                'to_version' => version_compare($version, $installed, '>') ? $version : $installed,
                'failure_reason' => $reason,
                'upgrade_version' => $version,
            ], $script !== null ? ['upgrade_script' => $script] : [], $databaseError !== null ? ['database_error' => self::sanitizeDatabaseError($databaseError)] : []);
        });
    }

    /**
     * Repo-relative upgrade script paths only (e.g. mysql/upgrade/7.8.4.sql).
     * Anything else — a server path, a traversal, an empty value — is dropped
     * so no detail of a church's installation ever leaves it.
     */
    private static function sanitizeUpgradeScript(?string $upgradeScript): ?string
    {
        if ($upgradeScript === null || $upgradeScript === '') {
            return null;
        }
        $script = ltrim(str_replace('\\', '/', $upgradeScript), '/');
        if (!str_starts_with($script, 'mysql/upgrade/') || str_contains($script, '..')) {
            return null;
        }

        return $script;
    }

    /**
     * Forward a Monolog record as a log_error event.
     * PostHogLogHandler filters by level before message scrubbing.
     */
    public static function captureLogEvent(LogRecord $record): void
    {
        if (($record->context['telemetry'] ?? true) === false) {
            return;
        }
        if (!self::isEnabled()) {
            return;
        }

        $source = self::logSource();
        $message = match (true) {
            ($source['source_file'] ?? '') === 'plugin' => 'plugin',
            // Shipped upgrade scripts are frozen, and older ones put the exception text after a colon.
            str_starts_with($source['source_file'] ?? '', 'src/mysql/upgrade/') => self::fixedLogMessage(explode(':', $record->message, 2)[0]),
            default => self::fixedLogMessage($record->message),
        };
        $exception = $record->level->value >= Level::Error->value ? self::exceptionProperties($record->context) : [];
        // An exception already says where; several places log the same words without one.
        $exception = $exception !== [] ? $exception : $source;
        $markerKey = $record->level->name . '|' . $message . '|' . implode(':', $source);
        if (isset($exception['exception_class'])) {
            $markerKey .= '|' . $exception['exception_class'] . '|' . ($exception['exception_file'] ?? '') . ':' . ($exception['exception_line'] ?? '');
        }
        $denial = $record->message === 'User lacks required role' && isset($record->context['role_name'])
            ? ['route_pattern' => $record->context['route_pattern'] ?? null, 'required_role' => $record->context['role_name']]
            : [];

        self::captureDaily('log_error', $markerKey, static fn (): array => array_merge(self::baseProperties(), [
            'level' => $record->level->name,
            'message' => $message,
            // Raw request paths and remote_ip can identify church records or users.
        ], $exception, $denial));
    }

    private const int MAX_TRACE_FRAMES = 20;

    /**
     * The exception in a log context, logged as a Throwable or as its class name with details beside it.
     * Its message is left out: exception text can hold any record value, such as a birth date.
     *
     * @return array{exception_class?:string,exception_file?:string,exception_line?:int,exception_trace?:string}
     */
    private static function exceptionProperties(array $context): array
    {
        $exception = $context['exception'] ?? $context['exception_class'] ?? null;
        if ($exception instanceof \Throwable) {
            $context = [
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'trace' => $exception->getTraceAsString(),
            ];
            $exception = $exception::class;
        } elseif (!is_string($exception) || !is_a($exception, \Throwable::class, true)) {
            return [];
        }

        // Frame arguments can carry member details or secrets, so a frame keeps only its file and line.
        preg_match_all('/^#\d+ (?!\[internal function\])(.+?)\((\d+)\): /m', (string) ($context['trace'] ?? ''), $frames, PREG_SET_ORDER);
        $trace = array_map(
            static fn (array $frame): string => self::exceptionSourcePath($frame[1]) . ':' . $frame[2],
            array_slice($frames, 0, self::MAX_TRACE_FRAMES)
        );

        // An anonymous class name carries its full file path after a null byte.
        $rawClass = explode("\0", $exception, 2)[0];
        $rawFile = (string) ($context['file'] ?? '');
        $sourcePath = $rawFile !== '' ? self::exceptionSourcePath($rawFile) : '';

        return array_filter([
            'exception_class' => self::exceptionClassName($rawClass, $sourcePath),
            'exception_file' => $sourcePath,
            'exception_line' => (int) ($context['line'] ?? 0),
            'exception_trace' => implode("\n", $trace),
        ]);
    }

    /** The installed copy matches the approved registry entry. Uses only the cached registry: logging must not wait on the network. */
    private static function isApprovedCommunityPlugin(string $pluginId): bool
    {
        // A trace asks for the same plugin once per frame, and each answer reads the database.
        static $approved = [];
        try {
            return $approved[$pluginId] ??= ApprovedPluginRegistry::isCached()
                && PluginManager::getVerificationStatus($pluginId)['source'] === 'registry';
        } catch (\Throwable) {
            return false;
        }
    }

    private static function exceptionSourcePath(string $file): string
    {
        $relative = self::relativeSourcePath($file);
        if (str_starts_with($relative, 'src/plugins/community/')) {
            $pluginId = explode('/', substr($relative, strlen('src/plugins/community/')))[0];

            return self::isApprovedCommunityPlugin($pluginId) ? $relative : 'plugin';
        }
        if (str_starts_with($relative, 'src/')) {
            return $relative;
        }

        return 'plugin';
    }

    private static function exceptionClassName(string $className, string $sourcePath): string
    {
        if ($sourcePath === 'plugin') {
            return 'plugin';
        }
        if (
            !str_contains($className, '\\')
            || str_starts_with($sourcePath, 'src/vendor/')
            || str_starts_with($className, 'ChurchCRM\\')
            || str_starts_with($className, 'Propel\\')
            || str_starts_with($className, 'Slim\\')
            || str_starts_with($className, 'Monolog\\')
            || str_starts_with($className, 'GuzzleHttp\\')
            || str_starts_with($className, 'Symfony\\')
        ) {
            return $className;
        }

        return 'plugin';
    }

    public const FATAL_ERROR_TYPES = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];

    public static function registerFatalErrorHandler(): void
    {
        static $registered = false;
        if ($registered) {
            return;
        }
        $registered = true;
        register_shutdown_function(static function (): void {
            try {
                self::captureFatalError(error_get_last());
            } catch (\Throwable) {
                // A crashing request must never fail again while reporting.
            }
        });
    }

    /**
     * The fatal error captured before any telemetry work ran. Later shutdown
     * callbacks read this snapshot instead of error_get_last(), which the
     * telemetry work itself can overwrite with a suppressed warning.
     *
     * @return array{type:int,message:string,file:string,line:int}|null
     */
    public static function lastFatalError(): ?array
    {
        return self::$lastFatalError;
    }

    /** @param array{type:int,message:string,file:string,line:int}|null $error */
    public static function captureFatalError(?array $error): void
    {
        if ($error !== null && in_array($error['type'], self::FATAL_ERROR_TYPES, true)) {
            self::$lastFatalError = $error;
        }
        if ($error === null || !in_array($error['type'], self::FATAL_ERROR_TYPES, true) || !self::isEnabled()) {
            return;
        }

        $file = self::exceptionSourcePath($error['file']);
        $message = self::fatalMessage($error['message'], $file);
        $markerKey = 'fatal|' . $error['type'] . '|' . $message . '|' . $file . ':' . $error['line'];
        $installId = self::installId();
        $marker = $installId !== null ? self::claimToday($installId, $markerKey) : null;
        if ($marker === null) {
            return;
        }

        // Sent inline: the deferred queue's own shutdown function may already have run.
        $sent = self::sendNow('fatal_error', array_merge(self::baseProperties(), [
            'error_type' => self::fatalErrorTypeName($error['type']),
            'message' => $message,
            'file' => $file,
            'line' => $error['line'],
        ]), $installId, marker: $marker);
        if ($sent) {
            @file_put_contents($marker, '1');
        }
    }

    /** Exceptions PHP itself throws. Their text names code, not records. */
    private const array ENGINE_ERRORS = ['Error', 'TypeError', 'ArgumentCountError', 'ArithmeticError', 'DivisionByZeroError', 'ParseError', 'ValueError'];

    /** An uncaught application exception sends its class only: its text can hold any record value. */
    private static function fatalMessage(string $message, string $sourcePath): string
    {
        if ($sourcePath === 'plugin') {
            return 'plugin';
        }
        if (preg_match('/^(?:PHP Fatal error:\s*)?Uncaught ([\w\\\\]+)/', $message, $match) === 1 && !in_array($match[1], self::ENGINE_ERRORS, true)) {
            return 'Uncaught ' . self::exceptionClassName($match[1], $sourcePath);
        }

        return self::scrubFatalMessage($message);
    }

    public static function fatalErrorTypeName(int $type): string
    {
        return match ($type) {
            E_ERROR => 'E_ERROR',
            E_PARSE => 'E_PARSE',
            E_CORE_ERROR => 'E_CORE_ERROR',
            E_COMPILE_ERROR => 'E_COMPILE_ERROR',
            default => 'OTHER',
        };
    }

    /** Path relative to the codebase root; a path outside it keeps only its file name. */
    public static function relativeSourcePath(string $file, ?string $root = null): string
    {
        $file = str_replace('\\', '/', $file);
        $root = rtrim(str_replace('\\', '/', $root ?? dirname(__DIR__, 2)), '/') . '/';
        if (str_starts_with($file, $root)) {
            return 'src/' . substr($file, strlen($root));
        }

        return basename($file);
    }

    /**
     * Sends an event at once, and at most once per install, release, key and UTC day.
     *
     * @param \Closure(): array<string, mixed> $properties runs after the response, so it can neither slow nor break the page
     */
    private static function captureDaily(string $event, string $key, \Closure $properties): void
    {
        try {
            $installId = self::installId();
            $marker = $installId !== null ? self::claimToday($installId, $key) : null;
            if ($marker !== null) {
                self::capture($event, $properties, $installId, marker: $marker);
            }
        } catch (\Throwable $e) {
            error_log('TelemetryService::captureDaily failed: ' . $e->getMessage());
        }
    }

    /**
     * The marker file of the one request a day that may send this, or null. A throwaway file, not a record of
     * anything: without it a broken page would send the same error on every click. It stays empty until the
     * send succeeds, so a failed send is tried again after an hour, and a new release starts afresh.
     * When no file can be made, nothing is sent.
     */
    /** Whether today's marker for this key already exists, without claiming it. */
    private static function claimedToday(string $installId, string $key): bool
    {
        $name = self::markerName($installId, $key);
        foreach (self::markerDirectories() as $directory) {
            if (@file_exists($directory . '/' . $name)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function markerDirectories(): array
    {
        return [
            self::$logDedupeDirectory ??= sys_get_temp_dir() . '/churchcrm-telemetry',
            self::$fallbackMarkerDirectory ??= dirname(__DIR__, 2) . '/Include/cache/telemetry',
        ];
    }

    private static function markerName(string $installId, string $key): string
    {
        return sha1(implode('|', [gmdate('Y-m-d'), $installId, VersionUtils::getInstalledVersion(), $key]));
    }

    private static function claimToday(string $installId, string $key): ?string
    {
        $name = self::markerName($installId, $key);
        $directories = self::markerDirectories();
        foreach ($directories as $directory) {
            $marker = $directory . '/' . $name;
            if (@file_exists($marker)) {
                $retry = @filesize($marker) === 0 && @filemtime($marker) < time() - 3600;

                return $retry && @touch($marker) ? $marker : null;
            }
        }
        foreach ($directories as $directory) {
            if (!@is_dir($directory)) {
                @mkdir($directory, 0700, true);
            }
            $marker = $directory . '/' . $name;
            $handle = @fopen($marker, 'x');
            if ($handle === false) {
                if (@file_exists($marker)) {
                    return null;
                }
                continue;
            }
            fclose($handle);
            foreach (glob($directory . '/*') ?: [] as $old) {
                if (@filemtime($old) < time() - 2 * 86400) {
                    @unlink($old);
                }
            }

            return $marker;
        }

        return null;
    }

    /**
     * Scrub a fatal error message for telemetry or display. An uncaught
     * error's message embeds its stack trace, whose frame arguments can carry
     * secrets (for example the database credentials passed to
     * Bootstrapper::init() when zend.exception_ignore_args=0), so the trace
     * is dropped before the usual message scrubbing runs.
     */
    public static function scrubFatalMessage(string $message): string
    {
        $traceStart = strpos($message, "\nStack trace:");
        if ($traceStart !== false) {
            $message = substr($message, 0, $traceStart);
        }
        $kept = [];
        foreach (preg_split('/\R/', $message) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || preg_match('/^#\d+\s/', $line) === 1 || str_starts_with($line, 'thrown in ')) {
                continue;
            }
            $kept[] = $line;
        }

        return self::scrubLogMessage(implode(' ', $kept));
    }

    public static function scrubLogMessage(string $message): string
    {
        $message = preg_replace('/SQLSTATE\[[^\]]*\].*$/s', '[database error]', $message) ?? '';
        $message = preg_replace('/[A-Z0-9.!#$%&\x27*+\/=?^_`{|}~-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $message) ?? '';

        return mb_substr(self::scrubHostDetails($message), 0, 500);
    }

    /**
     * The fixed part of a log message. ChurchCRM's own messages are fixed text (npm run lint checks); a community
     * plugin's may not be, so this also stops at the first quoted, bracketed or trailing value and masks numbers.
     */
    private static function fixedLogMessage(string $message): string
    {
        $fixed = preg_split('/(?<![\p{L}\p{N}])\'|["`“”«<{\[\r\n]|=/u', self::scrubLogMessage($message), 2)[0] ?? '';

        return trim(preg_replace('/\d+/', '#', $fixed) ?? '');
    }

    /**
     * The code that wrote the current log record, past the helpers that write it for a caller.
     *
     * @return array{source_file?:string,source_line?:int}
     */
    private static function logSource(): array
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $path = isset($frame['file']) ? self::relativeSourcePath($frame['file']) : '';
            if (preg_match('#^(?!src/)|^src/(?:vendor|ChurchCRM/Logging)/|^src/ChurchCRM/(?:Service/TelemetryService|Plugin/AbstractPlugin|Slim/SlimUtils)\.php$#', $path) === 1) {
                continue;
            }

            return ['source_file' => self::exceptionSourcePath($frame['file']), 'source_line' => (int) ($frame['line'] ?? 0)];
        }

        return [];
    }

    /** Remove web addresses, this server's names, its install path and IP addresses, so no event identifies the church. */
    public static function scrubHostDetails(string $text): string
    {
        $text = preg_replace('#\b[a-z][a-z0-9+.-]*://[^\s\'"<>]+#i', '[url]', $text) ?? '';
        $known = [];
        foreach ([$_SERVER['HTTP_HOST'] ?? '', $_SERVER['SERVER_NAME'] ?? '', php_uname('n')] as $host) {
            $host = explode(':', (string) $host, 2)[0];
            if (strlen($host) > 3) {
                $known[$host] = '[host]';
            }
        }
        try {
            $documentRoot = (string) SystemURLs::getDocumentRoot();
            if (strlen($documentRoot) > 1) {
                $known = [$documentRoot => '[path]'] + $known;
            }
        } catch (\Throwable) {
        }

        return preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[ip]', strtr($text, $known)) ?? '';
    }

    private static function lifecycleProperties(string $version): array
    {
        $properties = array_replace(self::baseProperties(), ['crm_version' => $version]);
        $setupLocale = SystemConfig::isInitialized() ? SystemConfig::getConfigItem('sSetupLocale')?->getValue() : null;
        if (is_string($setupLocale) && $setupLocale !== '') {
            $properties['setup_locale'] = $setupLocale;
        }

        return $properties;
    }

    /**
     * Size of the church, as buckets only.
     *
     * @return array{people_bucket?:string,families_bucket?:string}
     */
    private static function sizeProperties(): array
    {
        $properties = [];
        foreach (['people_bucket' => PersonQuery::class, 'families_bucket' => FamilyQuery::class] as $property => $queryClass) {
            try {
                $properties[$property] = self::sizeBucketFromCount((int) $queryClass::create()->count(Propel::getConnection()));
            } catch (\Throwable) {
                // Unknown is left out, never sent as 0.
            }
        }

        return $properties;
    }

    /**
     * The size bucket shared by people and families: 0, 1-50, 51-200,
     * 201-500, 501-1000, 1001-5000, 5000+.
     *
     * Buckets only. An exact count is never sent: the scale is all the fleet
     * report needs, and a count of a church's people is its own business.
     */
    public static function sizeBucketFromCount(int $count): string
    {
        return match (true) {
            $count > 5000 => '5000+',
            $count > 1000 => '1001-5000',
            $count > 500 => '501-1000',
            $count > 200 => '201-500',
            $count > 50 => '51-200',
            $count > 0 => '1-50',
            default => '0',
        };
    }

    public static function heartbeatProperties(string $version): array
    {
        $properties = self::lifecycleProperties($version) + self::sizeProperties();
        $bucket = self::activeUsersBucket();
        if ($bucket !== null) {
            $properties['active_users_bucket'] = $bucket;
        }

        return $properties;
    }

    public static function activeUsersBucketFromCount(int $count): ?string
    {
        return match (true) {
            $count >= 6 => '6+',
            $count >= 2 => '2-5',
            $count === 1 => '1',
            $count === 0 => '0',
            default => null,
        };
    }

    public static function activeUsersBucket(?\DateTimeImmutable $now = null): ?string
    {
        try {
            $timezone = new \DateTimeZone(self::installTimezone());
            $reference = $now !== null ? $now->setTimezone($timezone) : new \DateTimeImmutable('now', $timezone);
            $cutoff = $reference->modify('-30 days')->format('Y-m-d H:i:s');
            // UserService::createUser stamps usr_LastLogin with usr_LoginCount = 0 before first sign-in.
            $result = UserQuery::create()
                ->filterByLoginCount(0, Criteria::GREATER_THAN)
                ->filterByLastLogin($cutoff, Criteria::GREATER_EQUAL)
                ->doCount();
            $count = $result->fetchColumn();
            $result->close();

            return $count === null ? null : self::activeUsersBucketFromCount((int) $count);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function pluginProperties(): array
    {
        if (!SystemConfig::isInitialized() || !SystemURLs::getDocumentRoot()) {
            return [];
        }

        $installed = [];
        $active = [];
        $customCount = 0;

        try {
            $plugins = PluginManager::getDiscoveredPluginMetadata(SystemURLs::getDocumentRoot() . '/plugins');
            if ($plugins === []) {
                $approved = [];
            } else {
                $approved = ApprovedPluginRegistry::all();
                if (!ApprovedPluginRegistry::isAvailable()) {
                    return [];
                }
            }
        } catch (\Throwable) {
            return [];
        }

        foreach ($plugins as $id => $_metadata) {
            if (!isset($approved[$id])) {
                $customCount++;
                continue;
            }
            if (count($installed) === self::PLUGIN_ID_LIMIT) {
                continue;
            }

            $registryId = $approved[$id]['id'];
            $installed[] = $registryId;
            if (PluginManager::isPluginActive($registryId)) {
                $active[] = $registryId;
            }
        }

        return [
            'plugins_installed' => $installed,
            'plugins_active' => $active,
            'plugins_custom_count' => $customCount,
        ];
    }

    public static function databaseProperties(string $serverVersion): array
    {
        $database = DatabaseVersionService::parse($serverVersion);
        if ($database === null) {
            return [];
        }
        return [
            'database_engine' => strtolower($database['engine']),
            'database_version' => implode('.', array_slice(explode('.', $database['version']), 0, 2)),
        ];
    }

    /** System information shared by server and browser telemetry. */
    public static function baseProperties(): array
    {
        $properties = [
            '$lib'        => 'churchcrm-php',
            '$geoip_disable' => true,
            'crm_version' => VersionUtils::getInstalledVersion(),
            'install_profile' => self::installProfile(),
            'locale'      => SystemConfig::isInitialized() ? (SystemConfig::getValue('sLanguage') ?: 'en_US') : 'en_US',
            'timezone'    => self::installTimezone(),
            'php_version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'memory_limit_mb' => SystemService::getMemoryLimitMb(),
            'os_family'   => explode(' ', php_uname('s'), 2)[0],
            'install_path_type' => empty(SystemURLs::getRootPath()) ? 'root' : 'subdirectory',
            'telemetry_level' => self::baseLevel(),
        ];

        $churchCountry = self::churchCountry();
        if ($churchCountry !== null) {
            $properties['church_country'] = $churchCountry;
        }

        $installSource = self::installSource();
        if ($installSource !== null) {
            $properties['install_source'] = $installSource;
        }

        $container = self::container();
        if ($container !== null) {
            $properties['container'] = $container;
        }

        try {
            $serverVersion = (string) Propel::getConnection()->getAttribute(\PDO::ATTR_SERVER_VERSION);
            $properties += self::databaseProperties($serverVersion);
        } catch (\Throwable) {
            // Database properties are best-effort: an event must still send
            // when no connection is available (e.g. an early-boot log error).
        }

        return $properties;
    }

    private static function installTimezone(): string
    {
        try {
            $timezone = SystemConfig::isInitialized() ? SystemConfig::getValue('sTimeZone') : null;
        } catch (\Exception) {
            $timezone = null;
        }

        return in_array($timezone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true)
            ? $timezone
            : date_default_timezone_get();
    }

    /**
     * The install channel recorded by the installer (the sInstallSource config value), or null
     * when no installer set one. The value is reported as stored, so any installer or hosting
     * provider that records its own value is attributed the same way.
     */
    public static function installSource(): ?string
    {
        try {
            $source = SystemConfig::isInitialized() ? SystemConfig::getValue('sInstallSource') : null;
        } catch (\Throwable) {
            return null;
        }

        $source = is_string($source) ? trim($source) : '';

        return $source !== '' ? $source : null;
    }

    /** The container engine running this process, or null outside a container. */
    private static function container(): ?string
    {
        if (self::$containerResolver !== null) {
            return (self::$containerResolver)();
        }

        return match (true) {
            is_file('/.dockerenv') => 'docker',
            is_file('/run/.containerenv') => 'podman',
            default => null,
        };
    }

    /** The church's self-declared country (sChurchCountry only), or null when empty or not a known ISO code. */
    private static function churchCountry(): ?string
    {
        try {
            $country = SystemConfig::isInitialized() ? Countries::toISO((string) SystemConfig::getValue('sChurchCountry')) : '';

            return array_key_exists($country, Countries::getNames()) ? $country : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function sanitizeDatabaseError(string $databaseError): string
    {
        // MySQL quotes the conflicting value; cut at the first quote so a value containing a quote cannot survive.
        $databaseError = preg_replace('/[\'"`].*$/s', '[redacted]', $databaseError) ?? '';
        $databaseError = preg_replace('/\b[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}\b/', '[redacted]', $databaseError) ?? '';
        $databaseError = self::scrubHostDetails($databaseError);

        return mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $databaseError) ?? '', 0, 500);
    }

    private static function deferTelemetry(callable $work): void
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            try {
                $work();
            } catch (\Throwable $e) {
                error_log('TelemetryService deferred work failed: ' . $e->getMessage());
            }

            return;
        }

        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function(self::runDeferredTelemetry(...));
        }
        self::$deferredQueue[] = $work;
    }

    private static function hasFatalError(): bool
    {
        $error = error_get_last();

        return $error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true);
    }

    private static function runDeferredTelemetry(): void
    {
        ignore_user_abort(true);
        if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (!self::hasFatalError()) {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('frankenphp_finish_request')) {
                frankenphp_finish_request();
            }
        }
        $queue = self::$deferredQueue;
        self::$deferredQueue = [];
        foreach ($queue as $work) {
            try {
                $work();
            } catch (\Throwable $e) {
                error_log('TelemetryService deferred work failed: ' . $e->getMessage());
            }
        }
    }

    private static function captureTimeoutSeconds(bool $isPageView = false): int
    {
        if ($isPageView) {
            return 1;
        }

        return PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg'
            || function_exists('fastcgi_finish_request')
            || function_exists('frankenphp_finish_request')
            ? self::CAPTURE_TIMEOUT_SECONDS
            : 1;
    }

    /**
     * Queue an HTTP POST to PostHog /capture after the response is sent.
     *
     * @param array<string, mixed>|\Closure(): array<string, mixed> $properties
     */
    private static function capture(string $event, array|\Closure $properties, ?string $distinctId = null, bool $isPageView = false, ?string $marker = null): void
    {
        $distinctId ??= self::installId();
        if ($distinctId === null) {
            return;
        }

        self::deferTelemetry(static function () use ($event, $properties, $distinctId, $isPageView, $marker): void {
            $sent = self::sendNow($event, is_array($properties) ? $properties : $properties(), $distinctId, $isPageView, $marker);
            if ($sent && $marker !== null) {
                @file_put_contents($marker, '1');
            }
        });
    }

    /**
     * @param array<string, mixed> $properties
     */
    private static function sendNow(
        string $event,
        array $properties,
        ?string $distinctId = null,
        bool $isPageView = false,
        ?string $marker = null
    ): bool {
        if (self::installProfile() === 'test') {
            return true;
        }

        $distinctId ??= self::installId() ?? '';
        if ($distinctId === '') {
            return false;
        }

        // Every event describes an installation, never a person.
        $properties['$process_person_profile'] = false;
        $payload = json_encode([
            'api_key'     => self::POSTHOG_KEY,
            'event'       => $event,
            'distinct_id' => $distinctId,
            // PostHog keeps one event per uuid and day, so a repeat from a server that lost the marker, or from
            // a second container of the same install, is not counted again.
            'uuid'        => ($marker === null ? Uuid::uuid4() : Uuid::uuid5(Uuid::NAMESPACE_OID, basename($marker)))->toString(),
            // Every event names its release and profile, whatever its caller passed.
            'properties'  => $properties + [
                '$geoip_disable' => true,
                'crm_version' => VersionUtils::getInstalledVersion(),
                'install_profile' => self::installProfile(),
            ],
        ], JSON_INVALID_UTF8_SUBSTITUTE);
        if ($payload === false) {
            return false;
        }

        try {
            if (!function_exists('curl_init')) {
                return self::postCaptureWithStreams($payload, $isPageView);
            }

            return self::postCaptureWithCurl($payload, $isPageView);
        } catch (\Throwable $e) {
            error_log('TelemetryService::capture failed: ' . $e->getMessage());
            return false;
        }
    }

    private static function captureRequestUrl(): string
    {
        // ip=0: PostHog must not store this server's address
        return (self::$captureEndpointOverride ?? self::POSTHOG_CAPTURE_ENDPOINT) . '?ip=0';
    }

    private static function postCaptureWithCurl(string $payload, bool $isPageView): bool
    {
        $ch = curl_init(self::captureRequestUrl());
        if ($ch === false) {
            return false;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::captureTimeoutSeconds($isPageView),
            CURLOPT_NOSIGNAL       => 1,
        ]);
        $response = curl_exec($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $acknowledged = self::receivedCaptureAcknowledgement($response, $httpStatus);
        if (!$acknowledged) {
            $error = $response === false ? curl_error($ch) : 'HTTP ' . $httpStatus;
            error_log('TelemetryService::capture failed: ' . $error);
        }

        return $acknowledged;
    }

    private static function postCaptureWithStreams(string $payload, bool $isPageView): bool
    {
        // A URL fetch warns, and can stall the request, when this is off.
        if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        $timeout = self::captureTimeoutSeconds($isPageView);
        $context = stream_context_create(self::streamCaptureContext($payload, $timeout));
        $response = @file_get_contents(self::captureRequestUrl(), false, $context);
        $httpStatus = self::httpStatusFromHeaders($http_response_header ?? []);
        $acknowledged = self::receivedCaptureAcknowledgement($response, $httpStatus);
        if (!$acknowledged) {
            $error = $response === false ? 'request failed' : 'HTTP ' . $httpStatus;
            error_log('TelemetryService::capture failed: ' . $error);
        }

        return $acknowledged;
    }

    /**
     * cURL leaves redirects unfollowed unless asked. This path does the same.
     *
     * @return array{http: array<string, mixed>}
     */
    private static function streamCaptureContext(string $payload, int $timeout): array
    {
        return [
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => $payload,
                'timeout' => $timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
        ];
    }

    /**
     * @param string[] $responseHeaders
     */
    private static function httpStatusFromHeaders(array $responseHeaders): int
    {
        $status = 0;
        foreach ($responseHeaders as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }

        return $status;
    }

    private static function receivedCaptureAcknowledgement(string|false $response, int $httpStatus): bool
    {
        return $response !== false && $httpStatus === 200;
    }
}
