<?php

/**
 * @phpIni allow_url_fopen=0
 * @phpIni disable_functions=curl_init
 */

declare(strict_types=1);

use ChurchCRM\Service\TelemetryService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::false(function_exists('curl_init'));
Assert::same('0', ini_get('allow_url_fopen'));

foreach (['CI', 'CONTINUOUS_INTEGRATION', 'PHP_TEST_DISPOSABLE_DB', 'CHURCHCRM_DISABLE_POSTHOG_TELEMETRY'] as $name) {
    putenv($name);
    unset($_ENV[$name], $_SERVER[$name]);
}
(new ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
(new ReflectionProperty(TelemetryService::class, 'installProfileCache'))->setValue(null, []);
(new ReflectionProperty(TelemetryService::class, 'captureEndpointOverride'))->setValue(null, 'http://127.0.0.1:9/capture');
Assert::same('production', TelemetryService::installProfile());

$log = sys_get_temp_dir() . '/crm-telemetry-silent-' . bin2hex(random_bytes(4)) . '.log';
ini_set('error_log', $log);
$warnings = [];
set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
    $warnings[] = $message;

    return true;
});
$started = microtime(true);
$sent = (new ReflectionMethod(TelemetryService::class, 'sendNow'))->invoke(null, 'heartbeat', [], 'install-silent', false, null);
$elapsed = microtime(true) - $started;
restore_error_handler();

Assert::false($sent);
Assert::true($elapsed < 1, 'send took ' . $elapsed . 's');
foreach ($warnings as $warning) {
    Assert::notContains('127.0.0.1', $warning);
    Assert::notContains('wrapper', $warning);
}
$logged = is_file($log) ? (string) file_get_contents($log) : '';
Assert::notContains('TelemetryService::capture failed', $logged);
Assert::notContains('127.0.0.1', $logged);
