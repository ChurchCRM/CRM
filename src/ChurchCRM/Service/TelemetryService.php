<?php

namespace ChurchCRM\Service;

use ChurchCRM\data\Countries;
use ChurchCRM\dto\Prerequisite;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\Plugin\ApprovedPluginRegistry;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Utils\AfterResponse;
use ChurchCRM\Utils\SystemIdentity;
use ChurchCRM\Utils\VersionUtils;
use Monolog\LogRecord;
use Propel\Runtime\Propel;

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
    private const DEV_SYSTEM_ID = 'dev-churchcrm-testing';

    // Environment variable a channel that cannot write config itself (Docker, a
    // hosting panel) uses to name the install source at install time.
    private const INSTALL_SOURCE_ENV_VAR = 'CHURCHCRM_INSTALL_SOURCE';
    private const PLUGIN_ID_LIMIT = 100;
    private const CAPTURE_TIMEOUT_SECONDS = 5;
    private const FAILURE_BACKOFF_SECONDS = 600;
    private const OUTBOX_LIMIT = 25;
    private const OUTBOX_DRAIN_BUDGET_SECONDS = 8.0;
    private const UNFINISHED_RESPONSE_BUDGET_SECONDS = 1.0;

    private static array $installProfileCache = [];
    private static ?string $logDedupeDirectory = null;
    private static ?string $milestonePath = null;
    private static ?int $nowOverride = null;
    private static ?float $telemetryDeadline = null;

    /** Public demo hosts (Softaculous) run real installs without our demo data; classify them by host. */
    public static function isKnownDemoHost(string $host): bool
    {
        $host = strtolower(explode(':', $host, 2)[0]);

        return $host === 'softaculous.com' || str_ends_with($host, '.softaculous.com');
    }

    public static function resolveInstallProfile(string $storedProfile, bool $testOverride, bool $demoHost = false, bool $devSystemId = false): string
    {
        // CI sets CI or CONTINUOUS_INTEGRATION. A church server does not, so that process is a test install.
        if ($testOverride || $devSystemId || self::isContinuousIntegration()) {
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
        $continuousIntegration = self::isContinuousIntegration();
        $key = ($testOverride ? 'test:' : 'stored:') . $storedProfile . ($demoHost ? ':host' : '') . ($devSystemId ? ':devid' : '') . ($continuousIntegration ? ':ci' : '');
        return self::$installProfileCache[$key] ??= self::resolveInstallProfile($storedProfile, $testOverride, $demoHost, $devSystemId);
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

    /** Restore a preserved install source after Start Fresh rebuilt the database. */
    public static function restorePreservedInstallSource(): void
    {
        try {
            if (!SystemConfig::isInitialized()) {
                return;
            }
            $stored = SystemConfig::getValue('sInstallSource');
            if (is_string($stored) && trim($stored) !== '') {
                return;
            }
            $source = self::readPreservedInstallSource();
            if ($source === null) {
                return;
            }
            SystemConfig::setValue('sInstallSource', $source);
        } catch (\Throwable) {
        }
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
                SystemConfig::setValue('sInstallSource', 'wizard');
            }
        } catch (\Throwable) {
            // Lifecycle provenance is best-effort during bootstrap.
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

    /** Record lifecycle milestones since telemetry was enabled. */
    public static function syncLifecycle(?callable $send = null): void
    {
        $level = self::getLevel();
        if (self::installProfile() === 'test') {
            return;
        }

        $systemId = self::installId() ?? '';
        if ($systemId === '') {
            return;
        }

        $lifecycleDue = SystemConfig::getValue('sTelemetryLifecycleVersion') !== VersionUtils::getInstalledVersion()
            || SystemConfig::getValue('sTelemetryHeartbeatDate') !== gmdate('Y-m-d');

        if ($send !== null) {
            if (!$lifecycleDue) {
                return;
            }
            self::runLifecycleSync($level, $systemId, $send);

            return;
        }

        if (self::isInBackoff() || (!$lifecycleDue && !self::hasOutboxEntries())) {
            return;
        }

        self::deferTelemetry(static function () use ($level, $systemId): void {
            self::runLifecycleSync($level, $systemId, null);
        });
    }

    private static function runLifecycleSync(string $level, string $systemId, ?callable $send): void
    {
        if ($send === null && self::installId() !== $systemId) {
            return;
        }

        $connection = null;
        $lockName = '';
        if ($send === null) {
            try {
                $connection = Propel::getConnection();
                $lockName = 'churchcrm-telemetry-' . substr(sha1($systemId), 0, 40);
                $lock = $connection->prepare('SELECT GET_LOCK(?, 0)');
                $lock->execute([$lockName]);
                if ((int) $lock->fetchColumn() !== 1) {
                    return;
                }
            } catch (\Throwable $e) {
                error_log('TelemetryService::syncLifecycle lock failed: ' . $e->getMessage());
                return;
            }
        }

        try {
            if ($send === null) {
                self::applyPendingLifecycleClaim($systemId);
            }

            $currentVersion = VersionUtils::getInstalledVersion();
            if ($send === null && !self::isInBackoff() && self::hasOutboxEntries() && self::flushOutbox() !== 'ok') {
                $coveredVersion = ConfigQuery::create()->findOneByName('sTelemetryLifecycleVersion')?->getValue() ?? '';
                if ($coveredVersion !== $currentVersion) {
                    $lifecycleEvent = self::buildLifecycleEvent($level, $systemId, $coveredVersion, $currentVersion);
                    if ($lifecycleEvent !== null) {
                        self::enqueueOutbox([
                            'payload'    => self::buildPayload($lifecycleEvent['event'], $lifecycleEvent['properties'], $systemId),
                            'dedupe_key' => 'lifecycle:' . $currentVersion,
                            'claim'      => ['type' => 'lifecycle_version', 'version' => $currentVersion, 'level' => $level],
                        ]);
                    }
                }

                return;
            }

            $coveredVersion = $send === null
                ? (ConfigQuery::create()->findOneByName('sTelemetryLifecycleVersion')?->getValue() ?? '')
                : SystemConfig::getValue('sTelemetryLifecycleVersion');
            $lifecycleEvent = self::buildLifecycleEvent($level, $systemId, $coveredVersion, $currentVersion);

            if ($send === null && self::isInBackoff()) {
                if ($lifecycleEvent !== null) {
                    self::enqueueOutbox([
                        'payload'    => self::buildPayload($lifecycleEvent['event'], $lifecycleEvent['properties'], $systemId),
                        'dedupe_key' => 'lifecycle:' . $currentVersion,
                        'claim'      => ['type' => 'lifecycle_version', 'version' => $currentVersion, 'level' => $level],
                    ]);
                }

                return;
            }

            if ($lifecycleEvent !== null) {
                $acknowledged = $send !== null
                    ? $send($lifecycleEvent['event'], $lifecycleEvent['properties'])
                    : self::sendLifecycleWithBackoff($lifecycleEvent['event'], $lifecycleEvent['properties'], $systemId, $currentVersion, $coveredVersion);
                if ($acknowledged === false) {
                    return;
                }
                SystemConfig::setValue('sTelemetryLifecycleVersion', $currentVersion);
            }

            // One heartbeat per UTC day lets PostHog count active installs (seen in the last 28 days).
            $today = gmdate('Y-m-d');
            $lastHeartbeat = $send === null
                ? (ConfigQuery::create()->findOneByName('sTelemetryHeartbeatDate')?->getValue() ?? '')
                : SystemConfig::getValue('sTelemetryHeartbeatDate');
            if ($lastHeartbeat !== $today) {
                $heartbeatProps = self::heartbeatProperties($currentVersion);
                $acknowledged = $send !== null
                    ? $send('heartbeat', $heartbeatProps)
                    : self::sendWithBackoff('heartbeat', $heartbeatProps, $systemId);
                if ($acknowledged !== false) {
                    SystemConfig::setValue('sTelemetryHeartbeatDate', $today);
                }
            }
        } finally {
            if ($connection !== null) {
                try {
                    $release = $connection->prepare('SELECT RELEASE_LOCK(?)');
                    $release->execute([$lockName]);
                } catch (\Throwable $e) {
                    error_log('TelemetryService::syncLifecycle lock release failed: ' . $e->getMessage());
                }
            }
        }
    }

    /** Build a lifecycle event for an installation with uncovered version state. */
    public static function buildLifecycleEvent(string $level, string $systemId, string $coveredVersion, string $currentVersion): ?array
    {
        if (self::installProfile() === 'test' || $systemId === '' || $coveredVersion === $currentVersion) {
            return null;
        }

        $properties = self::lifecycleProperties($currentVersion) + self::pluginProperties();
        if ($coveredVersion === '') {
            return ['event' => 'install_observed', 'properties' => $properties];
        }

        return [
            'event' => 'upgrade_completed',
            'properties' => array_merge($properties, [
                'from_version' => $coveredVersion,
            ]),
        ];
    }

    /**
     * The wizard's first render; once per install, however often the page is reloaded.
     * Config is not loaded yet, so the shared payload cannot know the wizard's language.
     */
    public static function captureSetupStarted(string $renderedLocale): void
    {
        self::captureMilestone('setup_started', ['locale' => $renderedLocale]);
        self::scheduleOutboxDrain();
    }

    /** Called once a request has built the schema into an empty database. */
    public static function captureSchemaInstalled(bool $installedByWizard): void
    {
        // Marks a new install, so the first-use milestones below never fire for an upgraded one.
        if (self::installProfile() !== 'test') {
            self::claimMilestone('new_install');
        }
        if (self::hasMilestone('start_fresh_pending')) {
            self::captureStartFreshCompleted();
        } elseif ($installedByWizard) {
            self::captureMilestone('setup_completed');
        }
    }

    /** The database was cleared; the next schema install completes the start fresh. */
    public static function markStartFreshPending(?string $installSource = null): void
    {
        if (self::installProfile() === 'test') {
            return;
        }
        self::claimMilestone('start_fresh_pending');
        if ($installSource !== null && trim($installSource) !== '') {
            self::preserveInstallSource($installSource);
        }
    }

    public static function captureStartFreshCompleted(): void
    {
        self::captureMilestone('start_fresh_completed');
    }

    /** Fixed values only: the data choice the setup dashboard offers. */
    public const DATA_CHOICES = ['demo', 'import', 'empty', 'restore'];

    /** Fixed values only: the import that completed. */
    public const IMPORT_TYPES = ['people', 'roster', 'finance'];

    /**
     * The first way a new install got its data: demo data, an import, a restored backup,
     * or setup finished without either (empty). Once per install; later choices are not reported.
     */
    public static function captureDataChoice(string $choice): void
    {
        if (in_array($choice, self::DATA_CHOICES, true)) {
            self::captureFirstUseMilestone('data_choice', ['choice' => $choice]);
        }
    }

    /** The first staff sign-in of a new install. */
    public static function captureFirstLogin(): void
    {
        self::captureFirstUseMilestone('first_login');
    }

    /** The first import a new install completes; it is also the install's data choice when none was made yet. */
    public static function captureImportCompleted(string $importType): void
    {
        if (!in_array($importType, self::IMPORT_TYPES, true)) {
            return;
        }
        self::captureFirstUseMilestone('import_completed', ['import_type' => $importType]);
        self::captureDataChoice('import');
    }

    /** First-use milestones count only installs created since milestones were recorded, never an upgraded install. */
    private static function captureFirstUseMilestone(string $event, array $properties = []): void
    {
        try {
            $recorded = (string) @file_get_contents(self::milestonePath());
            if (str_contains($recorded, "// $event\n")) {
                return;
            }
            foreach (['new_install', 'setup_completed', 'start_fresh_completed'] as $marker) {
                if (str_contains($recorded, "// $marker\n")) {
                    self::captureMilestone($event, $properties);

                    return;
                }
            }
        } catch (\Throwable $e) {
            error_log('TelemetryService::captureFirstUseMilestone failed: ' . $e->getMessage());
        }
    }

    /** At most once per install: the milestone is claimed before the send, so a lost event is not repeated. */
    private static function captureMilestone(string $event, array $properties = []): void
    {
        try {
            if (self::installProfile() === 'test' || self::hasMilestone($event) || !self::isMilestoneWritable()) {
                return;
            }
            self::capture(
                $event,
                array_replace(self::lifecycleProperties(VersionUtils::getInstalledVersion()), $properties),
                null,
                true,
                ['type' => 'milestone', 'name' => $event],
                'milestone:' . $event
            );
        } catch (\Throwable $e) {
            error_log('TelemetryService::captureMilestone failed: ' . $e->getMessage());
        }
    }

    private static function isMilestoneWritable(): bool
    {
        $path = self::milestonePath();
        if (file_exists($path)) {
            return is_file($path) && is_writable($path);
        }

        $dir = dirname($path);

        return is_dir($dir) && is_writable($dir);
    }

    /** Kept in a file because start fresh and restore replace the database. */
    private static function milestonePath(): string
    {
        return self::$milestonePath ?? dirname(__DIR__, 2) . '/Include/TelemetryMilestones.php';
    }

    private static function hasMilestone(string $name): bool
    {
        return str_contains((string) @file_get_contents(self::milestonePath()), "// $name\n");
    }

    private static function preserveInstallSource(string $installSource): void
    {
        $sanitized = preg_replace('/[\r\n]+/', '', trim($installSource)) ?? '';
        if ($sanitized === '') {
            return;
        }
        $handle = @fopen(self::milestonePath(), 'c+');
        if ($handle === false) {
            return;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return;
            }
            $contents = (string) stream_get_contents($handle);
            $contents = (string) preg_replace('/^\/\/ install_source:.*\R?/m', '', $contents);
            if ($contents === '') {
                $contents = "<?php\n";
            } elseif (!str_ends_with($contents, "\n")) {
                $contents .= "\n";
            }
            $updated = $contents . "// install_source:$sanitized\n";
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $updated);
        } finally {
            fclose($handle);
        }
    }

    private static function readPreservedInstallSource(): ?string
    {
        $contents = @file_get_contents(self::milestonePath());
        if (!is_string($contents)) {
            return null;
        }
        if (preg_match('/^\/\/ install_source:(.+)$/m', $contents, $match) !== 1) {
            return null;
        }
        $source = trim($match[1]);

        return $source !== '' ? $source : null;
    }

    /** True for the one caller that records the milestone; false when already recorded or not writable. */
    private static function claimMilestone(string $name): bool
    {
        $handle = @fopen(self::milestonePath(), 'c+');
        if ($handle === false) {
            return false;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return false;
            }
            $contents = (string) stream_get_contents($handle);
            $line = "// $name\n";
            if (str_contains($contents, $line)) {
                return false;
            }
            $line = ($contents === '' ? "<?php\n" : '') . $line;

            return fwrite($handle, $line) === strlen($line);
        } finally {
            fclose($handle);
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
        ]), null, false);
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

    /**
     * Sent at every level when the admin starts applying a release, so started minus completed minus failed
     * counts the upgrades that never finished. A reinstall never reports completion, so it is not counted.
     */
    public static function captureUpgradeStarted(string $toVersion): void
    {
        try {
            $fromVersion = VersionUtils::getInstalledVersion();
            if (self::installProfile() === 'test' || $toVersion === $fromVersion) {
                return;
            }
            $distinctId = self::installId() ?? '';
            if ($distinctId === '') {
                return;
            }
            $properties = array_merge(self::lifecycleProperties($fromVersion), [
                'from_version' => $fromVersion,
                'to_version' => $toVersion,
            ]);
            $payload = self::buildPayload('upgrade_started', $properties, $distinctId);
            $result = self::enqueueOutbox([
                'payload'    => $payload,
                'dedupe_key' => 'upgrade_started:' . $payload['uuid'],
                'claim'      => null,
            ]);
            if ($result['success']) {
                if (!$result['retained']) {
                    self::scheduleOutboxDrain();
                }
                // If the event was retained (duplicate), do not schedule a new drain;
                // the existing entry will be handled by the drain mechanism.
            } else {
                // enqueueOutbox failed; fall back to deferred send
                self::deferTelemetry(static function () use ($payload): void {
                    if (!self::isInBackoff()) {
                        $startedAt = self::now();
                        if (self::sendPayload($payload)) {
                            self::clearFailureBackoff($startedAt);
                        } else {
                            self::recordFailureBackoff();
                        }
                    }
                });
            }
        } catch (\Throwable) {
            // Telemetry must never stop an upgrade.
        }
    }

    public static function captureUpgradeSqlDuration(string $version, int $durationMs, bool $completed): void
    {
        if (!self::isEnabled()) {
            return;
        }

        self::capture($completed ? 'upgrade_sql_completed' : 'upgrade_sql_failed', array_merge(self::baseProperties(), [
            'upgrade_version' => $version,
            'duration_ms' => $durationMs,
        ]));
    }

    public static function captureUpgradeSqlError(string $version, int $durationMs, string $databaseError): void
    {
        self::captureUpgradeFailure($version, 'sql_error');
        if (!self::isEnabled()) {
            return;
        }
        $databaseError = self::sanitizeDatabaseError($databaseError);

        self::capture('upgrade_sql_failed', array_merge(self::baseProperties(), [
            'upgrade_version' => $version,
            'duration_ms' => $durationMs,
            'database_error' => $databaseError,
        ]));
    }

    /** Fixed codes only: a free-text reason could carry details of a church's installation. */
    private const INSTALL_FAILURE_REASONS = [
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
        if ($e instanceof \PDOException && isset($e->errorInfo[1])) {
            return (int) $e->errorInfo[1];
        }

        return preg_match('/\[(\d{3,4})\]/', $e->getMessage(), $matches) === 1 ? (int) $matches[1] : 0;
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
     * install that finally succeeds share one ID. Sent at every level.
     */
    public static function captureInstallFailure(string $reason, ?string $serverVersion = null, ?int $databaseErrorCode = null): void
    {
        $installId = self::installId();
        if ($installId === null) {
            return;
        }
        $properties = array_merge(self::lifecycleProperties(VersionUtils::getInstalledVersion()), [
            'failure_reason' => in_array($reason, self::INSTALL_FAILURE_REASONS, true) ? $reason : 'other',
        ]);
        if ($databaseErrorCode !== null) {
            $properties['database_error_code'] = $databaseErrorCode;
        }
        if ($serverVersion !== null && $serverVersion !== '') {
            // The caller may know the attempted server version even when no
            // connection is available here (e.g. the setup wizard's own probe
            // succeeded before a later step failed).
            $properties = array_merge($properties, self::databaseProperties($serverVersion));
        }
        self::capture('install_failed', $properties, $installId);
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
        if ($failedChecks === [] || ($installId = self::installId()) === null) {
            return;
        }

        self::capture('setup_checks_bypassed', array_merge(self::lifecycleProperties(VersionUtils::getInstalledVersion()), [
            'failed_checks' => $failedChecks,
        ]), $installId);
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
        $installId = self::installId();
        sort($failedRequirements);
        $markerKey = 'requirements|' . implode('|', $failedRequirements);
        if ($installId === null || !self::canLogToday($markerKey)) {
            return;
        }
        self::capture(
            'requirements_failed',
            array_merge(self::lifecycleProperties(VersionUtils::getInstalledVersion()), [
                'failed_requirements' => $failedRequirements,
            ]),
            $installId,
            true,
            self::buildLogMarkerClaim($markerKey),
            'log:' . gmdate('Y-m-d') . ':' . $markerKey
        );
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
        $installId = self::installId();
        if ($installId === null || !self::canLogToday('install_gaps', $installId)) {
            return;
        }
        self::capture(
            'install_gaps',
            [
                'missing_files' => $missingFiles,
                'changed_files' => $changedFiles,
                'unmet_checks' => $unmetChecks,
            ],
            $installId,
            true,
            self::buildLogMarkerClaim('install_gaps', $installId),
            'log:' . gmdate('Y-m-d') . ':install_gaps:' . $installId
        );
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

    /** Fixed states for version_mismatch: the failed upgrade page and the database-newer-than-software page. */
    public const VERSION_MISMATCH_STATES = ['upgrade_failed', 'database_newer'];

    /**
     * Counts installations whose database and application versions are out of sync. Sent at every level, like
     * upgrade_failed, so the count is complete; each state and version pair is reported once per UTC day.
     */
    public static function captureVersionMismatch(string $dbVersion, string $state): void
    {
        $markerKey = 'version_mismatch|' . $state . '|' . $dbVersion;
        if (self::installProfile() === 'test' || !in_array($state, self::VERSION_MISMATCH_STATES, true)
            || !self::canLogToday($markerKey)) {
            return;
        }
        $installId = self::installId();
        if ($installId === null) {
            return;
        }
        self::capture(
            'version_mismatch',
            array_merge(self::lifecycleProperties(VersionUtils::getInstalledVersion()), [
                'db_version' => $dbVersion,
                'mismatch_state' => $state,
            ]),
            $installId,
            true,
            self::buildLogMarkerClaim($markerKey),
            'log:' . gmdate('Y-m-d') . ':' . $markerKey
        );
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
     * Hashed from the document root's device and inode, which hold no server name or path, so repeated
     * attempts on a server that cannot write the system ID file still count as one installation.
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

        return $stat === false ? null : 'install-' . substr(sha1($stat['dev'] . '|' . $stat['ino']), 0, 32);
    }

    /** Fixed codes only: a free-text reason could carry details of a church's installation. */
    public const UPGRADE_FAILURE_REASONS = ['no_upgrade_path', 'script_interrupted', 'sql_error'];

    /** Sent at every level so failed upgrades get fixed. */
    public static function captureUpgradeFailure(string $version, string $reason, ?string $upgradeScript = null): void
    {
        if (self::installProfile() === 'test') {
            return;
        }
        try {
            $fromVersion = VersionUtils::getDBVersion();
        } catch (\Throwable) {
            try {
                $fromVersion = SystemConfig::getValue('sTelemetryLifecycleVersion') ?: null;
            } catch (\Throwable) {
                $fromVersion = null;
            }
        }
        $reason = in_array($reason, self::UPGRADE_FAILURE_REASONS, true) ? $reason : 'other';

        // A failing install is retried on every request; report each from-version and reason once per UTC day.
        $dedupeKey = gmdate('Y-m-d') . '|' . $fromVersion . '|' . $reason;
        try {
            if (SystemConfig::getValue('sTelemetryUpgradeFailureKey') === $dedupeKey) {
                return;
            }
        } catch (\Throwable) {
            // The upgrade may be failing because the configuration table is unusable; report anyway.
        }

        $properties = array_merge(self::lifecycleProperties(VersionUtils::getInstalledVersion()), [
            'from_version' => $fromVersion,
            'failure_reason' => $reason,
            'upgrade_version' => $version,
        ]);
        $script = self::sanitizeUpgradeScript($upgradeScript);
        if ($script !== null) {
            $properties['upgrade_script'] = $script;
        }

        self::capture(
            'upgrade_failed',
            $properties,
            null,
            true,
            ['type' => 'upgrade_failure', 'key' => $dedupeKey],
            'upgrade_failure:' . $dedupeKey
        );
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

    public static function captureUpgradeInterruption(string $version, int $elapsedMs): void
    {
        self::captureUpgradeFailure($version, 'script_interrupted');
        if (!self::isEnabled()) {
            return;
        }
        self::capture('upgrade_script_interrupted', array_merge(self::baseProperties(), [
            'upgrade_version' => $version,
            'elapsed_ms' => $elapsedMs,
        ]));
    }

    /**
     * Forward a Monolog record as a log_error event.
     * PostHogLogHandler filters by level before message scrubbing.
     */
    public static function captureLogEvent(LogRecord $record): void
    {
        if (!self::isEnabled()) {
            return;
        }

        $message = self::scrubLogMessage($record->message);
        $markerKey = $record->level->name . '|' . $message;
        if (!self::canLogToday($markerKey)) {
            return;
        }

        $properties = array_merge(self::baseProperties(), [
            'level'          => $record->level->name,
            'message'        => $message,
            'channel'        => $record->channel,
            'correlation_id' => $record->extra['correlation_id'] ?? null,
            // Raw request paths and remote_ip can identify church records or users.
        ]);

        if ($record->message === 'User lacks required role' && isset($record->context['role_name'])) {
            $properties['route_pattern'] = $record->context['route_pattern'] ?? null;
            $properties['required_role'] = $record->context['role_name'];
            $properties['role_flags'] = array_filter($record->context['role_flags'] ?? [], 'is_bool');
        }

        self::capture(
            'log_error',
            $properties,
            null,
            true,
            self::buildLogMarkerClaim($markerKey),
            'log:' . gmdate('Y-m-d') . ':' . $markerKey
        );
    }

    private static function stateDirectory(): ?string
    {
        $owner = function_exists('posix_geteuid') ? (string) posix_geteuid() : 'default';
        $directory = self::$logDedupeDirectory ?? (sys_get_temp_dir() . '/churchcrm-telemetry-' . self::installationScopeHash() . '-' . $owner);
        if (!file_exists($directory)) {
            if (is_link($directory) || (!@mkdir($directory, 0700, true) && !is_dir($directory))) {
                return null;
            }
            @chmod($directory, 0700);
        }
        if (is_link($directory) || !is_dir($directory)) {
            return null;
        }
        if (function_exists('posix_geteuid') && @fileowner($directory) !== posix_geteuid()) {
            return null;
        }
        if (DIRECTORY_SEPARATOR === '/') {
            $perms = @fileperms($directory);
            if ($perms === false || ($perms & 0077) !== 0) {
                return null;
            }
        }

        return $directory;
    }

    private static function rejectUnsafeStateDirectory(string $directory): bool
    {
        if (is_link($directory)) {
            return true;
        }
        if (!is_dir($directory)) {
            return true;
        }
        if (function_exists('posix_geteuid') && @fileowner($directory) !== posix_geteuid()) {
            return true;
        }
        if (DIRECTORY_SEPARATOR === '/') {
            $perms = @fileperms($directory);
            if ($perms === false || ($perms & 0077) !== 0) {
                return true;
            }
        }
        return false;
    }

    private static function buildLogMarkerClaim(string $key, ?string $installId = null): array
    {
        $scope = $installId ?? (self::installProfile() . '|' . (SystemConfig::isInitialized() ? self::getLevel() : ''));

        return [
            'type' => 'log_marker',
            'key' => $key,
            'install_id' => $installId,
            'date' => gmdate('Y-m-d'),
            'scope' => $scope,
        ];
    }

    private static function logMarkerPath(string $key, ?string $installId = null, ?string $date = null, ?string $scope = null): ?string
    {
        $directory = self::stateDirectory();
        if ($directory === null) {
            return null;
        }
        $scope ??= $installId ?? (self::installProfile() . '|' . (SystemConfig::isInitialized() ? self::getLevel() : ''));

        return $directory . '/' . sha1(($date ?? gmdate('Y-m-d')) . '|' . $scope . '|' . $key);
    }

    private static function canLogToday(string $key, ?string $installId = null): bool
    {
        $marker = self::logMarkerPath($key, $installId);
        if ($marker === null) {
            return $installId === null;
        }

        return !file_exists($marker);
    }

    private static function claimLogMarkerToday(string $key, ?string $installId = null, ?string $date = null, ?string $scope = null): void
    {
        $marker = self::logMarkerPath($key, $installId, $date, $scope);
        if ($marker === null || is_link($marker)) {
            return;
        }
        $handle = @fopen($marker, 'x');
        if ($handle !== false) {
            fclose($handle);
        }
    }

    public static function scrubLogMessage(string $message): string
    {
        $message = preg_replace('/SQLSTATE\[[^\]]*\].*$/s', '[database error]', $message) ?? '';
        $message = preg_replace('/[A-Z0-9.!#$%&\x27*+\/=?^_`{|}~-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $message) ?? '';

        return mb_substr(self::scrubHostDetails($message), 0, 500);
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

    public static function heartbeatProperties(string $version): array
    {
        $properties = self::lifecycleProperties($version);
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
            $statement = Propel::getConnection()->prepare(
                'SELECT COUNT(*) FROM user_usr WHERE usr_LoginCount > 0 AND usr_LastLogin >= ?'
            );
            $statement->execute([$cutoff]);

            return self::activeUsersBucketFromCount((int) $statement->fetchColumn());
        } catch (\Throwable) {
            return null;
        }
    }

    private static function pluginProperties(): array
    {
        if (!isset($_SESSION) || !SystemURLs::getDocumentRoot()) {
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
            'os_family'   => explode(' ', (string) php_uname('s'), 2)[0],
            'install_path_type' => empty(SystemURLs::getRootPath()) ? 'root' : 'subdirectory',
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

    private static function now(): int
    {
        return self::$nowOverride ?? time();
    }

    private static function installationScopeHash(): string
    {
        return substr(sha1(self::milestonePath()), 0, 16);
    }

    private static function backoffPath(): ?string
    {
        $directory = self::stateDirectory();

        return $directory === null ? null : $directory . '/backoff-' . self::installationScopeHash();
    }

    private static function isInBackoff(): bool
    {
        $path = self::backoffPath();
        if ($path === null || is_link($path) || !is_file($path)) {
            return false;
        }
        $parts = explode('|', trim((string) @file_get_contents($path)), 2);
        $retryAt = (int) ($parts[0] ?? 0);

        return $retryAt > 0 && self::now() < $retryAt;
    }

    private static function recordFailureBackoff(): void
    {
        $path = self::backoffPath();
        if ($path !== null) {
            $now = self::now();
            self::writeAtomically($path, ($now + self::FAILURE_BACKOFF_SECONDS) . '|' . $now);
        }
    }

    private static function clearFailureBackoff(int $startedAt): void
    {
        $path = self::backoffPath();
        if ($path === null || is_link($path) || !is_file($path)) {
            return;
        }
        $parts = explode('|', trim((string) @file_get_contents($path)), 2);
        $recordedAt = (int) ($parts[1] ?? 0);
        if ($recordedAt > $startedAt) {
            return;
        }
        @unlink($path);
    }

    private static function outboxPath(): ?string
    {
        $directory = self::stateDirectory();

        return $directory === null ? null : $directory . '/outbox-' . self::installationScopeHash() . '.json';
    }

    private static function hasOutboxEntries(): bool
    {
        $path = self::outboxPath();

        return $path !== null && !is_link($path) && is_file($path) && filesize($path) > 2;
    }

    private static function writeAtomically(string $path, string $contents): bool
    {
        if (is_link($path)) {
            return false;
        }
        $tmp = @tempnam(dirname($path), 'crm-telemetry-');
        if ($tmp === false) {
            return false;
        }
        if (@file_put_contents($tmp, $contents) !== strlen($contents)) {
            @unlink($tmp);

            return false;
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    private static function enqueueOutbox(array $entry): array
    {
        $path = self::outboxPath();
        if ($path === null || is_link($path)) {
            return ['retained' => false, 'success' => false];
        }
        $lockPath = $path . '.lock';
        if (is_link($lockPath)) {
            return ['retained' => false, 'success' => false];
        }
        $lock = @fopen($lockPath, 'c+');
        if ($lock === false) {
            return ['retained' => false, 'success' => false];
        }
        try {
            if (!flock($lock, LOCK_EX) || is_link($path)) {
                return ['retained' => false, 'success' => false];
            }
            if (is_file($path)) {
                $raw = @file_get_contents($path);
                if ($raw === false) {
                    return ['retained' => false, 'success' => false];
                }
            } else {
                $raw = '';
            }
            $entries = $raw !== '' ? json_decode($raw, true) : [];

            if (!is_array($entries)) {
                $entries = [];
            }
            $dedupeKey = $entry['dedupe_key'] ?? '';
            if ($dedupeKey !== '') {
                foreach ($entries as $existing) {
                    if (($existing['dedupe_key'] ?? '') === $dedupeKey) {
                        return ['retained' => true, 'success' => true];
                    }
                }
            }
            $entries[] = $entry;
            while (count($entries) > self::OUTBOX_LIMIT) {
                $evictIndex = null;
                foreach ($entries as $idx => $item) {
                    if (($item['claim']['type'] ?? '') !== 'milestone') {
                        $evictIndex = $idx;
                        break;
                    }
                }
                if ($evictIndex === null) {
                    array_shift($entries);
                } else {
                    array_splice($entries, $evictIndex, 1);
                }
            }
            $encoded = json_encode($entries);
            if ($encoded === false) {
                return ['retained' => false, 'success' => false];
            }

            $success = self::writeAtomically($path, $encoded);
            return ['retained' => false, 'success' => $success];
        } finally {
            fclose($lock);
        }
    }

    private static function readOutboxSnapshot(string $path): ?array
    {
        $lockPath = $path . '.lock';
        if (is_link($lockPath)) {
            return null;
        }
        $lock = @fopen($lockPath, 'c+');
        if ($lock === false) {
            return null;
        }
        try {
            if (!flock($lock, LOCK_EX) || is_link($path)) {
                return null;
            }
            if (!is_file($path)) {
                return [];
            }
            $raw = @file_get_contents($path);
            if ($raw === false) {
                return null;
            }
            $entries = $raw !== '' ? json_decode($raw, true) : [];

            return is_array($entries) ? $entries : [];
        } finally {
            fclose($lock);
        }
    }

    private static function pruneOutboxByUuids(string $path, array $processedUuids): void
    {
        $lockPath = $path . '.lock';
        if (is_link($lockPath)) {
            return;
        }
        $lock = @fopen($lockPath, 'c+');
        if ($lock === false) {
            return;
        }
        try {
            if (!flock($lock, LOCK_EX) || is_link($path) || !is_file($path)) {
                return;
            }
            $raw = @file_get_contents($path);
            if ($raw === false) {
                return;
            }
            $entries = $raw !== '' ? json_decode($raw, true) : [];
            if (!is_array($entries) || $entries === []) {
                if (!is_link($path)) {
                    @unlink($path);
                }

                return;
            }
            if ($processedUuids === []) {
                return;
            }
            $remove = array_flip($processedUuids);
            $remaining = array_values(array_filter(
                $entries,
                static fn ($item): bool => is_array($item) && !isset($remove[(string) ($item['payload']['uuid'] ?? '')])
            ));
            if ($remaining === []) {
                if (!is_link($path)) {
                    @unlink($path);
                }

                return;
            }
            $encoded = json_encode($remaining);
            if ($encoded !== false) {
                self::writeAtomically($path, $encoded);
            }
        } finally {
            fclose($lock);
        }
    }

    /** @return 'ok'|'busy'|'failed' */
    private static function flushOutbox(): string
    {
        $path = self::outboxPath();
        if ($path === null || is_link($path) || !is_file($path)) {
            return 'ok';
        }
        $drainLockPath = dirname($path) . '/flush-' . self::installationScopeHash() . '.lock';
        if (is_link($drainLockPath)) {
            return 'busy';
        }
        $drainLock = @fopen($drainLockPath, 'c+');
        if ($drainLock === false) {
            return 'busy';
        }
        try {
            if (!flock($drainLock, LOCK_EX | LOCK_NB)) {
                return 'busy';
            }

            $entries = self::readOutboxSnapshot($path);
            if ($entries === null) {
                return 'busy';
            }
            if ($entries === []) {
                self::pruneOutboxByUuids($path, []);

                return 'ok';
            }

            $drainDeadline = min(
                microtime(true) + self::OUTBOX_DRAIN_BUDGET_SECONDS,
                self::$telemetryDeadline ?? INF
            );
            $currentInstallId = self::installId();
            $processedUuids = [];

            foreach ($entries as $entry) {
                if (microtime(true) >= $drainDeadline) {
                    self::pruneOutboxByUuids($path, $processedUuids);

                    return 'busy';
                }

                $uuid = (string) ($entry['payload']['uuid'] ?? '');
                $claim = is_array($entry['claim'] ?? null) ? $entry['claim'] : null;
                $sameInstall = $currentInstallId !== null && ($entry['payload']['distinct_id'] ?? '') === $currentInstallId;
                if ($sameInstall && self::isClaimAlreadySatisfied($claim)) {
                    if ($uuid !== '') {
                        $processedUuids[] = $uuid;
                    }
                    continue;
                }
                if (!is_array($entry['payload'] ?? null)) {
                    continue;
                }

                $payload = $entry['payload'];
                if ($sameInstall && ($claim['type'] ?? '') === 'lifecycle_version' && SystemConfig::isInitialized()) {
                    try {
                        $covered = ConfigQuery::create()->findOneByName('sTelemetryLifecycleVersion')?->getValue() ?? '';
                    } catch (\Throwable $e) {
                        error_log('TelemetryService::flushOutbox lifecycle lookup failed: ' . $e->getMessage());
                        self::pruneOutboxByUuids($path, $processedUuids);

                        return 'failed';
                    }
                    $targetVersion = (string) ($claim['version'] ?? '');
                    if ($targetVersion !== '' && $covered !== $targetVersion) {
                        $resolved = self::buildLifecycleEvent((string) ($claim['level'] ?? self::getLevel()), $currentInstallId, $covered, $targetVersion);
                        if ($resolved !== null) {
                            $payload['event'] = $resolved['event'];
                            $payload['properties'] = $resolved['properties'] + ['$process_person_profile' => false, '$geoip_disable' => true];
                        }
                    }
                }

                $timeout = self::captureTimeoutSeconds();
                if ($timeout <= 0.0) {
                    self::pruneOutboxByUuids($path, $processedUuids);

                    return 'busy';
                }
                $startedAt = self::now();
                if (!self::sendPayload($payload, $timeout)) {
                    self::recordFailureBackoff();
                    self::pruneOutboxByUuids($path, $processedUuids);

                    return 'failed';
                }

                self::clearFailureBackoff($startedAt);
                if ($sameInstall) {
                    self::applyClaim($claim, $currentInstallId);
                }
                if ($uuid !== '') {
                    $processedUuids[] = $uuid;
                }
            }

            self::pruneOutboxByUuids($path, $processedUuids);

            return 'ok';
        } finally {
            fclose($drainLock);
        }
    }

    private static function isClaimAlreadySatisfied(?array $claim): bool
    {
        if ($claim === null) {
            return false;
        }
        $type = $claim['type'] ?? '';
        if ($type === 'milestone') {
            return self::hasMilestone((string) ($claim['name'] ?? ''));
        }
        if ($type === 'upgrade_failure') {
            try {
                return SystemConfig::getValue('sTelemetryUpgradeFailureKey') === ($claim['key'] ?? '');
            } catch (\Throwable) {
                return false;
            }
        }
        if ($type === 'lifecycle_version') {
            try {
                return SystemConfig::getValue('sTelemetryLifecycleVersion') === ($claim['version'] ?? '');
            } catch (\Throwable) {
                return false;
            }
        }
        if ($type === 'log_marker') {
            $marker = self::logMarkerPath(
                (string) ($claim['key'] ?? ''),
                $claim['install_id'] ?? null,
                is_string($claim['date'] ?? null) ? $claim['date'] : null,
                is_string($claim['scope'] ?? null) ? $claim['scope'] : null
            );

            return $marker !== null && file_exists($marker);
        }

        return false;
    }

    private static function applyClaim(?array $claim, ?string $installId = null): void
    {
        if ($claim === null) {
            return;
        }
        match ($claim['type'] ?? '') {
            'milestone' => self::claimMilestone((string) ($claim['name'] ?? '')),
            'upgrade_failure' => self::persistUpgradeFailureKey((string) ($claim['key'] ?? '')),
            'log_marker' => self::claimLogMarkerToday(
                (string) ($claim['key'] ?? ''),
                $claim['install_id'] ?? null,
                is_string($claim['date'] ?? null) ? $claim['date'] : null,
                is_string($claim['scope'] ?? null) ? $claim['scope'] : null
            ),
            'lifecycle_version' => self::persistLifecycleVersion((string) ($claim['version'] ?? ''), $installId),
            default => null,
        };
    }

    private static function pendingLifecyclePath(): ?string
    {
        $directory = self::stateDirectory();

        return $directory === null ? null : $directory . '/pending-lifecycle-' . self::installationScopeHash();
    }

    private static function applyPendingLifecycleClaim(?string $installId = null): void
    {
        $path = self::pendingLifecyclePath();
        if ($path === null || is_link($path) || !is_file($path) || !SystemConfig::isInitialized()) {
            return;
        }
        $raw = trim((string) @file_get_contents($path));
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            @unlink($path);

            return;
        }
        $version = (string) ($data['version'] ?? '');
        $ownerId = (string) ($data['install_id'] ?? '');
        if ($version === '' || $ownerId === '') {
            @unlink($path);

            return;
        }
        if ($installId !== null && $ownerId !== $installId) {
            return;
        }
        try {
            SystemConfig::setValue('sTelemetryLifecycleVersion', $version);
            @unlink($path);
        } catch (\Throwable) {
        }
    }

    private static function persistLifecycleVersion(string $version, ?string $installId = null): void
    {
        if ($version === '') {
            return;
        }
        try {
            if (SystemConfig::isInitialized()) {
                SystemConfig::setValue('sTelemetryLifecycleVersion', $version);

                return;
            }
        } catch (\Throwable) {
        }
        $path = self::pendingLifecyclePath();
        if ($path !== null && $installId !== null && $installId !== '') {
            $encoded = json_encode(['version' => $version, 'install_id' => $installId]);
            if ($encoded !== false) {
                self::writeAtomically($path, $encoded);
            }
        }
    }

    private static function persistUpgradeFailureKey(string $dedupeKey): void
    {
        if ($dedupeKey === '') {
            return;
        }
        try {
            SystemConfig::setValue('sTelemetryUpgradeFailureKey', $dedupeKey);
        } catch (\Throwable) {
            // The upgrade may be failing because the configuration table is unusable.
        }
    }

    private static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function buildPayload(string $event, array $properties, string $distinctId): array
    {
        // Every event describes an installation, never a person.
        $properties['$process_person_profile'] = false;

        return [
            'api_key'     => self::POSTHOG_KEY,
            'event'       => $event,
            'distinct_id' => $distinctId,
            'properties'  => $properties + ['$geoip_disable' => true],
            'uuid'        => self::generateUuidV4(),
            'timestamp'   => gmdate('c'),
        ];
    }

    private static function scheduleOutboxDrain(): void
    {
        if (self::installProfile() === 'test' || self::isInBackoff() || !self::hasOutboxEntries()) {
            return;
        }
        self::deferTelemetry(static function (): void {
            if (!self::isInBackoff() && self::hasOutboxEntries()) {
                self::flushOutbox();
            }
        });
    }

    private static function deferTelemetry(callable $work): void
    {
        AfterResponse::defer(static function () use ($work): void {
            if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
                $budget = AfterResponse::didFinishEarly()
                    ? self::OUTBOX_DRAIN_BUDGET_SECONDS
                    : self::UNFINISHED_RESPONSE_BUDGET_SECONDS;
                self::$telemetryDeadline ??= microtime(true) + $budget;
            }
            try {
                $work();
            } catch (\Throwable $e) {
                error_log('TelemetryService deferred work failed: ' . $e->getMessage());
            }
        });
    }

    private static function sendWithBackoff(string $event, array $properties, string $distinctId): bool
    {
        if (self::isInBackoff()) {
            return false;
        }
        $timeout = self::captureTimeoutSeconds();
        if ($timeout <= 0.0) {
            return false;
        }
        $startedAt = self::now();
        $acknowledged = self::sendPayload(self::buildPayload($event, $properties, $distinctId), $timeout);
        if ($acknowledged) {
            self::clearFailureBackoff($startedAt);
        } else {
            self::recordFailureBackoff();
        }

        return $acknowledged;
    }

    private static function sendLifecycleWithBackoff(string $event, array $properties, string $distinctId, string $version, string $coveredVersion = ''): bool
    {
        if (self::isInBackoff()) {
            return false;
        }

        $payload = self::buildPayload($event, $properties, $distinctId);
        $timeout = self::captureTimeoutSeconds();
        if ($timeout <= 0.0) {
            self::enqueueOutbox([
                'payload'    => $payload,
                'dedupe_key' => 'lifecycle:' . $coveredVersion . '->' . $version,
                'claim'      => ['type' => 'lifecycle_version', 'version' => $version],
            ]);

            return false;
        }
        $startedAt = self::now();
        if (self::sendPayload($payload, $timeout)) {
            self::clearFailureBackoff($startedAt);

            return true;
        }

        self::enqueueOutbox([
            'payload'    => $payload,
            'dedupe_key' => 'lifecycle:' . $coveredVersion . '->' . $version,
            'claim'      => ['type' => 'lifecycle_version', 'version' => $version],
        ]);
        self::recordFailureBackoff();

        return false;
    }

    /**
     * Queue an HTTP POST to PostHog /capture after the response is sent.
     * Failed release-critical events enter a small retryable outbox and back off on outages.
     */
    private static function capture(
        string $event,
        array $properties,
        ?string $distinctId = null,
        bool $retryable = true,
        ?array $claim = null,
        ?string $dedupeKey = null
    ): bool {
        if (in_array(self::installProfile(), ['test'], true)) {
            return true;
        }

        $distinctId ??= self::installId() ?? '';
        if ($distinctId === '') {
            return false;
        }

        $payload = self::buildPayload($event, $properties, $distinctId);
        $entry = [
            'payload'    => $payload,
            'dedupe_key' => $dedupeKey ?? '',
            'claim'      => $claim,
        ];

        self::deferTelemetry(static function () use ($payload, $retryable, $claim, $entry, $dedupeKey): void {
            if (self::isInBackoff()) {
                if ($retryable && !self::isClaimAlreadySatisfied($claim)) {
                    self::enqueueOutbox($entry);
                }

                return;
            }

            if ($retryable && self::hasOutboxEntries()) {
                self::flushOutbox();
            }

            $claimLock = self::acquireClaimLock($claim, $dedupeKey);
            try {
                if (self::isClaimAlreadySatisfied($claim)) {
                    return;
                }
                if (self::isInBackoff()) {
                    if ($retryable) {
                        self::enqueueOutbox($entry);
                    }

                    return;
                }

                $timeout = self::captureTimeoutSeconds($retryable);
                if ($timeout <= 0.0) {
                    if ($retryable) {
                        self::enqueueOutbox($entry);
                    }

                    return;
                }
                $startedAt = self::now();
                if (self::sendPayload($payload, $timeout)) {
                    self::clearFailureBackoff($startedAt);
                    self::applyClaim($claim, $payload['distinct_id'] ?? null);

                    return;
                }

                self::recordFailureBackoff();
                if ($retryable) {
                    self::enqueueOutbox($entry);
                }
            } finally {
                if ($claimLock !== null) {
                    fclose($claimLock);
                }
            }
        });

        return true;
    }

    /** @return resource|null */
    private static function acquireClaimLock(?array $claim, ?string $dedupeKey)
    {
        if ($claim === null || $dedupeKey === null || $dedupeKey === '') {
            return null;
        }
        $directory = self::stateDirectory();
        if ($directory === null) {
            return null;
        }
        $lockPath = $directory . '/claim-' . self::installationScopeHash() . '-' . sha1($dedupeKey) . '.lock';
        if (is_link($lockPath)) {
            return null;
        }
        $handle = @fopen($lockPath, 'c+');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    private static function captureTimeoutSeconds(bool $retryable = true): float
    {
        $timeout = $retryable && (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg'
            || function_exists('fastcgi_finish_request')
            || function_exists('frankenphp_finish_request'))
            ? (float) self::CAPTURE_TIMEOUT_SECONDS
            : 1.0;

        if (self::$telemetryDeadline !== null) {
            $timeout = min($timeout, self::$telemetryDeadline - microtime(true));
        }

        return max(0.0, $timeout);
    }

    private static function sendPayload(array $payload, ?float $timeout = null): bool
    {
        $timeout ??= self::captureTimeoutSeconds();
        if ($timeout <= 0.0) {
            return false;
        }
        $timeoutMilliseconds = (int) floor($timeout * 1000);
        if ($timeoutMilliseconds <= 0) {
            return false;
        }
        $encoded = json_encode($payload);
        if ($encoded === false) {
            return false;
        }

        try {
            $ch = curl_init(self::POSTHOG_CAPTURE_ENDPOINT . '?ip=0'); // ip=0: PostHog must not store this server's address
            if ($ch === false) {
                return false;
            }
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $encoded,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT_MS     => $timeoutMilliseconds,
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
        } catch (\Throwable $e) {
            error_log('TelemetryService::capture failed: ' . $e->getMessage());

            return false;
        }
    }

    private static function receivedCaptureAcknowledgement(string|false $response, int $httpStatus): bool
    {
        return $response !== false && $httpStatus === 200;
    }
}
