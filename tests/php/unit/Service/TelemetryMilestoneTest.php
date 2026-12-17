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
    $GLOBALS['milestonePayloads'][] = json_decode($options[CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR);
    return true;
}
function curl_exec(object $handle): string { return 'Ok'; }
function curl_getinfo(object $handle, int $option): int { return 200; }

putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
putenv('PHP_TEST_DISPOSABLE_DB');
(new \ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
SystemURLs::init('', [], APP_ROOT);

$value = static fn (string $value) => new class($value) {
    public function __construct(private string $value) {}
    public function getValue(): string { return $this->value; }
    public function setValue(string $value): void { $this->value = $value; }
    public function getType(): string { return 'internal'; }
};
$configs = new \ReflectionProperty(SystemConfig::class, 'configs');
$path = new \ReflectionProperty(TelemetryService::class, 'milestonePath');

$newInstall = static function (string $profile = 'production') use ($configs, $path, $value): void {
    $path->setValue(null, sys_get_temp_dir() . '/crm-milestones-' . bin2hex(random_bytes(6)) . '.php');
    $configs->setValue(null, [
        'sInstallDataProfile' => $value($profile),
        'sInstallSource' => $value('wizard'),
        'sSystemID' => $value('church-guid'),
        'sLanguage' => $value('en_US'),
        'sChurchName' => $value('Private Church Name'),
    ]);
    $GLOBALS['milestonePayloads'] = [];
};
$events = static fn (): array => array_column($GLOBALS['milestonePayloads'], 'event');

// The first wizard render reports the start once, with the shared property set.
$newInstall();
TelemetryService::captureSetupStarted('en_US');
TelemetryService::captureSetupStarted('en_US');
Assert::same(['setup_started'], $events());
Assert::same('church-guid', $GLOBALS['milestonePayloads'][0]['distinct_id']);
Assert::same('wizard', $GLOBALS['milestonePayloads'][0]['properties']['install_source']);
Assert::true(isset($GLOBALS['milestonePayloads'][0]['properties']['crm_version']));

// A wizard install reports setup once, however often the schema is rebuilt.
$newInstall();
TelemetryService::captureSchemaInstalled(true);
TelemetryService::captureSchemaInstalled(true);
Assert::same(['setup_completed'], $events());

$properties = $GLOBALS['milestonePayloads'][0]['properties'];
Assert::same('wizard', $properties['install_source']);
Assert::true(isset($properties['crm_version']));
Assert::notContains('Private Church Name', json_encode($GLOBALS['milestonePayloads'], JSON_THROW_ON_ERROR));

// Start fresh then reports once, across both rebuild paths.
TelemetryService::markStartFreshPending();
Assert::same(['setup_completed'], $events());
TelemetryService::captureSchemaInstalled(true);
TelemetryService::markStartFreshPending();
TelemetryService::captureSchemaInstalled(true);
TelemetryService::captureStartFreshCompleted();
Assert::same(['setup_completed', 'start_fresh_completed'], $events());

// A schema install without the wizard is not a completed setup.
$newInstall();
TelemetryService::captureSchemaInstalled(false);
Assert::same([], $events());

// An install older than this event reports only the start fresh.
TelemetryService::markStartFreshPending();
TelemetryService::captureSchemaInstalled(true);
Assert::same(['start_fresh_completed'], $events());

// Restore into a fresh install.
$newInstall();
TelemetryService::captureStartFreshCompleted();
TelemetryService::captureStartFreshCompleted();
Assert::same(['start_fresh_completed'], $events());

// Test systems send nothing and record nothing.
$newInstall('test');
TelemetryService::captureSchemaInstalled(true);
TelemetryService::markStartFreshPending();
TelemetryService::captureStartFreshCompleted();
Assert::same([], $events());
Assert::false(is_file($path->getValue()));

// Without a writable record nothing is sent, so nothing can repeat.
$newInstall();
$path->setValue(null, sys_get_temp_dir() . '/crm-missing-' . bin2hex(random_bytes(6)) . '/milestones.php');
TelemetryService::captureSchemaInstalled(true);
Assert::same([], $events());

// Before config exists, the start reports the wizard's language and the ID that install failures use.
$path->setValue(null, sys_get_temp_dir() . '/crm-milestones-' . bin2hex(random_bytes(6)) . '.php');
$configs->setValue(null, null);
$GLOBALS['milestonePayloads'] = [];
TelemetryService::captureSetupStarted('fr_FR');
TelemetryService::captureSetupStarted('fr_FR');
TelemetryService::captureSetupStarted('de_DE');
TelemetryService::captureInstallFailure('schema_import_failed');
Assert::same(['setup_started', 'install_failed'], $events());
Assert::same('fr_FR', $GLOBALS['milestonePayloads'][0]['properties']['locale']);
Assert::notSame('', $GLOBALS['milestonePayloads'][0]['distinct_id']);
Assert::same($GLOBALS['milestonePayloads'][1]['distinct_id'], $GLOBALS['milestonePayloads'][0]['distinct_id']);

// A CI runner is a test install, also before config exists.
$path->setValue(null, sys_get_temp_dir() . '/crm-milestones-' . bin2hex(random_bytes(6)) . '.php');
$GLOBALS['milestonePayloads'] = [];
putenv('CI=true');
TelemetryService::captureSetupStarted('fr_FR');
putenv('CI');
Assert::same([], $events());
Assert::false(is_file($path->getValue()));

$newInstall();
$configs->setValue(null, [
    'sInstallDataProfile' => $value('production'),
    'sInstallSource' => $value('softaculous'),
    'sSystemID' => $value('church-guid'),
    'sLanguage' => $value('en_US'),
]);
TelemetryService::markStartFreshPending(TelemetryService::installSource());
$configs->setValue(null, [
    'sInstallDataProfile' => $value('production'),
    'sInstallSource' => $value(''),
    'sSystemID' => $value('church-guid'),
    'sLanguage' => $value('en_US'),
]);
TelemetryService::restorePreservedInstallSource();
TelemetryService::stampWizardInstallSource();
Assert::same('softaculous', SystemConfig::getValue('sInstallSource'));
TelemetryService::captureSchemaInstalled(true);
Assert::same(['start_fresh_completed'], $events());
Assert::same('softaculous', $GLOBALS['milestonePayloads'][0]['properties']['install_source']);

$configs->setValue(null, [
    'sInstallDataProfile' => $value('production'),
    'sInstallSource' => $value('docker'),
    'sSystemID' => $value('church-guid'),
    'sLanguage' => $value('en_US'),
]);
TelemetryService::restorePreservedInstallSource();
Assert::same('docker', SystemConfig::getValue('sInstallSource'));

$newInstall('test');
TelemetryService::markStartFreshPending('softaculous');
Assert::false(is_file($path->getValue()));
