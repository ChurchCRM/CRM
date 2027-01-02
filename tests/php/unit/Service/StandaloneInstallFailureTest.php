<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemURLs;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';
require APP_ROOT . '/system/template.php';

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
$previousScriptFile = $_SERVER['SCRIPT_FILENAME'] ?? null;
$previousRequestUri = $_SERVER['REQUEST_URI'] ?? null;
SystemURLs::init('/churchcrm', [], APP_ROOT);
foreach ([
    ['/churchcrm/system/index.php', APP_ROOT . '/system/index.php', '/churchcrm/system/index.php'],
    ['/churchcrm/index.php', APP_ROOT . '/index.php', '/churchcrm/index.php'],
    ['/system/index.php', APP_ROOT . '/system/index.php', '/churchcrm/system/index.php'],
    ['/index.php', APP_ROOT . '/index.php', '/churchcrm/index.php'],
] as [$scriptName, $scriptFile, $requestUri]) {
    $_SERVER['SCRIPT_NAME'] = $scriptName;
    $_SERVER['SCRIPT_FILENAME'] = $scriptFile;
    $_SERVER['REQUEST_URI'] = $requestUri;
    foreach (['grace.example.org', 'grace.example.org:8443', '[2001:db8::1]:8080', '[2001:db8::1]'] as $host) {
        $_SERVER['HTTP_HOST'] = $host;
        Assert::same($fallbackId->invoke(null), \standaloneUnconfiguredInstallId(APP_ROOT));
    }
}
// Varying Host values give the same standalone fallback ID; a separate
// server-side root (another installation) gives a different one.
$_SERVER['HTTP_HOST'] = 'grace.example.org';
$standaloneId = \standaloneUnconfiguredInstallId(APP_ROOT);
foreach (['hope.example.org', 'evil.example.org:9999', '[2001:db8::2]:8080'] as $varyingHost) {
    $_SERVER['HTTP_HOST'] = $varyingHost;
    Assert::same($standaloneId, \standaloneUnconfiguredInstallId(APP_ROOT));
}
$otherStandaloneRoot = sys_get_temp_dir() . '/crm-standalone-other-' . bin2hex(random_bytes(6));
mkdir($otherStandaloneRoot);
Assert::notSame($standaloneId, \standaloneUnconfiguredInstallId($otherStandaloneRoot));
rmdir($otherStandaloneRoot);
unset($_SERVER['HTTP_HOST']);
if ($previousScript === null) {
    unset($_SERVER['SCRIPT_NAME']);
} else {
    $_SERVER['SCRIPT_NAME'] = $previousScript;
}
if ($previousScriptFile === null) {
    unset($_SERVER['SCRIPT_FILENAME']);
} else {
    $_SERVER['SCRIPT_FILENAME'] = $previousScriptFile;
}
if ($previousRequestUri === null) {
    unset($_SERVER['REQUEST_URI']);
} else {
    $_SERVER['REQUEST_URI'] = $previousRequestUri;
}

// Standalone failures carry the release version and whatever install context the page can see.
$clearInstallSource = static function (): void {
    putenv('CHURCHCRM_INSTALL_SOURCE');
    unset($_ENV['CHURCHCRM_INSTALL_SOURCE'], $_SERVER['CHURCHCRM_INSTALL_SOURCE']);
};
$clearInstallSource();
$composer = json_decode((string) file_get_contents(APP_ROOT . '/composer.json'), true);
$bare = \standaloneInstallFailureProperties('php_unsupported', 'production', null, false, false);
Assert::same($composer['version'], $bare['crm_version']);
Assert::notSame('', $bare['crm_version']);
Assert::notSame('Unknown', $bare['crm_version']);
Assert::same('production', $bare['install_profile']);
Assert::same('php_unsupported', $bare['failure_reason']);
Assert::false(array_key_exists('install_source', $bare));
Assert::false(array_key_exists('container', $bare));
Assert::false(array_key_exists('database_error_code', $bare));
Assert::same(
    ['failure_reason', 'php_version', 'crm_version', 'install_profile', '$lib', '$geoip_disable', '$process_person_profile'],
    array_keys($bare)
);

putenv('CHURCHCRM_INSTALL_SOURCE=panel');
$full = \standaloneInstallFailureProperties('database_host_unreachable', 'demo', 2002, true, true);
Assert::same('panel', $full['install_source']);
Assert::same('docker', $full['container']);
Assert::same(2002, $full['database_error_code']);
Assert::same($composer['version'], $full['crm_version']);
Assert::same('demo', $full['install_profile']);
Assert::same(
    ['failure_reason', 'php_version', 'crm_version', 'install_profile', '$lib', '$geoip_disable', '$process_person_profile', 'install_source', 'container', 'database_error_code'],
    array_keys($full)
);

Assert::same('podman', \standaloneContainer(false, true));
Assert::same(null, \standaloneContainer(false, false));

putenv('CHURCHCRM_INSTALL_SOURCE=   ');
Assert::false(array_key_exists('install_source', \standaloneInstallFailureProperties('config_invalid', 'production', null, false, false)));

// "false" is a real channel name here. Only the CI check treats that word as unset.
putenv('CHURCHCRM_INSTALL_SOURCE=false');
Assert::same('false', \standaloneInstallFailureProperties('config_invalid', 'production', null, false, false)['install_source']);

$clearInstallSource();
$_SERVER['CHURCHCRM_INSTALL_SOURCE'] = '  softaculous  ';
Assert::same('softaculous', \standaloneInstallFailureProperties('config_invalid', 'demo', null, false, false)['install_source']);

$clearInstallSource();
$_ENV['CHURCHCRM_INSTALL_SOURCE'] = 'wizard';
Assert::same('wizard', \standaloneInstallFailureProperties('config_invalid', 'production', null, false, false)['install_source']);
$clearInstallSource();
