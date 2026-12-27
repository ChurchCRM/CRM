<?php

namespace ChurchCRM\Service;

use ChurchCRM\data\Countries;
use ChurchCRM\dto\Prerequisite;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Config;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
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
    private const string UPGRADE_SOURCE_KEY = 'sTelemetryUpgradeSource';
    private const int PLUGIN_ID_LIMIT = 100;
    private const int CAPTURE_TIMEOUT_SECONDS = 5;

    private static array $installProfileCache = [];
    private static ?string $logDedupeDirectory = null;
    private static ?string $fallbackMarkerDirectory = null;
    private static ?string $milestonePath = null;
    /** @var (\Closure(): ?string)|null */
    private static ?\Closure $containerResolver = null;
    private static ?bool $gitCheckoutOverride = null;
    /** @var list<callable(): void> */
    private static array $deferredQueue = [];
    private static bool $shutdownRegistered = false;
    /** @var array<string, true> */
    private static array $inFlightClaims = [];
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

        // Skip the lock and queries on the common request: nothing is due.
        if (SystemConfig::getValue('sTelemetryLifecycleVersion') === VersionUtils::getInstalledVersion()
            && SystemConfig::getValue('sTelemetryHeartbeatDate') === gmdate('Y-m-d')) {
            return;
        }

        if ($send !== null) {
            self::runLifecycleSync($level, $systemId, $send);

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
            $currentVersion = VersionUtils::getInstalledVersion();
            $coveredVersion = $send === null
                ? (ConfigQuery::create()->findOneByName('sTelemetryLifecycleVersion')?->getValue() ?? '')
                : SystemConfig::getValue('sTelemetryLifecycleVersion');
            try {
                $upgradeSource = self::upgradeSource();
            } catch (\Throwable $e) {
                // Reporting now would send the wrong from_version for good. The next request retries.
                error_log('TelemetryService could not read the upgrade source: ' . $e->getMessage());

                return;
            }
            $recordedFrom = $upgradeSource !== null && $upgradeSource['to'] === $currentVersion ? $upgradeSource['from'] : '';
            // A blocked or pending upgrade is not complete: reporting it now would hide the real completion.
            $lifecycleEvent = self::isDatabaseAt($currentVersion)
                ? self::buildLifecycleEvent($level, $systemId, $coveredVersion, $currentVersion, $recordedFrom)
                : null;
            if ($lifecycleEvent !== null) {
                if ($lifecycleEvent['event'] === 'upgrade_completed') {
                    // An upgrade that arrived outside the in-app path (manual file
                    // replacement, a Docker image swap, a hosting panel install) never
                    // ran captureUpgradeStarted() on the old code, so emit the same
                    // upgrade_started event here, destination-side, before completion.
                    $startedVersion = $send === null
                        ? (ConfigQuery::create()->findOneByName('sTelemetryUpgradeStartedVersion')?->getValue() ?? '')
                        : self::upgradeStartedVersion();
                    $startedEvent = self::buildUpgradeStartedEvent(
                        (string) $lifecycleEvent['properties']['from_version'],
                        $currentVersion,
                        $startedVersion === '' && self::isMarkerRecorded('upgrade_started|' . $currentVersion, $systemId, self::PENDING_START_MARKER_DATE)
                            ? $currentVersion : $startedVersion
                    );
                    if ($startedEvent !== null) {
                        $startedAcknowledged = $send !== null
                            ? $send($startedEvent['event'], $startedEvent['properties'])
                            : self::sendNow($startedEvent['event'], $startedEvent['properties'], $systemId);
                        if ($startedAcknowledged === false) {
                            return;
                        }
                        self::recordUpgradeStartedVersion($currentVersion);
                    }
                }
                $acknowledged = $send !== null
                    ? $send($lifecycleEvent['event'], $lifecycleEvent['properties'])
                    : self::sendNow($lifecycleEvent['event'], $lifecycleEvent['properties'], $systemId);
                if ($acknowledged === false) {
                    return;
                }
                SystemConfig::setValue('sTelemetryLifecycleVersion', $currentVersion);
                // A later downgrade and re-upgrade to this version reports its own start.
                self::recordUpgradeStartedVersion('');
                self::forgetMarker('upgrade_started|' . $currentVersion, $systemId, self::PENDING_START_MARKER_DATE);
                $coveredVersion = $currentVersion;
            }

            // Also clears a record left by a request that stopped after the marker was written.
            // A target newer than this code belongs to an upgrade another request is running.
            if ($upgradeSource !== null && ($upgradeSource['to'] === $currentVersion
                ? $coveredVersion === $currentVersion
                : version_compare($upgradeSource['to'], $currentVersion, '<'))) {
                self::retireUpgradeSource($upgradeSource['raw']);
            }

            // One heartbeat per UTC day records reporting presence, including container health checks (docs/maintainers/telemetry-events.md).
            $today = gmdate('Y-m-d');
            $lastHeartbeat = $send === null
                ? (ConfigQuery::create()->findOneByName('sTelemetryHeartbeatDate')?->getValue() ?? '')
                : SystemConfig::getValue('sTelemetryHeartbeatDate');
            if ($lastHeartbeat !== $today) {
                $heartbeatProps = self::heartbeatProperties($currentVersion);
                $acknowledged = $send !== null
                    ? $send('heartbeat', $heartbeatProps)
                    : self::sendNow('heartbeat', $heartbeatProps, $systemId);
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

    private static function isDatabaseAt(string $version): bool
    {
        try {
            return VersionUtils::getDBVersion() === $version;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Build a lifecycle event for an installation with uncovered version state. */
    public static function buildLifecycleEvent(string $level, string $systemId, string $coveredVersion, string $currentVersion, string $dbFromVersion = ''): ?array
    {
        if (self::installProfile() === 'test' || $systemId === '' || $coveredVersion === $currentVersion) {
            return null;
        }

        $properties = self::lifecycleProperties($currentVersion) + self::pluginProperties();
        $recordedFrom = $dbFromVersion !== '' && $dbFromVersion !== $currentVersion ? $dbFromVersion : '';
        if ($coveredVersion === '' && $recordedFrom === '') {
            $unconfiguredId = self::unconfiguredInstallId();
            if ($unconfiguredId !== null && $unconfiguredId !== $systemId) {
                $properties['unconfigured_id'] = $unconfiguredId;
            }

            return ['event' => 'install_observed', 'properties' => $properties + self::sizeProperties()];
        }

        $fromVersion = $recordedFrom !== '' ? $recordedFrom : $coveredVersion;

        return [
            'event' => 'upgrade_completed',
            'properties' => array_merge($properties, [
                'from_version' => $fromVersion,
                'to_version' => $currentVersion,
            ]),
        ];
    }

    /**
     * The destination-side upgrade_started event for an upgrade that arrived outside the
     * in-app path. Same event name and payload shape as captureUpgradeStarted(). Null when
     * the move is not to a newer version, or when an upgrade_started for the destination
     * version is already recorded (the in-app path records it before replacing the code,
     * and a destination-side emission records it here), so each upgrade reports one start.
     */
    public static function buildUpgradeStartedEvent(string $fromVersion, string $toVersion, string $startedVersion = ''): ?array
    {
        if (self::installProfile() === 'test' || $fromVersion === '' || $toVersion === ''
            || !version_compare($toVersion, $fromVersion, '>') || $startedVersion === $toVersion) {
            return null;
        }

        return [
            'event' => 'upgrade_started',
            'properties' => array_merge(self::lifecycleProperties($fromVersion), [
                'from_version' => $fromVersion,
                'to_version' => $toVersion,
            ]),
        ];
    }

    private static function upgradeStartedVersion(): string
    {
        try {
            $version = SystemConfig::isInitialized() ? SystemConfig::getValue('sTelemetryUpgradeStartedVersion') : '';

            return is_string($version) ? $version : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Record the version a database upgrade to $toVersion starts from, for the from_version of
     * upgrade_completed. Call it while holding the schema upgrade lock. A later request of the
     * same upgrade keeps the first source; an upgrade to another version replaces it.
     */
    public static function recordUpgradeSource(string $fromVersion, string $toVersion): void
    {
        if ($fromVersion === '' || $fromVersion === $toVersion) {
            return;
        }
        $current = self::storedUpgradeSource();
        if ($current !== null && self::decodeUpgradeSource($current)['to'] === $toVersion) {
            return;
        }
        $value = json_encode(['from' => $fromVersion, 'to' => $toVersion], JSON_THROW_ON_ERROR);
        // A lifecycle sync can retire the old row after the read above, so no updated row means insert.
        if ($current === null || ConfigQuery::create()->filterByName(self::UPGRADE_SOURCE_KEY)->update(['Value' => $value]) === 0) {
            (new Config())->setName(self::UPGRADE_SOURCE_KEY)->setValue($value)->save();
        }
    }

    /** The column, not the row object: a pooled row can predate another process's write. */
    private static function storedUpgradeSource(): ?string
    {
        $value = ConfigQuery::create()->filterByName(self::UPGRADE_SOURCE_KEY)->select('Value')->findOne();

        return $value === null ? null : (string) $value;
    }

    /**
     * The recorded upgrade source, read from the database rather than the SystemConfig cache,
     * which predates a record written later in the same request.
     *
     * @return array{from: string, to: string, raw: string}|null raw is the stored value, for retiring exactly it
     */
    private static function upgradeSource(): ?array
    {
        $value = self::storedUpgradeSource();

        return $value === null ? null : self::decodeUpgradeSource($value) + ['raw' => $value];
    }

    /** @return array{from: string, to: string} A value without a target matches no upgrade. */
    private static function decodeUpgradeSource(string $value): array
    {
        $decoded = json_decode($value, true);
        if (!is_array($decoded) || !is_string($decoded['from'] ?? null) || !is_string($decoded['to'] ?? null)) {
            return ['from' => '', 'to' => ''];
        }

        return ['from' => $decoded['from'], 'to' => $decoded['to']];
    }

    /** Only the value this sync read: an upgrade may have recorded a newer one since. */
    private static function retireUpgradeSource(string $observedValue): void
    {
        try {
            ConfigQuery::create()->filterByName(self::UPGRADE_SOURCE_KEY)->filterByValue($observedValue)->delete();
        } catch (\Throwable $e) {
            error_log('TelemetryService could not retire the upgrade source: ' . $e->getMessage());
        }
    }

    /** Record the destination version an upgrade_started was acknowledged for, so it is never emitted twice. */
    private static function recordUpgradeStartedVersion(string $toVersion): void
    {
        try {
            if (SystemConfig::isInitialized()) {
                SystemConfig::setValue('sTelemetryUpgradeStartedVersion', $toVersion);
            }
        } catch (\Throwable) {
            // Telemetry bookkeeping must never break bootstrap.
        }
    }

    /** Stands in for the day in a marker name: the old schema cannot store the start, and it is reported once. */
    private const string PENDING_START_MARKER_DATE = 'pending';

    /**
     * upgrade_started for a request that stops before the migration completes. Sent after the response, so an
     * unreachable collector never holds up the redirect or the error page; a failed send is retried by the next request.
     */
    public static function capturePendingUpgradeStarted(string $fromVersion, string $toVersion): void
    {
        try {
            $installId = self::installId();
            if ($installId === null || !self::canLogToday('upgrade_started|' . $toVersion, $installId, self::PENDING_START_MARKER_DATE)) {
                return;
            }
            $event = self::buildUpgradeStartedEvent($fromVersion, $toVersion, self::upgradeStartedVersion());
            if ($event === null) {
                return;
            }
            self::capture($event['event'], $event['properties'], $installId, static function () use ($toVersion, $installId): void {
                self::claimLogMarkerToday('upgrade_started|' . $toVersion, $installId, self::PENDING_START_MARKER_DATE);
                self::recordUpgradeStartedVersion($toVersion);
            }, false, 'upgrade_started:' . $toVersion);
        } catch (\Throwable) {
            // Telemetry must never stop an upgrade.
        }
    }

    /**
     * The wizard's first render; once per install, however often the page is reloaded.
     * Config is not loaded yet, so the shared payload cannot know the wizard's language.
     */
    public static function captureSetupStarted(string $renderedLocale): void
    {
        self::captureMilestone('setup_started', ['locale' => $renderedLocale]);
    }

    /**
     * Called once a request has built the schema into an empty database.
     * Every install method reports setup_completed, split by setup_method.
     */
    public static function captureSchemaInstalled(bool $installedByWizard): void
    {
        // Marks a new install, so the first-use milestones below never fire for an upgraded one.
        if (self::installProfile() !== 'test') {
            self::claimMilestone('new_install');
        }
        if (self::hasMilestone('start_fresh_pending')) {
            self::captureStartFreshCompleted();

            return;
        }
        $properties = ['setup_method' => self::setupMethod($installedByWizard)];
        $unconfiguredId = self::unconfiguredInstallId();
        if ($unconfiguredId !== null && $unconfiguredId !== self::installId()) {
            $properties['unconfigured_id'] = $unconfiguredId;
        }
        self::captureMilestone('setup_completed', $properties);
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
        $source = strtolower((string) (self::installSource() ?? ''));
        if (in_array($source, ['docker', 'podman'], true) || self::container() !== null) {
            return 'env';
        }

        return 'installer';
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

    public static function captureRestoreCompleted(bool $intoFreshInstall): void
    {
        self::captureMilestone('restore_completed', [
            'into_fresh_install' => $intoFreshInstall,
        ]);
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

    /** At most once per install: claimed only after PostHog acknowledges the send. */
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
                static function () use ($event): void {
                    self::claimMilestone($event);
                },
                false,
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
        $directory = self::environmentValue('CHURCHCRM_TELEMETRY_STATE_DIR');
        if ($directory === null || $directory === '') {
            $directory = dirname(__DIR__, 2) . '/Include';
        }

        return self::$milestonePath ?? rtrim($directory, '/') . '/TelemetryMilestones.php';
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
        ]), null, null, true);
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
            self::capture('upgrade_started', array_merge(self::lifecycleProperties($fromVersion), [
                'from_version' => $fromVersion,
                'to_version' => $toVersion,
            ]), null, static function () use ($toVersion): void {
                // Recorded only once PostHog acknowledges the send, so the first run of
                // the new code knows this start was already reported and does not
                // emit a second, destination-side upgrade_started for the same upgrade.
                self::recordUpgradeStartedVersion($toVersion);
            });
        } catch (\Throwable) {
            // Telemetry must never stop an upgrade.
        }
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
     * install that finally succeeds share one ID. Sent at every level, once per install, reason and UTC day,
     * so a church that retries a typo five times counts once.
     */
    public static function captureInstallFailure(string $reason, ?string $serverVersion = null, ?int $databaseErrorCode = null): void
    {
        $installId = self::installId();
        if ($installId === null) {
            return;
        }
        $reason = in_array($reason, self::INSTALL_FAILURE_REASONS, true) ? $reason : 'other';
        $markerKey = 'install_failed|' . $reason;
        $date = gmdate('Y-m-d');
        if (!self::canLogToday($markerKey, $installId, $date)) {
            return;
        }
        $properties = array_merge(self::lifecycleProperties(VersionUtils::getInstalledVersion()), [
            'failure_reason' => $reason,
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
        self::capture(
            'install_failed',
            $properties,
            $installId,
            static function () use ($markerKey, $installId, $date): void {
                self::claimLogMarkerToday($markerKey, $installId, $date);
            },
            false,
            'log:' . $date . ':' . $installId . ':' . $markerKey
        );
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
        $date = gmdate('Y-m-d');
        $scope = self::logScope($installId);
        if ($installId === null || !self::canLogToday($markerKey, null, $date, $scope)) {
            return;
        }
        self::capture(
            'requirements_failed',
            array_merge(self::lifecycleProperties(VersionUtils::getInstalledVersion()), [
                'failed_requirements' => $failedRequirements,
            ]),
            $installId,
            static function () use ($markerKey, $date, $scope): void {
                self::claimLogMarkerToday($markerKey, null, $date, $scope);
            },
            false,
            'log:' . $date . ':' . $scope . ':' . $markerKey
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
        $date = gmdate('Y-m-d');
        if ($installId === null || !self::canLogToday('install_gaps', $installId, $date)) {
            return;
        }
        self::capture(
            'install_gaps',
            array_merge(self::lifecycleProperties(VersionUtils::getInstalledVersion()), [
                'missing_files' => $missingFiles,
                'changed_files' => $changedFiles,
                'unmet_checks' => $unmetChecks,
            ]),
            $installId,
            static function () use ($installId, $date): void {
                self::claimLogMarkerToday('install_gaps', $installId, $date);
            },
            false,
            'log:' . $date . ':' . $installId . ':install_gaps'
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

    /** A failed upgrade is not a mismatch of its own: upgrade_failed reports it. */
    public const VERSION_MISMATCH_STATES = ['database_newer'];

    /**
     * Counts installations whose database and application versions are out of sync. Sent at every level, like
     * upgrade_failed, so the count is complete; each state and version pair is reported once per UTC day.
     */
    public static function captureVersionMismatch(string $dbVersion, string $state): void
    {
        $markerKey = 'version_mismatch|' . $state . '|' . $dbVersion;
        $date = gmdate('Y-m-d');
        $installId = self::installId();
        $scope = self::logScope($installId);
        if ($installId === null || !in_array($state, self::VERSION_MISMATCH_STATES, true)
            || !self::canLogToday($markerKey, null, $date, $scope)) {
            return;
        }
        self::capture(
            'version_mismatch',
            array_merge(self::lifecycleProperties(VersionUtils::getInstalledVersion()), [
                'db_version' => $dbVersion,
                'mismatch_state' => $state,
            ]),
            $installId,
            static function () use ($markerKey, $date, $scope): void {
                self::claimLogMarkerToday($markerKey, null, $date, $scope);
            },
            false,
            'log:' . $date . ':' . $scope . ':' . $markerKey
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
    public const UPGRADE_FAILURE_REASONS = ['files_not_replaced', 'no_upgrade_path', 'script_interrupted', 'sql_error'];

    /** Sent at every level so failed upgrades get fixed. */
    public static function captureUpgradeFailure(string $version, string $reason, ?string $upgradeScript = null, ?string $databaseError = null): void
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

        $installed = VersionUtils::getInstalledVersion();
        $properties = array_merge(self::lifecycleProperties($installed), [
            'from_version' => $fromVersion,
            // Before the files are replaced the installed version is still the old one.
            'to_version' => version_compare($version, $installed, '>') ? $version : $installed,
            'failure_reason' => $reason,
            'upgrade_version' => $version,
        ]);
        $script = self::sanitizeUpgradeScript($upgradeScript);
        if ($script !== null) {
            $properties['upgrade_script'] = $script;
        }
        if ($databaseError !== null) {
            $properties['database_error'] = self::sanitizeDatabaseError($databaseError);
        }

        self::capture(
            'upgrade_failed',
            $properties,
            null,
            static function () use ($dedupeKey): void {
                try {
                    SystemConfig::setValue('sTelemetryUpgradeFailureKey', $dedupeKey);
                } catch (\Throwable) {
                    // The upgrade may be failing because the configuration table is unusable.
                }
            },
            false,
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
        $date = gmdate('Y-m-d');
        $installId = self::installId();
        $scope = self::logScope($installId);
        if (!self::canLogToday($markerKey, null, $date, $scope)) {
            return;
        }

        $properties = array_merge(self::baseProperties(), [
            'level' => $record->level->name,
            'message' => $message,
            // Raw request paths and remote_ip can identify church records or users.
        ], $exception);

        if ($record->message === 'User lacks required role' && isset($record->context['role_name'])) {
            $properties['route_pattern'] = $record->context['route_pattern'] ?? null;
            $properties['required_role'] = $record->context['role_name'];
        }

        self::capture(
            'log_error',
            $properties,
            $installId ?? '',
            static function () use ($markerKey, $date, $scope): void {
                self::claimLogMarkerToday($markerKey, null, $date, $scope);
            },
            false,
            'log:' . $date . ':' . $scope . ':' . $markerKey
        );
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
        $date = gmdate('Y-m-d');
        $installId = self::installId();
        $scope = self::logScope($installId);
        if (!self::canLogToday($markerKey, null, $date, $scope)) {
            return;
        }

        // Sent inline: the deferred queue's own shutdown function may already have run.
        $sent = self::sendNow('fatal_error', array_merge(self::baseProperties(), [
            'error_type' => self::fatalErrorTypeName($error['type']),
            'message' => $message,
            'file' => $file,
            'line' => $error['line'],
        ]), $installId ?? '');
        if ($sent) {
            self::claimLogMarkerToday($markerKey, null, $date, $scope);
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
     * The installation ID scopes daily markers per install, so installs sharing one temp folder do not
     * suppress each other's events. Callers send the event under the same ID: a restore can change it mid-request.
     */
    private static function logScope(?string $installId): string
    {
        return ($installId ?? '') . '|' . self::installProfile() . '|' . (SystemConfig::isInitialized() ? self::getLevel() : '');
    }

    /**
     * Daily markers go to the server's temp folder, or to this install's cache folder when that cannot hold them.
     *
     * @return list<string>
     */
    private static function markerDirectories(): array
    {
        return [
            self::$logDedupeDirectory ??= sys_get_temp_dir() . '/churchcrm-telemetry',
            self::$fallbackMarkerDirectory ??= dirname(__DIR__, 2) . '/Include/cache/telemetry',
        ];
    }

    /** Creates a file to find out: a full disk or quota refuses new files in a folder that is_writable() accepts. */
    private static function isMarkerDirectoryUsable(string $directory): bool
    {
        if (!@is_dir($directory) && !@mkdir($directory, 0700, true) && !@is_dir($directory)) {
            return false;
        }
        $probe = $directory . '/probe-' . bin2hex(random_bytes(6));

        return @touch($probe) && @unlink($probe);
    }

    private static function logMarkerName(string $key, ?string $installId, ?string $date, ?string $scope): string
    {
        return sha1(($date ?? gmdate('Y-m-d')) . '|' . ($installId ?? $scope ?? self::logScope(self::installId())) . '|' . $key);
    }

    /** False when already sent today, or when no folder could record it: an unrecorded event would repeat on every request. */
    private static function canLogToday(string $key, ?string $installId = null, ?string $date = null, ?string $scope = null): bool
    {
        return !self::isMarkerRecorded($key, $installId, $date, $scope)
            && array_any(self::markerDirectories(), self::isMarkerDirectoryUsable(...));
    }

    private static function isMarkerRecorded(string $key, ?string $installId = null, ?string $date = null, ?string $scope = null): bool
    {
        $marker = self::logMarkerName($key, $installId, $date, $scope);

        return array_any(self::markerDirectories(), static fn (string $directory): bool => @file_exists($directory . '/' . $marker));
    }

    private static function forgetMarker(string $key, string $installId, string $date): void
    {
        foreach (self::markerDirectories() as $directory) {
            @unlink($directory . '/' . self::logMarkerName($key, $installId, $date, null));
        }
    }

    private static function claimLogMarkerToday(string $key, ?string $installId = null, ?string $date = null, ?string $scope = null): void
    {
        $marker = self::logMarkerName($key, $installId, $date, $scope);
        foreach (self::markerDirectories() as $directory) {
            if (!self::isMarkerDirectoryUsable($directory) || !@touch($directory . '/' . $marker)) {
                continue;
            }
            if ($directory === self::$fallbackMarkerDirectory) {
                // Nothing else empties this folder, unlike the server's temp folder.
                foreach (glob($directory . '/*') ?: [] as $old) {
                    if (@filemtime($old) < time() - 2 * 86400) {
                        @unlink($old);
                    }
                }
            }

            return;
        }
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
     * Size of the church, as buckets only. Cached per install and UTC day so
     * failed heartbeat retries never re-query both tables.
     *
     * @return array{people_bucket?:string,families_bucket?:string}
     */
    private static function sizeProperties(): array
    {
        $properties = [];
        foreach (['people_bucket' => PersonQuery::class, 'families_bucket' => FamilyQuery::class] as $property => $queryClass) {
            $bucket = self::querySizeBucket($property, $queryClass);
            if ($bucket !== null) {
                $properties[$property] = $bucket;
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

    /**
     * A table's size bucket via Propel ORM, cached per install and UTC day.
     * Returns null when the cache cannot be written (avoids recounting on every
     * failed heartbeat retry) or when the count cannot be read (mid-setup, DB down).
     *
     * @param class-string<PersonQuery|FamilyQuery> $queryClass
     */
    private static function querySizeBucket(string $key, string $queryClass): ?string
    {
        $validBuckets = ['0', '1-50', '51-200', '201-500', '501-1000', '1001-5000', '5000+'];
        $cacheFile = self::sizeBucketCachePath($key, gmdate('Y-m-d'));
        if ($cacheFile === null) {
            return null;
        }
        // Atomically reserve this install+day+key slot before counting.
        // If it already exists (including an empty file after a failed write),
        // never re-query so failed heartbeat retries stay bounded to once per day.
        $handle = @fopen($cacheFile, 'x');
        if ($handle === false) {
            if (!is_file($cacheFile)) {
                return null;
            }
            $contents = @file_get_contents($cacheFile, false, null, 0, 17);
            $cached = is_string($contents) && strlen($contents) <= 16 ? trim($contents) : '';

            return in_array($cached, $validBuckets, true) ? $cached : null;
        }

        try {
            $bucket = self::sizeBucketFromCount((int) $queryClass::create()->count(Propel::getConnection()));
            @fwrite($handle, $bucket);

            return $bucket;
        } catch (\Throwable) {
            return null;
        } finally {
            fclose($handle);
        }
    }

    private static function sizeBucketCachePath(string $key, string $date): ?string
    {
        $directory = self::$logDedupeDirectory ??= sys_get_temp_dir() . '/churchcrm-telemetry';
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            return null;
        }
        if (!is_writable($directory)) {
            return null;
        }
        $scope = (self::installId() ?? self::installProfile()) . '|' . $date . '|' . $key;

        return $directory . '/size-' . sha1($scope);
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
            'os_family'   => explode(' ', (string) php_uname('s'), 2)[0],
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
     */
    private static function capture(
        string $event,
        array $properties,
        ?string $distinctId = null,
        ?callable $onAck = null,
        bool $isPageView = false,
        ?string $claimKey = null
    ): bool {
        if (in_array(self::installProfile(), ['test'], true)) {
            return true;
        }

        $distinctId ??= self::installId() ?? '';
        if ($distinctId === '') {
            return false;
        }

        if ($claimKey !== null) {
            if (isset(self::$inFlightClaims[$claimKey])) {
                return true;
            }
            self::$inFlightClaims[$claimKey] = true;
        }

        self::deferTelemetry(static function () use ($event, $properties, $distinctId, $onAck, $isPageView, $claimKey): void {
            try {
                if (self::sendNow($event, $properties, $distinctId, $isPageView) && $onAck !== null) {
                    $onAck();
                }
            } finally {
                if ($claimKey !== null) {
                    unset(self::$inFlightClaims[$claimKey]);
                }
            }
        });

        return true;
    }

    /**
     * @param array<string, mixed> $properties
     */
    private static function sendNow(
        string $event,
        array $properties,
        ?string $distinctId = null,
        bool $isPageView = false
    ): bool {
        if (in_array(self::installProfile(), ['test'], true)) {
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
            $ch = curl_init(self::POSTHOG_CAPTURE_ENDPOINT . '?ip=0'); // ip=0: PostHog must not store this server's address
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
