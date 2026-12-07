<?php

declare(strict_types=1);

use ChurchCRM\Utils\SystemIdentity;
use Tester\Environment;

define('APP_ROOT', getenv('PHP_TEST_APP_ROOT') ?: dirname(__DIR__, 2) . '/src');

foreach ([__DIR__ . '/vendor/autoload.php', APP_ROOT . '/vendor/autoload.php'] as $autoload) {
    if (!is_file($autoload)) {
        throw new RuntimeException('Run npm run build:php and npm run test:php:install before PHP tests.');
    }
    require_once $autoload;
}

// Prefer this checkout when src/vendor is a symlink into another one.
spl_autoload_register(static function (string $class): void {
    $prefix = 'ChurchCRM\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = APP_ROOT . '/ChurchCRM/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) {
        require $path;
    }
}, true, true);

(new ReflectionProperty(SystemIdentity::class, 'path'))
    ->setValue(null, sys_get_temp_dir() . '/crm-system-id-' . bin2hex(random_bytes(6)) . '.php');

// GitHub Actions sets CI=true. Telemetry treats that as a test install, so the
// suite starts clean and a test opts in by setting the variable itself.
foreach (['CI', 'CONTINUOUS_INTEGRATION'] as $ciVariable) {
    putenv($ciVariable);
    unset($_ENV[$ciVariable], $_SERVER[$ciVariable]);
}

// Test runs never send telemetry. A test that exercises sending clears this
// and stubs curl in its own namespace.
putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY=1');

Environment::setup();
date_default_timezone_set('UTC');

(new ReflectionProperty(\ChurchCRM\Service\TelemetryService::class, 'milestonePath'))
    ->setValue(null, sys_get_temp_dir() . '/crm-milestones-' . bin2hex(random_bytes(6)) . '.php');
