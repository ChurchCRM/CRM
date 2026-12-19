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
function curl_exec(object $handle): string|false { return $GLOBALS['milestoneCurlResponse'] ?? 'Ok'; }
function curl_getinfo(object $handle, int $option): int { return $GLOBALS['milestoneCurlStatus'] ?? 200; }
function curl_error(object $handle): string { return 'timed out'; }

putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
putenv('PHP_TEST_DISPOSABLE_DB');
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

// First-use milestones: each once per new install, with fixed-value properties only.
$newInstall();
TelemetryService::captureSchemaInstalled(true);
TelemetryService::captureFirstLogin();
TelemetryService::captureFirstLogin();
TelemetryService::captureImportCompleted('people');
TelemetryService::captureImportCompleted('finance');
TelemetryService::captureDataChoice('empty');
TelemetryService::captureDataChoice('demo');
Assert::same(['setup_completed', 'first_login', 'import_completed', 'data_choice'], $events());
Assert::same('people', $GLOBALS['milestonePayloads'][2]['properties']['import_type']);
Assert::same('import', $GLOBALS['milestonePayloads'][3]['properties']['choice']);
Assert::same('church-guid', $GLOBALS['milestonePayloads'][3]['distinct_id']);
Assert::same('wizard', $GLOBALS['milestonePayloads'][3]['properties']['install_source']);
Assert::notContains('Private Church Name', json_encode($GLOBALS['milestonePayloads'], JSON_THROW_ON_ERROR));

// The first choice wins; a later import still reports its own completion once.
foreach (['demo', 'empty', 'restore'] as $choice) {
    $newInstall();
    TelemetryService::captureSchemaInstalled(false);
    TelemetryService::captureDataChoice($choice);
    TelemetryService::captureImportCompleted('roster');
    Assert::same(['data_choice', 'import_completed'], $events());
    Assert::same($choice, $GLOBALS['milestonePayloads'][0]['properties']['choice']);
    Assert::same('roster', $GLOBALS['milestonePayloads'][1]['properties']['import_type']);
}

// Unknown values are never sent.
$newInstall();
TelemetryService::captureSchemaInstalled(false);
TelemetryService::captureDataChoice('Grace Church members.csv');
TelemetryService::captureImportCompleted('Grace Church members.csv');
Assert::same([], $events());

// An install upgraded from before these milestones has no new-install record and reports none of them.
$newInstall();
TelemetryService::captureFirstLogin();
TelemetryService::captureImportCompleted('people');
TelemetryService::captureDataChoice('empty');
Assert::same([], $events());

// A new install created before this change still reports them through its setup record.
$newInstall();
file_put_contents($path->getValue(), "<?php\n// setup_completed\n");
TelemetryService::captureFirstLogin();
Assert::same(['first_login'], $events());

// Test systems send and record no first-use milestones.
$newInstall('test');
TelemetryService::captureSchemaInstalled(true);
TelemetryService::captureFirstLogin();
TelemetryService::captureImportCompleted('people');
TelemetryService::captureDataChoice('demo');
Assert::same([], $events());
Assert::false(is_file($path->getValue()));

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

// Failed sends do not claim milestones, upgrade failure keys, or daily markers,
// back off for 10 minutes, and retry release-critical events with a stable uuid.
$stateDir = new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory');
$nowProp = new \ReflectionProperty(TelemetryService::class, 'nowOverride');
$testStateDir = sys_get_temp_dir() . '/crm-telemetry-retry-' . bin2hex(random_bytes(6));
$stateDir->setValue(null, $testStateDir);
$nowProp->setValue(null, 1_700_000_000);

$newInstall();
$configs->setValue(null, [
    'sInstallDataProfile' => $value('production'),
    'sInstallSource' => $value('wizard'),
    'sSystemID' => $value('church-guid'),
    'sLanguage' => $value('en_US'),
    'sTelemetryLevel' => $value('full'),
    'sTelemetryUpgradeFailureKey' => $value(''),
]);
$GLOBALS['milestoneCurlResponse'] = false;
$GLOBALS['milestoneCurlStatus'] = 0;

TelemetryService::captureSchemaInstalled(true);
TelemetryService::captureUpgradeFailure('7.9.2', 'sql_error');
TelemetryService::captureRequirementsFailure(['cURL']);
TelemetryService::capturePageView('/people/person/1');

