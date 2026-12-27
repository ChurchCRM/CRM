<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use Monolog\Level;
use Monolog\LogRecord;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';
(new \ReflectionProperty(\ChurchCRM\Service\TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));

// Intercept the transport before cURL can open a connection.
function curl_init(string $url): object
{
    $GLOBALS['telemetryTransportCalls']++;
    return new \stdClass();
}
function curl_setopt_array(object $handle, array $options): bool { return true; }
function curl_exec(object $handle): string { return 'Ok'; }
function curl_getinfo(object $handle, int $option): int { return 200; }

$GLOBALS['telemetryTransportCalls'] = 0;
putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
putenv('PHP_TEST_DISPOSABLE_DB');
foreach (['CI', 'CONTINUOUS_INTEGRATION'] as $ciVariable) {
    putenv($ciVariable);
    unset($_ENV[$ciVariable], $_SERVER[$ciVariable]);
}
SystemURLs::init('', [], APP_ROOT);

foreach (['' => 'production', 'invalid' => 'production', 'production' => 'production', 'demo' => 'demo', 'test' => 'test'] as $stored => $expected) {
    Assert::same($expected, TelemetryService::resolveInstallProfile($stored, false));
    Assert::same('test', TelemetryService::resolveInstallProfile($stored, true));
}
Assert::same('test', TelemetryService::installProfile());
(new \ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
Assert::same('production', TelemetryService::installProfile());
foreach (['demos6.softaculous.com' => true, 'softaculous.com:8080' => true, 'notsoftaculous.com' => false, 'church.org' => false, '' => false] as $host => $isDemo) {
    Assert::same($isDemo, TelemetryService::isKnownDemoHost((string) $host));
}
Assert::same('demo', TelemetryService::resolveInstallProfile('production', false, true));
Assert::same('test', TelemetryService::resolveInstallProfile('test', false, true));
Assert::same('test', TelemetryService::resolveInstallProfile('production', true, true));
foreach (['' => 'production', 'invalid' => 'production', 'production' => 'production', 'demo' => 'demo', 'test' => 'test'] as $stored => $expected) {
    Assert::same('test', TelemetryService::resolveInstallProfile($stored, false, false, true));
    Assert::same($expected, TelemetryService::resolveInstallProfile($stored, false, false, false));
    Assert::same('test', TelemetryService::resolveInstallProfile($stored, false, false, false, true));
}
Assert::same('test', TelemetryService::resolveInstallProfile('production', false, true, true));
Assert::same('demo', TelemetryService::resolveInstallProfile('production', false, true, false));

foreach (['CI' => 'true', 'CONTINUOUS_INTEGRATION' => '1'] as $ciVariable => $ciValue) {
    putenv($ciVariable . '=' . $ciValue);
    foreach (['', 'invalid', 'production', 'demo', 'test'] as $stored) {
        Assert::same('test', TelemetryService::resolveInstallProfile($stored, false));
        Assert::same('test', TelemetryService::resolveInstallProfile($stored, false, true));
    }
    putenv($ciVariable);
    unset($_ENV[$ciVariable], $_SERVER[$ciVariable]);
    foreach (['' => 'production', 'invalid' => 'production', 'production' => 'production', 'demo' => 'demo', 'test' => 'test'] as $stored => $expected) {
        Assert::same($expected, TelemetryService::resolveInstallProfile($stored, false));
        Assert::same($stored === 'test' ? 'test' : 'demo', TelemetryService::resolveInstallProfile($stored, false, true));
    }
}
foreach (['false', '0', ''] as $ciValue) {
    putenv('CI=' . $ciValue);
    Assert::same('production', TelemetryService::resolveInstallProfile('production', false));
    Assert::same('demo', TelemetryService::resolveInstallProfile('production', false, true));
}
putenv('CI');
unset($_ENV['CI'], $_SERVER['CI']);
$_SERVER['CI'] = 'true';
Assert::same('test', TelemetryService::resolveInstallProfile('production', false));
unset($_SERVER['CI']);
Assert::same('production', TelemetryService::resolveInstallProfile('production', false));

$value = static fn (string $value): object => new class($value) {
    public function __construct(private string $value) {}
    public function getValue(): string { return $this->value; }
};
$configs = new \ReflectionProperty(SystemConfig::class, 'configs');
$baseProperties = new \ReflectionMethod(TelemetryService::class, 'baseProperties');
$capture = new \ReflectionMethod(TelemetryService::class, 'capture');

foreach (['production', 'demo', 'test'] as $profile) {
    $configs->setValue(null, [
        'sLanguage' => $value('en_US'),
        'sInstallDataProfile' => $value($profile),
        'sTelemetryLevel' => $value('full'),
        'sSystemID' => $value('install-id'),
        'sTelemetryLifecycleVersion' => $value('7.8.2'),
    ]);
    Assert::same($profile, TelemetryService::installProfile());
    Assert::same($profile, $baseProperties->invoke(null)['install_profile']);
    $before = $GLOBALS['telemetryTransportCalls'];
    Assert::true($capture->invoke(null, 'install_observed', $baseProperties->invoke(null)));
    Assert::true($capture->invoke(null, 'upgrade_completed', $baseProperties->invoke(null)));
    TelemetryService::capturePageView('/people/person');
    TelemetryService::captureLogEvent(new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Error'));
    TelemetryService::captureUpgradeSqlDuration('7.8.3', 10, true);
    TelemetryService::captureInstallFailure($profile === 'production' ? 'schema_import_failed' : 'config_not_writable');
    TelemetryService::captureUpgradeFailure('7.8.3', 'RuntimeException');
    TelemetryService::captureUpgradeSqlError('7.8.3', 10, 'Database error');
    TelemetryService::captureUpgradeInterruption('7.8.3', 10);
    TelemetryService::captureRequirementsFailure(['PHP Filter', 'cURL']);
    TelemetryService::captureRequirementsFailure(['cURL', 'PHP Filter']);
    TelemetryService::captureInstallGaps(['Include/Config.php.example'], ['skin/v2/setup.min.js'], ['PHP PDO MySQL (database access)']);
    TelemetryService::captureInstallGaps(['index.php'], [], ['Server locale']);
    TelemetryService::captureInstallGaps(['../secret'], [], []);
    TelemetryService::captureVersionMismatch('7.9.0', 'database_newer');
    TelemetryService::captureVersionMismatch('7.9.0', 'database_newer');
    TelemetryService::captureVersionMismatch('7.9.0', 'invalid');
    $expectedCalls = ['production' => 14, 'demo' => 13, 'test' => 0];
    Assert::same($expectedCalls[$profile], $GLOBALS['telemetryTransportCalls'] - $before);
}

$configs->setValue(null, [
    'sInstallDataProfile' => $value('production'),
    'sLanguage' => $value('en_US'),
    'sTelemetryLevel' => $value('full'),
]);
foreach (['CHURCHCRM_DISABLE_POSTHOG_TELEMETRY', 'PHP_TEST_DISPOSABLE_DB'] as $override) {
    putenv($override . '=1');
    Assert::same('test', TelemetryService::installProfile());
    Assert::same('test', $baseProperties->invoke(null)['install_profile']);
    $before = $GLOBALS['telemetryTransportCalls'];
    TelemetryService::captureInstallFailure('schema_import_failed');
    TelemetryService::captureRequirementsFailure(['cURL']);
    TelemetryService::captureInstallGaps(['Include/Config.php'], [], ['cURL']);
    TelemetryService::captureVersionMismatch('7.9.0', 'upgrade_failed');
    Assert::same($before, $GLOBALS['telemetryTransportCalls']);
    putenv($override);
}
Assert::same('production', TelemetryService::installProfile());

foreach (['CI' => 'true', 'CONTINUOUS_INTEGRATION' => '1'] as $ciVariable => $ciValue) {
    putenv($ciVariable . '=' . $ciValue);
    Assert::same('test', TelemetryService::installProfile());
    Assert::same('test', $baseProperties->invoke(null)['install_profile']);
    $before = $GLOBALS['telemetryTransportCalls'];
    TelemetryService::captureInstallFailure('schema_import_failed');
    TelemetryService::captureLogEvent(new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Approved plugin entry rejected'));
    Assert::same($before, $GLOBALS['telemetryTransportCalls']);
    putenv($ciVariable);
    unset($_ENV[$ciVariable], $_SERVER[$ciVariable]);
}
Assert::same('production', TelemetryService::installProfile());

$configs->setValue(null, ['sInstallDataProfile' => new class {
    public function getValue(): string { throw new \RuntimeException('Config unavailable'); }
}]);
Assert::same('production', TelemetryService::installProfile());

$seed = file_get_contents(dirname(APP_ROOT) . '/cypress/data/seed.sql');
Assert::contains("('sInstallDataProfile','test')", $seed);
