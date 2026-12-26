<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\SystemIdentity;
use Monolog\Level;
use Monolog\LogRecord;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';
(new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));

function curl_init(string $url): object { return new \stdClass(); }
function curl_setopt_array(object $handle, array $options): bool
{
    $GLOBALS['identityPayloads'][] = json_decode($options[CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR);
    return true;
}
function curl_exec(object $handle): string { return 'Ok'; }
function curl_getinfo(object $handle, int $option): int { return 200; }

putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
putenv('PHP_TEST_DISPOSABLE_DB');
(new \ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
$pluginRoot = useFixturePluginRegistry();

$path = new \ReflectionProperty(SystemIdentity::class, 'path');
$usePath = static function (string $file) use ($path): void {
    @unlink($file);
    $path->setValue(null, $file);
};
$directory = sys_get_temp_dir() . '/crm-system-id-test-' . bin2hex(random_bytes(6));
mkdir($directory);

// Install: a new identity before any configuration, kept for every later read.
$usePath($directory . '/fresh.php');
$minted = SystemIdentity::ensure();
Assert::match('%h%-%h%-%h%-%h%-%h%', $minted);
Assert::same($minted, SystemIdentity::read());
Assert::same($minted, SystemIdentity::ensure('database-copy'));

// The file is PHP that only returns the ID, so a direct request prints nothing.
Assert::same($minted, require $directory . '/fresh.php');

// Upgrade: a configured install never makes a new ID before its database copy is known.
$usePath($directory . '/upgrade.php');
touch($directory . '/Config.php');
Assert::null(SystemIdentity::ensure());
Assert::false(file_exists($directory . '/upgrade.php'));

// The file adopts the existing sSystemID; a lost file is rewritten from it.
Assert::same('existing-system-id', SystemIdentity::ensure('existing-system-id'));
unlink($directory . '/upgrade.php');
Assert::same('existing-system-id', SystemIdentity::ensure('existing-system-id'));
Assert::same('existing-system-id', SystemIdentity::read());

// Restore: the file takes the restored database's ID; a dump without a valid ID keeps this server's.
$usePath($directory . '/restore.php');
SystemIdentity::ensure('new-server-id');
SystemIdentity::adopt('restored-church-id');
Assert::same('restored-church-id', SystemIdentity::read());
foreach (['', "x'; phpinfo(); '"] as $invalid) {
    SystemIdentity::adopt($invalid);
    Assert::same('restored-church-id', SystemIdentity::read());
}
$usePath($directory . '/upgrade.php');
SystemIdentity::ensure('existing-system-id');

// Database down: no configuration at all, install failures still carry the file ID.
$configs = new \ReflectionProperty(SystemConfig::class, 'configs');
$configs->setValue(null, null);
(new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));
$GLOBALS['identityPayloads'] = [];
TelemetryService::captureInstallFailure('database_unreachable');
TelemetryService::captureRequirementsFailure(['cURL']);
Assert::same(['existing-system-id', 'existing-system-id'], array_column($GLOBALS['identityPayloads'], 'distinct_id'));

// Demo to production: one identity while install_profile changes; the file wins over a different database copy.
$value = static fn (string $value) => new class($value) {
    public function __construct(private string $value) {}
    public function getValue(): string { return $this->value; }
};
$GLOBALS['identityPayloads'] = [];
foreach (['demo', 'production'] as $index => $profile) {
    $configs->setValue(null, [
        'sLanguage' => $value('en_US'),
        'sTelemetryLevel' => $value('install'),
        'sInstallDataProfile' => $value($profile),
        'sSystemID' => $value('restored-database-id'),
    ]);
    TelemetryService::captureVersionMismatch('7.9.' . $index, 'database_newer');
}
Assert::same(['existing-system-id', 'existing-system-id'], array_column($GLOBALS['identityPayloads'], 'distinct_id'));
Assert::same(['demo', 'production'], array_column(array_column($GLOBALS['identityPayloads'], 'properties'), 'install_profile'));

// Two installations sharing one marker folder each send the same error once:
// the daily marker is scoped by installation ID, not just profile and level.
$GLOBALS['identityPayloads'] = [];
foreach (['install-a-id', 'install-b-id'] as $sharedInstallId) {
    $usePath($directory . '/' . $sharedInstallId . '.php');
    SystemIdentity::ensure($sharedInstallId);
    $configs->setValue(null, [
        'sLanguage' => $value('en_US'),
        'sTelemetryLevel' => $value('install'),
        'sInstallDataProfile' => $value('production'),
        'sSystemID' => $value($sharedInstallId),
    ]);
    TelemetryService::captureLogEvent(new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Shared folder log check'));
    TelemetryService::captureLogEvent(new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Shared folder log check'));
}
Assert::same(['log_error', 'log_error'], array_column($GLOBALS['identityPayloads'], 'event'));
Assert::same(['install-a-id', 'install-b-id'], array_column($GLOBALS['identityPayloads'], 'distinct_id'));
$usePath($directory . '/upgrade.php');
SystemIdentity::ensure('existing-system-id');

// Test profile emits nothing on those paths or version_mismatch.
$configs->setValue(null, [
    'sLanguage' => $value('en_US'),
    'sTelemetryLevel' => $value('install'),
    'sInstallDataProfile' => $value('test'),
    'sSystemID' => $value('existing-system-id'),
]);
$GLOBALS['identityPayloads'] = [];
TelemetryService::captureVersionMismatch('7.9.9', 'database_newer');
TelemetryService::captureFatalError(['type' => E_ERROR, 'message' => 'Test profile fatal check', 'file' => __FILE__, 'line' => 2]);
TelemetryService::captureLogEvent(new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Test profile log check'));
TelemetryService::captureUpgradeFailure('7.9.8', 'sql_error');
Assert::same([], $GLOBALS['identityPayloads']);

// A folder the web server cannot write: the database copy, then the host- and path-scoped fallback hash.
$usePath($directory . '/missing/SystemID.php');
Assert::same('restored-database-id', SystemIdentity::ensure('restored-database-id'));
Assert::null(SystemIdentity::ensure());
$configs->setValue(null, null);
$previousHost = $_SERVER['HTTP_HOST'] ?? null;
$_SERVER['HTTP_HOST'] = 'grace.example.org';
(new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));
$GLOBALS['identityPayloads'] = [];
TelemetryService::captureInstallFailure('schema_import_failed');
$graceId = $GLOBALS['identityPayloads'][0]['distinct_id'];
Assert::match('install-%h%', $graceId);
$_SERVER['HTTP_HOST'] = 'grace.example.org:8443';
(new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));
$GLOBALS['identityPayloads'] = [];
TelemetryService::captureInstallFailure('config_not_writable');
Assert::same($graceId, $GLOBALS['identityPayloads'][0]['distinct_id']);
$_SERVER['HTTP_HOST'] = 'hope.example.org';
(new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));
$GLOBALS['identityPayloads'] = [];
TelemetryService::captureInstallFailure('schema_import_failed');
$hopeId = $GLOBALS['identityPayloads'][0]['distinct_id'];
Assert::match('install-%h%', $hopeId);
Assert::notSame($graceId, $hopeId);
Assert::notContains('hope.example.org', json_encode($GLOBALS['identityPayloads'], JSON_THROW_ON_ERROR));

// Bracketed IPv6 hosts keep the full address and strip only a trailing port.
$_SERVER['HTTP_HOST'] = '[2001:db8::1]:8080';
(new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));
$GLOBALS['identityPayloads'] = [];
TelemetryService::captureInstallFailure('schema_import_failed');
$ipv6First = $GLOBALS['identityPayloads'][0]['distinct_id'];
$_SERVER['HTTP_HOST'] = '[2001:db8::1]';
(new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));
$GLOBALS['identityPayloads'] = [];
TelemetryService::captureInstallFailure('schema_import_failed');
Assert::same($ipv6First, $GLOBALS['identityPayloads'][0]['distinct_id']);
$_SERVER['HTTP_HOST'] = '[2001:db8::2]:8080';
(new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));
$GLOBALS['identityPayloads'] = [];
TelemetryService::captureInstallFailure('schema_import_failed');
Assert::notSame($ipv6First, $GLOBALS['identityPayloads'][0]['distinct_id']);

