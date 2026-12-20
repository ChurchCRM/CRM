<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';
require APP_ROOT . '/errors/template.php';

Assert::same(\POSTHOG_PROJECT_KEY, TelemetryService::POSTHOG_KEY);
Assert::same(\POSTHOG_PROJECT_HOST, TelemetryService::POSTHOG_ENDPOINT);

putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY=1');
Assert::false(\standaloneReportInstallFailure('config_invalid'));
putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');

// The reporter also stays silent for the shared development system ID: plant the
// ID file it reads, assert, then put back whatever was there before.
$systemIdFile = APP_ROOT . '/Include/SystemID.php';
$previousSystemId = is_file($systemIdFile) ? file_get_contents($systemIdFile) : null;
file_put_contents($systemIdFile, "<?php\n\nreturn 'dev-churchcrm-testing';\n");
Assert::false(\standaloneReportInstallFailure('config_invalid'));
if ($previousSystemId === null) {
    unlink($systemIdFile);
} else {
    file_put_contents($systemIdFile, $previousSystemId);
}

$_SERVER['HTTP_HOST'] = 'church.example.org';
$body = \buildGitHubIssueBody('Configuration Error', 'Missing ' . APP_ROOT . '/Include/Config.php at https://church.example.org/x on 10.0.0.5');
foreach ([APP_ROOT . '/', 'church.example.org', '10.0.0.5', php_uname('n') . ' '] as $private) {
    Assert::notContains($private, $body);
}
Assert::contains('[path]/Include/Config.php', $body);

// Standalone error reporting shares the test/demo/production classification.
Assert::same('test', \standaloneInstallProfile(APP_ROOT, 'install-1', true));
Assert::same('production', \standaloneInstallProfile(APP_ROOT, 'install-1', false));
Assert::same('test', \standaloneInstallProfile(APP_ROOT, 'dev-churchcrm-testing', false));
$_SERVER['HTTP_HOST'] = 'demos6.softaculous.com';
Assert::same('demo', \standaloneInstallProfile(APP_ROOT, 'install-1', false));
unset($_SERVER['HTTP_HOST']);
putenv('CI=true');
Assert::same('test', \standaloneInstallProfile(APP_ROOT, 'install-1', false));
putenv('CI');

// Standalone and TelemetryService produce the exact same fallback install ID.
(new \ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
$fallbackId = new \ReflectionMethod(TelemetryService::class, 'unconfiguredInstallId');
$previousScript = $_SERVER['SCRIPT_NAME'] ?? null;
$_SERVER['SCRIPT_NAME'] = '/churchcrm/errors/index.php';
\ChurchCRM\dto\SystemURLs::init('/churchcrm', [], APP_ROOT);
foreach (['grace.example.org', 'grace.example.org:8443', '[2001:db8::1]:8080', '[2001:db8::1]'] as $host) {
    $_SERVER['HTTP_HOST'] = $host;
    Assert::same($fallbackId->invoke(null), \standaloneUnconfiguredInstallId(APP_ROOT));
}
unset($_SERVER['HTTP_HOST']);
if ($previousScript === null) {
    unset($_SERVER['SCRIPT_NAME']);
} else {
    $_SERVER['SCRIPT_NAME'] = $previousScript;
}
