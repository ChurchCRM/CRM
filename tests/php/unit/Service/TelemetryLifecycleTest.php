<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\ConfigItem;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Logging\PostHogLogHandler;
use ChurchCRM\Plugin\ApprovedPluginRegistry;
use ChurchCRM\Utils\VersionUtils;
use Monolog\Level;
use Monolog\LogRecord;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\PdoConnection;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

function curl_init(string $url): object { return new \stdClass(); }
function curl_setopt_array(object $handle, array $options): bool
{
    $GLOBALS['lifecyclePayloads'][] = json_decode($options[CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR);
    return true;
}
function curl_exec(object $handle): string { return 'Ok'; }
function curl_getinfo(object $handle, int $option): int { return 200; }

putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
putenv('PHP_TEST_DISPOSABLE_DB');
(new \ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
// Running these tests inside Docker or Podman adds the container property.
$containerKey = (new \ReflectionMethod(TelemetryService::class, 'container'))->invoke(null) === null ? [] : ['container'];
$_SESSION = [];
$registryCache = new \ReflectionProperty(ApprovedPluginRegistry::class, 'cache');
$registryCache->setValue(null, []);
SystemURLs::init('', [], APP_ROOT);
SystemConfig::init();
Assert::same('default', TelemetryService::getLevel());
Assert::same(['default', 'full'], array_map(
    static fn (string $choice): string => substr($choice, strrpos($choice, ':') + 1),
    SystemConfig::getTelemetryLevelChoices()['Choices']
));

$connection = new class extends PdoConnection {
    public function __construct() {}
    public function getAttribute(int $attribute): string { return '5.5.5-10.11.12-MariaDB-private-host'; }
    public function prepare(string $statement, array $driverOptions = [])
    {
        throw new \RuntimeException('Database unavailable');
    }
};
$container = Propel::getServiceContainer();
$container->setDefaultDatasource('telemetry');
$container->setAdapterClass('telemetry', 'mysql');
$container->setConnection('telemetry', $connection);
Assert::same('5.5.5-10.11.12-MariaDB-private-host', Propel::getConnection()->getAttribute(\PDO::ATTR_SERVER_VERSION));

Assert::same(['database_engine' => 'mariadb', 'database_version' => '10.11'], TelemetryService::databaseProperties('5.5.5-10.11.12-MariaDB-private-host'));
Assert::same(['database_engine' => 'mysql', 'database_version' => '8.4'], TelemetryService::databaseProperties('8.4.5-private-host'));
Assert::same([], TelemetryService::databaseProperties('private-host'));

$value = static fn (string $value): object => new class($value) {
    public function __construct(private string $value) {}
    public function getValue(): string { return $this->value; }
    public function setValue(string $value): void { $this->value = $value; }
    public function getType(): string { return 'internal'; }
};
$configs = new \ReflectionProperty(SystemConfig::class, 'configs');
$capture = new \ReflectionMethod(TelemetryService::class, 'capture');
$handler = new PostHogLogHandler();
foreach (['production', 'demo', 'test'] as $profile) {
    foreach (['none', 'install', 'errors', 'warnings', 'full'] as $level) {
        $configs->setValue(null, [
            'sTelemetryLevel' => $value($level),
            'sInstallDataProfile' => $value($profile),
            'sSystemID' => $value('church-guid'),
            'sTelemetryLifecycleVersion' => $value('7.8.2'),
            'sChurchCountry' => $value('US'),
            'sLanguage' => $value('en_US'),
            'sTimeZone' => $value('Asia/Kathmandu'),
        ]);
        $GLOBALS['lifecyclePayloads'] = [];
        $normalized = $level === 'full' ? 'full' : 'default';
        Assert::same($normalized, TelemetryService::getLevel());
        foreach (['', '7.8.2'] as $covered) {
            $event = TelemetryService::buildLifecycleEvent($normalized, 'church-guid', $covered, '7.8.4');
            if ($event !== null) {
                $capture->invoke(null, $event['event'], $event['properties']);
            }
        }
        TelemetryService::captureUpgradeFailure('7.8.4', 'PrivateException');
        $expected = $profile === 'test' ? 0 : 3;
        Assert::count($expected, $GLOBALS['lifecyclePayloads']);
        foreach ($GLOBALS['lifecyclePayloads'] as $payload) {
            Assert::same('church-guid', $payload['distinct_id']);
            $properties = $payload['properties'];
            $keys = ['$lib', '$geoip_disable', 'crm_version', 'install_profile', 'locale', 'timezone', 'php_version', 'memory_limit_mb', 'os_family', 'install_path_type', 'telemetry_level', 'church_country', ...$containerKey, 'database_engine', 'database_version'];
            if ($payload['event'] !== 'upgrade_failed') {
                array_push($keys, 'plugins_installed', 'plugins_active', 'plugins_custom_count');
            }
            if ($payload['event'] === 'install_observed') {
                $keys[] = 'unconfigured_id';
                Assert::match('install-%h%', $properties['unconfigured_id']);
            } else {
                array_push($keys, 'from_version', 'to_version');
                Assert::same('7.8.2', $properties['from_version']);
                Assert::same($properties['crm_version'], $properties['to_version']);
            }
            if ($payload['event'] === 'upgrade_failed') {
                $keys[] = 'failure_reason';
                $keys[] = 'upgrade_version';
                Assert::same('other', $properties['failure_reason']);
                Assert::same('7.8.4', $properties['upgrade_version']);
                Assert::false(array_key_exists('error_detail', $properties));
                Assert::false(array_key_exists('upgrade_script', $properties));
            }
            $keys[] = '$process_person_profile';
            Assert::same($keys, array_keys($properties));
            Assert::true($properties['$geoip_disable']);
            Assert::false($properties['$process_person_profile']);
            Assert::same('US', $properties['church_country']);
            Assert::same('Asia/Kathmandu', $properties['timezone']);
            Assert::same($profile, $properties['install_profile']);
            Assert::same($payload['event'] === 'upgrade_failed' ? VersionUtils::getInstalledVersion() : '7.8.4', $properties['crm_version']);
            Assert::same('mariadb', $properties['database_engine']);
            Assert::same('10.11', $properties['database_version']);
            Assert::same(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $properties['php_version']);
        }

        $GLOBALS['lifecyclePayloads'] = [];
        (new \ReflectionProperty(\ChurchCRM\Service\TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));
        TelemetryService::capturePageView('/people/person');
        $handler->handle(new LogRecord(new \DateTimeImmutable(), 'app', Level::Warning, 'Warning'));
        $handler->handle(new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Error'));
        TelemetryService::captureLogEvent(new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Direct error'));
        $events = $profile === 'test'
            ? [] : ($level === 'full' ? ['page_view', 'log_error', 'log_error', 'log_error'] : ['log_error', 'log_error', 'log_error']);
        Assert::same($events, array_column($GLOBALS['lifecyclePayloads'], 'event'));
        if (in_array('page_view', $events, true)) {
            Assert::same('Asia/Kathmandu', $GLOBALS['lifecyclePayloads'][0]['properties']['timezone']);
        }
        TelemetryService::captureLogEvent(new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Direct error'));
        Assert::same($events, array_column($GLOBALS['lifecyclePayloads'], 'event'));
        $handler->handle(new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Database upgrade failed: x', ['telemetry' => false]));
        Assert::same($events, array_column($GLOBALS['lifecyclePayloads'], 'event'));
    }
}

$mutable = static fn (string $v): object => new class($v) {
    public function __construct(private string $v) {}
    public function getValue(): string { return $this->v; }
    public function setValue(string $v): void { $this->v = $v; }
    public function getType(): string { return 'internal'; }
};
$configs->setValue(null, [
    'sTelemetryLevel' => $mutable('default'),
    'sLanguage' => $mutable('en_US'),
    'sInstallDataProfile' => $mutable('production'),
    'sSystemID' => $mutable('church-guid'),
    'sTelemetryLifecycleVersion' => $mutable('7.8.2'),
    'sTelemetryUpgradeFailureKey' => $mutable(''),
]);
$GLOBALS['lifecyclePayloads'] = [];
TelemetryService::captureUpgradeFailure('7.8.4', 'no_upgrade_path');
TelemetryService::captureUpgradeFailure('7.8.4', 'no_upgrade_path');
TelemetryService::captureUpgradeFailure('7.8.4', 'Some free text from an exception');
Assert::same(['no_upgrade_path', 'other'], array_column(array_column($GLOBALS['lifecyclePayloads'], 'properties'), 'failure_reason'));

$GLOBALS['lifecyclePayloads'] = [];
TelemetryService::captureUpgradeFailure('7.8.4', 'sql_error', 'mysql/upgrade/7.8.4.sql', "Duplicate entry 'secret@example.org' for key 'person.email'");
TelemetryService::captureUpgradeFailure('7.8.4', 'script_interrupted');
Assert::same(['upgrade_failed', 'upgrade_failed'], array_column($GLOBALS['lifecyclePayloads'], 'event'));
Assert::same(['sql_error', 'script_interrupted'], array_column(array_column($GLOBALS['lifecyclePayloads'], 'properties'), 'failure_reason'));
Assert::same('7.8.4', $GLOBALS['lifecyclePayloads'][0]['properties']['upgrade_version']);
Assert::false(array_key_exists('error_detail', $GLOBALS['lifecyclePayloads'][0]['properties']));
Assert::same('mysql/upgrade/7.8.4.sql', $GLOBALS['lifecyclePayloads'][0]['properties']['upgrade_script']);
Assert::same('Duplicate entry [redacted]', $GLOBALS['lifecyclePayloads'][0]['properties']['database_error']);
Assert::false(array_key_exists('database_error', $GLOBALS['lifecyclePayloads'][1]['properties']));

(new \ReflectionProperty(\ChurchCRM\Service\TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));
$GLOBALS['lifecyclePayloads'] = [];
TelemetryService::captureInstallFailure('schema_import_failed');
TelemetryService::captureInstallFailure('SQLSTATE[42000] church data');
Assert::same(['install_failed', 'install_failed'], array_column($GLOBALS['lifecyclePayloads'], 'event'));
Assert::same(['schema_import_failed', 'other'], array_column(array_column($GLOBALS['lifecyclePayloads'], 'properties'), 'failure_reason'));
Assert::same('church-guid', $GLOBALS['lifecyclePayloads'][0]['distinct_id']);
Assert::same($GLOBALS['lifecyclePayloads'][0]['distinct_id'], $GLOBALS['lifecyclePayloads'][1]['distinct_id']);
Assert::false(array_key_exists('database_error', $GLOBALS['lifecyclePayloads'][0]['properties']));

$configs->setValue(null, ['sTelemetryLevel' => $value('none'), 'sInstallDataProfile' => $value('production'), 'sLanguage' => $value('en_US')]);
(new \ReflectionProperty(\ChurchCRM\Service\TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));
$GLOBALS['lifecyclePayloads'] = [];
TelemetryService::captureInstallFailure('schema_import_failed');
Assert::same('church-guid', $GLOBALS['lifecyclePayloads'][0]['distinct_id']);

// With the fake connection live, base properties carry its database identity.
// baseProperties() reads sLanguage, so give it a complete config map first.
$configs->setValue(null, [
    'sTelemetryLevel' => $value('install'),
    'sInstallDataProfile' => $value('production'),
    'sSystemID' => $value('church-guid'),
    'sTelemetryLifecycleVersion' => $value('7.8.2'),
    'sChurchCountry' => $value('US'),
    'sLanguage' => $value('en_US'),
]);
$baseProperties = new \ReflectionMethod(TelemetryService::class, 'baseProperties');
$base = $baseProperties->invoke(null);
Assert::same('mariadb', $base['database_engine']);
Assert::same('10.11', $base['database_version']);
Assert::same(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $base['php_version']);

// A caller-supplied server version wins over the connection's own version.
(new \ReflectionProperty(\ChurchCRM\Service\TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));
$GLOBALS['lifecyclePayloads'] = [];
TelemetryService::captureInstallFailure('other', '8.4.5-private-host');
Assert::same('mysql', $GLOBALS['lifecyclePayloads'][0]['properties']['database_engine']);
Assert::same('8.4', $GLOBALS['lifecyclePayloads'][0]['properties']['database_version']);
Assert::same(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $GLOBALS['lifecyclePayloads'][0]['properties']['php_version']);

$configs->setValue(null, ['sTelemetryLevel' => $value('default'), 'sInstallDataProfile' => $value('production'), 'sLanguage' => $value('en_US')]);
$GLOBALS['lifecyclePayloads'] = [];
TelemetryService::captureSetupChecksBypassed([]);
TelemetryService::captureSetupChecksBypassed(['credential@example.org', ['release-check'], true]);
Assert::same([], $GLOBALS['lifecyclePayloads']);

// The setup page reports checks by fixed id; telemetry sends the fixed English name.
$filesystemCheck = 'images-family-writable';
TelemetryService::captureSetupChecksBypassed([$filesystemCheck]);
Assert::same(['setup_checks_bypassed'], array_column($GLOBALS['lifecyclePayloads'], 'event'));
Assert::same(['Images/Family folder is writeable'], $GLOBALS['lifecyclePayloads'][0]['properties']['failed_checks']);

$GLOBALS['lifecyclePayloads'] = [];
TelemetryService::captureSetupChecksBypassed([$filesystemCheck, 'release-check', 'release-check', 'private/changed.php']);
Assert::same(['setup_checks_bypassed'], array_column($GLOBALS['lifecyclePayloads'], 'event'));
Assert::same(['Images/Family folder is writeable', 'Release check'], $GLOBALS['lifecyclePayloads'][0]['properties']['failed_checks']);

$_SERVER['HTTP_HOST'] = 'stmarys.example.org:8080';
Assert::same(
    'Failed [url] on [host] in [path]/Include/x.php from [ip]',
    TelemetryService::scrubHostDetails('Failed https://stmarys.example.org/cms/v2?id=5 on stmarys.example.org in ' . SystemURLs::getDocumentRoot() . '/Include/x.php from 10.1.2.3'),
);
unset($_SERVER['HTTP_HOST']);

$configs->setValue(null, [
    'sTelemetryLevel' => $value('install'),
    'sTelemetryAskedVersion' => $value(''),
    'sInstallDataProfile' => $value('test'),
]);
$app = \Slim\Factory\AppFactory::create();
require APP_ROOT . '/admin/routes/api/system/telemetry-consent.php';
foreach (['install', 'errors', 'full', 'none'] as $choice) {
    $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/api/system/telemetry-consent');
    $request->getBody()->write(json_encode(['level' => $choice], JSON_THROW_ON_ERROR));
    $response = $app->handle($request);
    Assert::same(200, $response->getStatusCode());
    Assert::same($choice === 'full' ? 'full' : 'default', SystemConfig::getValue('sTelemetryLevel'));
    Assert::same(VersionUtils::getInstalledVersion(), SystemConfig::getValue('sTelemetryAskedVersion'));
}
$sent = 0;
TelemetryService::syncLifecycle(static function () use (&$sent): bool { $sent++; return true; });
Assert::same(0, $sent);

putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY=1');
$demoConfig = json_decode(file_get_contents(APP_ROOT . '/admin/demo/config.json'), true, 512, JSON_THROW_ON_ERROR);
$demoSettings = [];
foreach (array_unique(array_merge(array_keys($demoConfig), ['sInstallDataProfile', 'sTelemetryLevel', 'bEnabledSundaySchool', 'bEnabledFinance', 'bEnabledEvents', 'bEnabledFundraiser', 'bPortalShowVolunteer', 'sLogLevel'])) as $key) {
    $demoSettings[$key] = $value('');
}
$configs->setValue(null, $demoSettings);
$demoImport = new \ReflectionMethod(DemoDataService::class, 'importSystemConfig');
$demoService = new DemoDataService();
$demoImport->invoke($demoService);
Assert::same('full', SystemConfig::getValue('sTelemetryLevel'));
SystemConfig::setValue('sInstallDataProfile', 'demo');
Assert::same('test', TelemetryService::installProfile());
putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
Assert::same('demo', TelemetryService::installProfile());

$fixtureRoot = sys_get_temp_dir() . '/crm-telemetry-plugins-' . bin2hex(random_bytes(6));
$pluginDirs = [];
register_shutdown_function(static function () use ($fixtureRoot, &$pluginDirs): void {
    foreach ($pluginDirs as $dir) {
        unlink($dir . '/plugin.json');
        rmdir($dir);
    }
    rmdir($fixtureRoot . '/plugins/community');
    rmdir($fixtureRoot . '/plugins');
    rmdir($fixtureRoot);
});

SystemURLs::init('', [], $fixtureRoot);
$registry = [];
$pluginConfigs = [
    'sTelemetryLevel' => $value('full'),
    'sLanguage' => $value('en_US'),
    'sSystemID' => $value('church-guid'),
];
$writePlugin = static function (string $id) use ($fixtureRoot, &$pluginDirs): void {
    $dir = $fixtureRoot . '/plugins/community/' . $id;
    mkdir($dir, 0700, true);
    file_put_contents($dir . '/plugin.json', json_encode([
        'id' => $id,
        'name' => 'private-plugin-display-name',
        'mainClass' => 'ExamplePlugin',
        'settings' => ['private-setting-key' => ['type' => 'password']],
    ], JSON_THROW_ON_ERROR));
    $pluginDirs[] = $dir;
};
foreach (['approved-enabled', 'approved-disabled', 'custom-private-id'] as $id) {
    $writePlugin($id);
    if ($id !== 'custom-private-id') {
        $registry[$id] = ['id' => $id];
    }
    $pluginConfigs["plugin.$id.enabled"] = new ConfigItem("plugin.$id.enabled", 'boolean', $id === 'approved-disabled' ? '0' : '1');
}
$pluginConfigs['plugin.approved-enabled.private-setting-key'] = $value('private-setting-value');
$configs->setValue(null, $pluginConfigs);
$registryCache->setValue(null, $registry);

$GLOBALS['lifecyclePayloads'] = [];
$event = TelemetryService::buildLifecycleEvent('default', 'church-guid', '', '7.9.0');
$capture->invoke(null, $event['event'], $event['properties']);
TelemetryService::capturePageView('/people/person');
[$lifecyclePayload, $pageViewPayload] = $GLOBALS['lifecyclePayloads'];
Assert::same('install_observed', $lifecyclePayload['event']);
$installed = $lifecyclePayload['properties']['plugins_installed'];
sort($installed);
Assert::same(['approved-disabled', 'approved-enabled'], $installed);
Assert::same(['approved-enabled'], $lifecyclePayload['properties']['plugins_active']);
Assert::same(1, $lifecyclePayload['properties']['plugins_custom_count']);
$serialized = json_encode($lifecyclePayload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
foreach (['custom-private-id', 'private-plugin-display-name', 'private-setting-key', 'private-setting-value', $fixtureRoot] as $privateValue) {
    Assert::notContains($privateValue, $serialized);
}
Assert::same('page_view', $pageViewPayload['event']);
foreach (['plugins_installed', 'plugins_active', 'plugins_custom_count'] as $key) {
    Assert::false(array_key_exists($key, $pageViewPayload['properties']));
}

for ($index = 0; $index < 101; $index++) {
    $id = "approved-extra-$index";
    $writePlugin($id);
    $registry[$id] = ['id' => $id];
    $pluginConfigs["plugin.$id.enabled"] = new ConfigItem("plugin.$id.enabled", 'boolean', '1');
}
$configs->setValue(null, $pluginConfigs);
$registryCache->setValue(null, $registry);
$properties = TelemetryService::buildLifecycleEvent('default', 'church-guid', '7.8.4', '7.9.0')['properties'];
Assert::count(100, $properties['plugins_installed']);
Assert::same([], array_diff($properties['plugins_active'], $properties['plugins_installed']));
Assert::same(1, $properties['plugins_custom_count']);

// When the approved registry cannot be loaded, omit registry-derived plugin properties
// rather than reporting every installed plugin as custom.
$registryFile = $fixtureRoot . '/registry.json';
file_put_contents($registryFile, 'not-valid-json');
putenv('CHURCHCRM_PLUGIN_FIXTURES=' . $fixtureRoot);
\ChurchCRM\Utils\InstallCache::forget('plugin-registry');
ApprovedPluginRegistry::reset();

$unavailableProps = TelemetryService::buildLifecycleEvent('default', 'church-guid', '7.8.4', '7.9.0')['properties'];
Assert::false(ApprovedPluginRegistry::isAvailable());
foreach (['plugins_installed', 'plugins_active', 'plugins_custom_count'] as $key) {
    Assert::false(array_key_exists($key, $unavailableProps));
}

// A genuinely empty approved registry is still distinct from a failed fetch.
file_put_contents($registryFile, json_encode(['plugins' => []], JSON_THROW_ON_ERROR));
\ChurchCRM\Utils\InstallCache::forget('plugin-registry');
ApprovedPluginRegistry::reset();

$emptyRegistryProps = TelemetryService::buildLifecycleEvent('default', 'church-guid', '7.8.4', '7.9.0')['properties'];
Assert::true(ApprovedPluginRegistry::isAvailable());
Assert::same([], $emptyRegistryProps['plugins_installed']);
Assert::same([], $emptyRegistryProps['plugins_active']);
Assert::same(count($pluginDirs), $emptyRegistryProps['plugins_custom_count']);

@unlink($registryFile);
\ChurchCRM\Utils\InstallCache::forget('plugin-registry');
@rmdir($fixtureRoot . '/Include/cache');
@rmdir($fixtureRoot . '/Include');
putenv('CHURCHCRM_PLUGIN_FIXTURES');

// upgrade_completed prefers the recorded pre-upgrade DB version when it differs from the lifecycle marker.
$preferDbFrom = TelemetryService::buildLifecycleEvent('default', 'church-guid', '7.5.0', '7.9.0', '7.8.4');
Assert::same('upgrade_completed', $preferDbFrom['event']);
Assert::same('7.8.4', $preferDbFrom['properties']['from_version']);

// Falls back to the lifecycle marker when the DB version is empty or already equals the current version.
$emptyDbFrom = TelemetryService::buildLifecycleEvent('default', 'church-guid', '7.5.0', '7.9.0', '');
Assert::same('7.5.0', $emptyDbFrom['properties']['from_version']);

$sameDbFrom = TelemetryService::buildLifecycleEvent('default', 'church-guid', '7.5.0', '7.9.0', '7.9.0');
Assert::same('7.5.0', $sameDbFrom['properties']['from_version']);

// A destination-side upgrade_started precedes upgrade_completed when the upgrade arrived
// outside the in-app path, and the started marker records it so it is emitted only once.
$destinationStarted = TelemetryService::buildUpgradeStartedEvent('7.8.4', '7.9.0');
Assert::same('upgrade_started', $destinationStarted['event']);
Assert::same('7.8.4', $destinationStarted['properties']['from_version']);
Assert::same('7.9.0', $destinationStarted['properties']['to_version']);
Assert::same('7.8.4', $destinationStarted['properties']['crm_version']);
Assert::null(TelemetryService::buildUpgradeStartedEvent('7.9.0', '7.9.0'));
Assert::null(TelemetryService::buildUpgradeStartedEvent('7.9.0', '7.8.4'));
Assert::null(TelemetryService::buildUpgradeStartedEvent('', '7.9.0'));
Assert::null(TelemetryService::buildUpgradeStartedEvent('7.8.4', '7.9.0', '7.9.0'));

// An install with no lifecycle marker that recorded its pre-upgrade version is an upgrade, not a new install.
$markerless = TelemetryService::buildLifecycleEvent('default', 'church-guid', '', '7.9.0', '7.8.4');
Assert::same('upgrade_completed', $markerless['event']);
Assert::same('7.8.4', $markerless['properties']['from_version']);
Assert::same('install_observed', TelemetryService::buildLifecycleEvent('default', 'church-guid', '', '7.9.0', '7.9.0')['event']);

$sqlite = new PdoConnection('sqlite::memory:');
$sqlite->exec('CREATE TABLE config_cfg (cfg_name TEXT, cfg_value TEXT)');
$sqlite->exec('CREATE TABLE version_ver (ver_ID INTEGER, ver_version TEXT)');
$sqlite->exec("INSERT INTO version_ver VALUES (1, '" . VersionUtils::getInstalledVersion() . "')");
$container->setDefaultDatasource('default');
$container->setAdapterClass('default', 'sqlite');
$container->setConnection('default', new ConnectionWrapper($sqlite));
require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';

// syncLifecycle reports an upgrade from the lifecycle marker and records its start.
$configs->setValue(null, [
    'sLanguage' => $value('en_US'),
    'sSystemID' => $value('church-guid'),
    'sInstallDataProfile' => $value(''),
    'sTelemetryLevel' => $value('default'),
    'sTelemetryLifecycleVersion' => $value('7.5.0'),
    'sTelemetryUpgradeStartedVersion' => $value(''),
    'sTelemetryHeartbeatDate' => $value(gmdate('Y-m-d')),
]);
$capturedEvents = [];
TelemetryService::syncLifecycle(static function (string $event, array $properties) use (&$capturedEvents): bool {
    $capturedEvents[] = ['event' => $event, 'properties' => $properties];
    return true;
});
Assert::same(2, count($capturedEvents));
Assert::same('upgrade_started', $capturedEvents[0]['event']);
Assert::same('7.5.0', $capturedEvents[0]['properties']['from_version']);
Assert::same(VersionUtils::getInstalledVersion(), $capturedEvents[0]['properties']['to_version']);
Assert::same('upgrade_completed', $capturedEvents[1]['event']);
Assert::same('7.5.0', $capturedEvents[1]['properties']['from_version']);
Assert::same('', SystemConfig::getValue('sTelemetryUpgradeStartedVersion'));

// A second sync for the same version emits nothing: the lifecycle marker covers the
// completion and its start.
$capturedEvents = [];
TelemetryService::syncLifecycle(static function (string $event, array $properties) use (&$capturedEvents): bool {
    $capturedEvents[] = ['event' => $event, 'properties' => $properties];
    return true;
});
Assert::same([], $capturedEvents);