// Same host with a different install subdirectory produces a distinct fallback ID.
SystemURLs::init('/churchcrm', [], $pluginRoot);
(new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));
$GLOBALS['identityPayloads'] = [];
TelemetryService::captureInstallFailure('schema_import_failed');
Assert::notSame($hopeId, $GLOBALS['identityPayloads'][0]['distinct_id']);
SystemURLs::init('', [], $pluginRoot);

// Once SystemID.php becomes writable, install_observed carries the matching unconfigured_id.
$_SERVER['HTTP_HOST'] = 'grace.example.org';
mkdir($directory . '/recovered');
$usePath($directory . '/recovered/SystemID.php');
$recoveredId = SystemIdentity::ensure();
Assert::notNull($recoveredId);
$installedEvent = TelemetryService::buildLifecycleEvent(TelemetryService::LEVEL_DEFAULT, $recoveredId, '', '7.9.1');
Assert::same($graceId, $installedEvent['properties']['unconfigured_id']);
$upgradeEvent = TelemetryService::buildLifecycleEvent(TelemetryService::LEVEL_DEFAULT, $recoveredId, '7.9.0', '7.9.1');
Assert::false(array_key_exists('unconfigured_id', $upgradeEvent['properties']));
if ($previousHost === null) {
    unset($_SERVER['HTTP_HOST']);
} else {
    $_SERVER['HTTP_HOST'] = $previousHost;
}
