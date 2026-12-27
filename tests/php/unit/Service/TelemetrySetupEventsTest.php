<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

function curl_init(string $url): object { return new \stdClass(); }
function curl_setopt_array(object $handle, array $options): bool
{
    $GLOBALS['payloads'][] = json_decode($options[CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR);
    return true;
}
function curl_exec(object $handle): string { return 'Ok'; }
function curl_getinfo(object $handle, int $option): int { return 200; }

putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
putenv('PHP_TEST_DISPOSABLE_DB');
(new \ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
(new \ReflectionProperty(TelemetryService::class, 'containerResolver'))->setValue(null, static fn (): ?string => null);
SystemURLs::init('', [], APP_ROOT);
putenv('CHURCHCRM_DB_HOST');
unset($_ENV['CHURCHCRM_DB_HOST'], $_SERVER['CHURCHCRM_DB_HOST']);

$value = static fn (string $value): object => new class($value) {
    public function __construct(private string $value) {}
    public function getValue(): string { return $this->value; }
};
$configs = new \ReflectionProperty(SystemConfig::class, 'configs');
$newDay = static function (string $source = 'wizard', string $profile = 'production') use ($configs, $value): void {
    (new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));
    $configs->setValue(null, [
        'sInstallDataProfile' => $value($profile),
        'sInstallSource' => $value($source),
        'sSystemID' => $value('church-guid'),
        'sLanguage' => $value('en_US'),
        'sChurchName' => $value('Private Church Name'),
    ]);
    $GLOBALS['payloads'] = [];
};
$events = static fn (): array => array_column($GLOBALS['payloads'], 'event');

$steps = [
    'setup_started' => static fn () => TelemetryService::captureSetupStarted('en_US'),
    'setup_completed' => static fn () => TelemetryService::captureSetupCompleted(true),
    'start_fresh_completed' => static fn () => TelemetryService::captureStartFresh(),
    'restore_completed' => static fn () => TelemetryService::captureRestoreCompleted(true),
    'import_completed' => static fn () => TelemetryService::captureImportCompleted('people'),
];
foreach ($steps as $event => $step) {
    $newDay();
    $step();
    $step();
    Assert::same([$event], $events());
    Assert::same('church-guid', $GLOBALS['payloads'][0]['distinct_id']);
    Assert::same('wizard', $GLOBALS['payloads'][0]['properties']['install_source']);
    Assert::notContains('Private Church Name', json_encode($GLOBALS['payloads'], JSON_THROW_ON_ERROR));

    // It happened again on another day, so it is reported again.
    $newDay();
    $step();
    Assert::same([$event], $events());

    $newDay(profile: 'test');
    $step();
    Assert::same([], $events());
}

// How the install was set up.
foreach ([['wizard', true, '', 'wizard'], ['docker', true, 'db', 'wizard'], ['docker', false, 'db', 'env'], ['softaculous', false, '', 'installer'], ['', false, '', 'installer']] as [$source, $wizard, $dbHost, $method]) {
    $newDay($source);
    putenv('CHURCHCRM_DB_HOST' . ($dbHost === '' ? '' : '=' . $dbHost));
    TelemetryService::captureSetupCompleted($wizard);
    Assert::same($method, $GLOBALS['payloads'][0]['properties']['setup_method']);
    Assert::match('install-%h%', $GLOBALS['payloads'][0]['properties']['unconfigured_id']);
}
putenv('CHURCHCRM_DB_HOST');

$newDay();
TelemetryService::captureRestoreCompleted(false);
Assert::false($GLOBALS['payloads'][0]['properties']['into_fresh_install']);

// Each kind of import counts; an unknown value is never sent.
$newDay();
foreach (['people', 'roster', 'finance', 'Grace Church members.csv'] as $type) {
    TelemetryService::captureImportCompleted($type);
}
Assert::same(['people', 'roster', 'finance'], array_column(array_column($GLOBALS['payloads'], 'properties'), 'import_type'));

// Before config exists, the start reports the wizard's language and the ID that install failures use.
$newDay();
$configs->setValue(null, null);
TelemetryService::captureSetupStarted('fr_FR');
TelemetryService::captureInstallFailure('schema_import_failed');
TelemetryService::captureInstallFailure('schema_import_failed');
TelemetryService::captureInstallFailure('config_not_writable');
Assert::same(['setup_started', 'install_failed', 'install_failed'], $events());
Assert::same('fr_FR', $GLOBALS['payloads'][0]['properties']['locale']);
Assert::notSame('', $GLOBALS['payloads'][0]['distinct_id']);
Assert::count(1, array_unique(array_column($GLOBALS['payloads'], 'distinct_id')));
