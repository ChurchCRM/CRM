<?php

declare(strict_types=1);

use ChurchCRM\dto\ConfigItem;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\TelemetryService;
use ChurchCRM\Utils\SQLImportException;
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
$lookupFailure = new RuntimeException('SQLSTATE[HY000] [2002] failed', 0, new ErrorException('getaddrinfo for database failed'));
Assert::same(2002, TelemetryService::databaseErrorCode($lookupFailure));
Assert::same(0, TelemetryService::databaseErrorCode(new ErrorException('getaddrinfo for database failed')));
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

$lifecycleProperties = new ReflectionMethod(TelemetryService::class, 'lifecycleProperties');
$properties = $lifecycleProperties->invoke(null, '7.8.3');
Assert::same(['$lib', '$geoip_disable', 'crm_version', 'install_profile', 'locale', 'timezone', 'php_version', 'memory_limit_mb', 'os_family', 'install_path_type', 'telemetry_level', ...$containerKey], array_keys($properties));
Assert::same('7.8.3', $properties['crm_version']);
Assert::same('production', $properties['install_profile']);
Assert::same($container, $properties['container'] ?? null);
Assert::same(date_default_timezone_get(), $properties['timezone']);
Assert::same(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $properties['php_version']);
$configs->setValue(null, array_merge($configs->getValue(), [
    'sSetupLocale' => new ConfigItem('sSetupLocale', 'text', 'es_MX'),
]));
$localized = $lifecycleProperties->invoke(null, '7.8.3');
Assert::same('es_MX', $localized['setup_locale']);
Assert::same('en_US', $localized['locale']);
$normalizeRoute = new ReflectionMethod(TelemetryService::class, 'normalizePageRoute');
Assert::same('/people/person', $normalizeRoute->invoke(null, '/churchcrm/people/person?personId=42#tab', '/churchcrm'));
Assert::same('/people/person', $normalizeRoute->invoke(null, '/people/person?personId=42#tab', ''));
$pluginRoot = useFixturePluginRegistry(['alpha-plugin'], ['alpha-plugin']);
SystemURLs::init('/churchcrm', [], $pluginRoot);
Assert::same('subdirectory', $lifecycleProperties->invoke(null, '7.8.3')['install_path_type']);
SystemURLs::init('', [], $pluginRoot);
Assert::same('root', $lifecycleProperties->invoke(null, '7.8.3')['install_path_type']);

// No Propel connection is configured in this process: base properties must
// still carry the PHP version and omit the database properties cleanly.
$baseProperties = new ReflectionMethod(TelemetryService::class, 'baseProperties');
$base = $baseProperties->invoke(null);
Assert::same(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $base['php_version']);
Assert::false(array_key_exists('database_engine', $base));
Assert::false(array_key_exists('database_version', $base));

foreach ([1045 => 'database_login_rejected', 1044 => 'database_access_denied', 1049 => 'database_not_found', 2002 => 'database_host_unreachable', 1130 => 'database_unreachable', 0 => 'database_unreachable'] as $code => $reason) {
    Assert::same($reason, TelemetryService::databaseFailureReason($code));
}