Assert::false(str_contains((string) @file_get_contents($path->getValue()), "// setup_completed\n"));
Assert::same('', SystemConfig::getValue('sTelemetryUpgradeFailureKey'));
$sentCountDuringOutage = count($GLOBALS['milestonePayloads']);
Assert::same(1, $sentCountDuringOutage);
$queuedUuid = $GLOBALS['milestonePayloads'][0]['uuid'];
Assert::type('string', $queuedUuid);
Assert::notSame('', $queuedUuid);

// During the 10-minute backoff window, further sends are skipped without hitting curl.
$nowProp->setValue(null, 1_700_000_300);
TelemetryService::captureInstallFailure('database_unreachable');
Assert::same($sentCountDuringOutage, count($GLOBALS['milestonePayloads']));

// Once backoff expires and PostHog recovers, the outbox flushes with the same uuid and claims markers.
$nowProp->setValue(null, 1_700_000_601);
$GLOBALS['milestoneCurlResponse'] = 'Ok';
$GLOBALS['milestoneCurlStatus'] = 200;
$GLOBALS['milestonePayloads'] = [];
TelemetryService::captureUpgradeStarted('7.9.2');

Assert::same(['setup_completed', 'upgrade_failed', 'requirements_failed', 'install_failed', 'upgrade_started'], $events());
Assert::same($queuedUuid, $GLOBALS['milestonePayloads'][0]['uuid']);
Assert::true(str_contains((string) @file_get_contents($path->getValue()), "// setup_completed\n"));
Assert::notSame('', SystemConfig::getValue('sTelemetryUpgradeFailureKey'));

// page_view was not queued in the outbox.
Assert::notContains('page_view', $events());

// Symlinked outbox or world-accessible state directory must never overwrite a sentinel file.
$symlinkStateDir = sys_get_temp_dir() . '/crm-telemetry-symlink-' . bin2hex(random_bytes(6));
mkdir($symlinkStateDir, 0700, true);
$sentinel = sys_get_temp_dir() . '/crm-telemetry-sentinel-' . bin2hex(random_bytes(6)) . '.txt';
file_put_contents($sentinel, 'untouched');
$outboxPathMethod = new \ReflectionMethod(TelemetryService::class, 'outboxPath');
$stateDir->setValue(null, $symlinkStateDir);
$outboxFile = $outboxPathMethod->invoke(null);
if ($outboxFile !== null && @symlink($sentinel, $outboxFile)) {
    $GLOBALS['milestoneCurlResponse'] = false;
    $GLOBALS['milestoneCurlStatus'] = 0;
    $nowProp->setValue(null, 1_700_002_000);
    TelemetryService::captureInstallFailure('database_unreachable');
    Assert::same('untouched', file_get_contents($sentinel));
}

// Replaying a queued daily event and receiving the same key again on recovery sends only once.
$dupStateDir = sys_get_temp_dir() . '/crm-telemetry-dup-' . bin2hex(random_bytes(6));
$stateDir->setValue(null, $dupStateDir);
$newInstall();
$configs->setValue(null, [
    'sInstallDataProfile' => $value('production'),
    'sSystemID' => $value('church-guid'),
    'sLanguage' => $value('en_US'),
    'sTelemetryLevel' => $value('full'),
]);
$GLOBALS['milestoneCurlResponse'] = false;
$GLOBALS['milestoneCurlStatus'] = 0;
$nowProp->setValue(null, 1_700_010_000);
TelemetryService::captureRequirementsFailure(['cURL']);

$nowProp->setValue(null, 1_700_010_601);
$GLOBALS['milestoneCurlResponse'] = 'Ok';
$GLOBALS['milestoneCurlStatus'] = 200;
$GLOBALS['milestonePayloads'] = [];
TelemetryService::captureRequirementsFailure(['cURL']);
Assert::same(['requirements_failed'], $events());

// clearFailureBackoff() must not erase a newer cooldown recorded after a send started.
$recordBackoff = new \ReflectionMethod(TelemetryService::class, 'recordFailureBackoff');
$clearBackoff = new \ReflectionMethod(TelemetryService::class, 'clearFailureBackoff');
$isInBackoff = new \ReflectionMethod(TelemetryService::class, 'isInBackoff');
$nowProp->setValue(null, 1_700_020_010);
$recordBackoff->invoke(null);
$clearBackoff->invoke(null, 1_700_020_000);
Assert::true($isInBackoff->invoke(null));
$clearBackoff->invoke(null, 1_700_020_010);
Assert::false($isInBackoff->invoke(null));

$nowProp->setValue(null, null);
