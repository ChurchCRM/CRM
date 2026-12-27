<?php

declare(strict_types=1);

use ChurchCRM\dto\ConfigItem;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\TelemetryService;
use ChurchCRM\Utils\SQLImportException;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\PdoConnection;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::same('test', TelemetryService::installProfile());
putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
(new ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
Assert::same('https://us.i.posthog.com/i/v0/e/', TelemetryService::POSTHOG_CAPTURE_ENDPOINT);
$acknowledgement = new ReflectionMethod(TelemetryService::class, 'receivedCaptureAcknowledgement');
Assert::true($acknowledgement->invoke(null, 'Ok', 200));
Assert::false($acknowledgement->invoke(null, 'Invalid', 400));
Assert::false($acknowledgement->invoke(null, false, 0));
$errorSanitizer = new ReflectionMethod(TelemetryService::class, 'sanitizeDatabaseError');
Assert::same('Duplicate entry [redacted]', $errorSanitizer->invoke(null, "Duplicate entry 'private-value' for key 'member_email'"));
Assert::same('Duplicate entry [redacted]', $errorSanitizer->invoke(null, "Duplicate entry 'O'Connor-212-555-0199' for key 'person.contact'"));
$sqlFailure = new SQLImportException('INSERT INTO private_table VALUES (1)', 'Duplicate entry \'private-value\' for key \'member_email\'');
Assert::same("Duplicate entry 'private-value' for key 'member_email'", $sqlFailure->getDatabaseError());

$configs = new ReflectionProperty(SystemConfig::class, 'configs');
$configs->setValue(null, [
    'sLanguage' => new class {
        public function getValue(): string { return 'en_US'; }
    },
]);

// Running these tests inside Docker or Podman adds the container property.
$container = (new ReflectionMethod(TelemetryService::class, 'container'))->invoke(null);
$containerKey = $container === null ? [] : ['container'];

$firstSync = TelemetryService::buildLifecycleEvent(TelemetryService::LEVEL_DEFAULT, 'install-id', '', '7.8.3');
Assert::same('install_observed', $firstSync['event']);
Assert::same('production', $firstSync['properties']['install_profile']);
Assert::same(['$lib', '$geoip_disable', 'crm_version', 'install_profile', 'locale', 'timezone', 'php_version', 'memory_limit_mb', 'os_family', 'install_path_type', 'telemetry_level', ...$containerKey, 'unconfigured_id'], array_keys($firstSync['properties']));
Assert::match('install-%h%', $firstSync['properties']['unconfigured_id']);
Assert::same($container, $firstSync['properties']['container'] ?? null);
$configs->setValue(null, array_merge($configs->getValue(), [
    'sSetupLocale' => new ConfigItem('sSetupLocale', 'text', 'es_MX'),
]));
$localizedInstall = TelemetryService::buildLifecycleEvent(TelemetryService::LEVEL_DEFAULT, 'install-id', '', '7.8.3');
Assert::same('install_observed', $localizedInstall['event']);
Assert::same('es_MX', $localizedInstall['properties']['setup_locale']);
Assert::same('en_US', $localizedInstall['properties']['locale']);
Assert::same(date_default_timezone_get(), $firstSync['properties']['timezone']);
Assert::same(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $firstSync['properties']['php_version']);
$normalizeRoute = new ReflectionMethod(TelemetryService::class, 'normalizePageRoute');
Assert::same('/people/person', $normalizeRoute->invoke(null, '/churchcrm/people/person?personId=42#tab', '/churchcrm'));
Assert::same('/people/person', $normalizeRoute->invoke(null, '/people/person?personId=42#tab', ''));
$pluginRoot = useFixturePluginRegistry(['alpha-plugin'], ['alpha-plugin']);
SystemURLs::init('/churchcrm', [], $pluginRoot);
$subdirectoryEvent = TelemetryService::buildLifecycleEvent(TelemetryService::LEVEL_DEFAULT, 'install-id', '', '7.8.3');
Assert::same('subdirectory', $subdirectoryEvent['properties']['install_path_type']);
SystemURLs::init('', [], $pluginRoot);
$rootEvent = TelemetryService::buildLifecycleEvent(TelemetryService::LEVEL_DEFAULT, 'install-id', '', '7.8.3');
Assert::same('root', $rootEvent['properties']['install_path_type']);

// No Propel connection is configured in this process: base properties must
// still carry the PHP version and omit the database properties cleanly.
$baseProperties = new ReflectionMethod(TelemetryService::class, 'baseProperties');
$base = $baseProperties->invoke(null);
Assert::same(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $base['php_version']);
Assert::false(array_key_exists('database_engine', $base));
Assert::false(array_key_exists('database_version', $base));

Assert::same(null, TelemetryService::buildLifecycleEvent(TelemetryService::LEVEL_DEFAULT, 'install-id', '7.8.3', '7.8.3'));
Assert::same(null, TelemetryService::buildLifecycleEvent(TelemetryService::LEVEL_DEFAULT, '', '', '7.8.3'));

$upgrade = TelemetryService::buildLifecycleEvent(TelemetryService::LEVEL_DEFAULT, 'install-id', '7.8.2', '7.8.3');
Assert::same('upgrade_completed', $upgrade['event']);
Assert::same('7.8.2', $upgrade['properties']['from_version']);
Assert::same('7.8.3', $upgrade['properties']['crm_version']);
Assert::same(['$lib', '$geoip_disable', 'crm_version', 'install_profile', 'locale', 'timezone', 'php_version', 'memory_limit_mb', 'os_family', 'install_path_type', 'telemetry_level', ...$containerKey, 'setup_locale', 'plugins_installed', 'plugins_active', 'plugins_custom_count', 'from_version', 'to_version'], array_keys($upgrade['properties']));

$configValue = static fn (string $value): object => new class($value) {
    public function __construct(private string $value) {}
    public function getValue(): string { return $this->value; }
    public function setValue(string $value): void { $this->value = $value; }
    public function getType(): string { return 'internal'; }
};
$configs->setValue(null, [
    'sLanguage' => $configValue('en_US'),
    'sTelemetryLevel' => $configValue(TelemetryService::LEVEL_DEFAULT),
    'sSystemID' => $configValue('install-id'),
    'sTelemetryLifecycleVersion' => $configValue(''),
    'sTelemetryHeartbeatDate' => $configValue(gmdate('Y-m-d')),
]);
$sqlite = new PdoConnection('sqlite::memory:');
$sqlite->exec('CREATE TABLE config_cfg (cfg_name TEXT, cfg_value TEXT)');
$sqlite->exec('CREATE TABLE version_ver (ver_ID INTEGER, ver_version TEXT)');
$sqlite->exec("INSERT INTO version_ver VALUES (1, '" . VersionUtils::getInstalledVersion() . "')");
$serviceContainer = Propel::getServiceContainer();
$serviceContainer->setDefaultDatasource('default');
$serviceContainer->setAdapterClass('default', 'sqlite');
$serviceContainer->setConnection('default', new ConnectionWrapper($sqlite));
require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
$currentVersion = VersionUtils::getInstalledVersion();
$sentEvents = [];
$sender = static function (string $event, array $properties) use (&$sentEvents): bool {
    $sentEvents[] = ['event' => $event, 'properties' => $properties];
    return true;
};
TelemetryService::syncLifecycle($sender);
Assert::same('install_observed', $sentEvents[0]['event']);
Assert::same($currentVersion, SystemConfig::getValue('sTelemetryLifecycleVersion'));
TelemetryService::syncLifecycle($sender);
Assert::same(1, count($sentEvents));

SystemConfig::setValue('sTelemetryLifecycleVersion', '7.8.2');
TelemetryService::syncLifecycle($sender);
Assert::same('upgrade_started', $sentEvents[1]['event']);
Assert::same('7.8.2', $sentEvents[1]['properties']['from_version']);
Assert::same($currentVersion, $sentEvents[1]['properties']['to_version']);
Assert::same('upgrade_completed', $sentEvents[2]['event']);
Assert::same('7.8.2', $sentEvents[2]['properties']['from_version']);
Assert::same($currentVersion, $sentEvents[2]['properties']['crm_version']);

SystemConfig::setValue('sTelemetryLifecycleVersion', '');
SystemConfig::setValue('sTelemetryLevel', 'none');
TelemetryService::syncLifecycle($sender);
Assert::same(4, count($sentEvents));
Assert::same($currentVersion, SystemConfig::getValue('sTelemetryLifecycleVersion'));
SystemConfig::setValue('sTelemetryLifecycleVersion', '');

SystemConfig::setValue('sTelemetryLevel', TelemetryService::LEVEL_DEFAULT);
$notAcknowledged = static fn (): bool => false;
TelemetryService::syncLifecycle($notAcknowledged);
Assert::same('', SystemConfig::getValue('sTelemetryLifecycleVersion'));

SystemConfig::setValue('sTelemetryLevel', TelemetryService::LEVEL_DEFAULT);
SystemConfig::setValue('sTelemetryLifecycleVersion', $currentVersion);
SystemConfig::setValue('sTelemetryHeartbeatDate', '2000-01-01');
$beats = [];
$beatSender = static function (string $event, array $properties) use (&$beats): bool {
    $beats[] = $event;
    return true;
};
TelemetryService::syncLifecycle($beatSender);
TelemetryService::syncLifecycle($beatSender);
Assert::same(['heartbeat'], $beats);
Assert::same(gmdate('Y-m-d'), SystemConfig::getValue('sTelemetryHeartbeatDate'));

foreach ([1045 => 'database_login_rejected', 1044 => 'database_access_denied', 1049 => 'database_not_found', 2002 => 'database_host_unreachable', 1130 => 'database_unreachable', 0 => 'database_unreachable'] as $code => $reason) {
    Assert::same($reason, TelemetryService::databaseFailureReason($code));
}
