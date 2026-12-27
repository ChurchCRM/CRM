<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

(new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));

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
(new \ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
SystemURLs::init('', [], APP_ROOT);

$value = static fn (string $value): object => new class($value) {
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
Assert::same('wizard', $properties['setup_method']);
Assert::match('install-%h%', $properties['unconfigured_id']);
Assert::notContains('Private Church Name', json_encode($GLOBALS['milestonePayloads'], JSON_THROW_ON_ERROR));

// Start fresh then reports once, across both rebuild paths.
TelemetryService::markStartFreshPending();
Assert::same(['setup_completed'], $events());
TelemetryService::captureSchemaInstalled(true);
TelemetryService::markStartFreshPending();
TelemetryService::captureSchemaInstalled(true);
TelemetryService::captureStartFreshCompleted();
Assert::same(['setup_completed', 'start_fresh_completed'], $events());

// A configured deployment keeps its claims while the app and database are replaced.
$stateDirectory = sys_get_temp_dir() . '/crm-milestone-state-' . bin2hex(random_bytes(6));
mkdir($stateDirectory, 0700);
$storedMilestones = $stateDirectory . '/TelemetryMilestones.php';
putenv('CHURCHCRM_TELEMETRY_STATE_DIR=' . $stateDirectory);
try {
    $newInstall();
    $path->setValue(null, null);
    TelemetryService::captureSchemaInstalled(true);
    TelemetryService::markStartFreshPending('wizard');
    Assert::same(['setup_completed'], $events());
    Assert::contains("// start_fresh_pending\n", file_get_contents($storedMilestones));

    // Replace the database config while retaining the installation's disk.
    $newInstall();
    $path->setValue(null, null);
    $configs->getValue(null)['sInstallSource']->setValue('');
    TelemetryService::restorePreservedInstallSource();
    TelemetryService::captureSchemaInstalled(true);
    Assert::same(['start_fresh_completed'], $events());
    Assert::same('wizard', $GLOBALS['milestonePayloads'][0]['properties']['install_source']);

    // A backup restore and another schema rebuild keep the previous claims.
    $newInstall();
    $path->setValue(null, null);
    TelemetryService::captureRestoreCompleted(false);
    TelemetryService::captureSchemaInstalled(true);
    TelemetryService::captureRestoreCompleted(false);
    Assert::same(['restore_completed'], $events());
    Assert::contains("// setup_completed\n", file_get_contents($storedMilestones));
} finally {
    putenv('CHURCHCRM_TELEMETRY_STATE_DIR');
    if (is_file($storedMilestones)) {
        unlink($storedMilestones);
    }
    rmdir($stateDirectory);
}

// A schema install without the wizard is a completed setup too, split by setup_method.
// Isolate container detection: inside the Docker dev container /.dockerenv exists, and an
// inherited CHURCHCRM_DB_HOST would also classify the install as env instead of installer.
$containerResolver = new \ReflectionProperty(TelemetryService::class, 'containerResolver');
$containerResolver->setValue(null, static fn (): ?string => null);
$inheritedDbHost = getenv('CHURCHCRM_DB_HOST');
putenv('CHURCHCRM_DB_HOST');
unset($_ENV['CHURCHCRM_DB_HOST'], $_SERVER['CHURCHCRM_DB_HOST']);
// An installer such as Softaculous records its own install source.
$newInstall();
$configs->getValue(null)['sInstallSource']->setValue('softaculous');
TelemetryService::captureSchemaInstalled(false);
TelemetryService::captureSchemaInstalled(false);
Assert::same(['setup_completed'], $events());
Assert::same('installer', $GLOBALS['milestonePayloads'][0]['properties']['setup_method']);

// A hand-written config file with no recorded source is reported as an installer setup.
$newInstall();
$configs->getValue(null)['sInstallSource']->setValue('');
TelemetryService::captureSchemaInstalled(false);
Assert::same(['setup_completed'], $events());
Assert::same('installer', $GLOBALS['milestonePayloads'][0]['properties']['setup_method']);
if (is_string($inheritedDbHost)) {
    putenv('CHURCHCRM_DB_HOST=' . $inheritedDbHost);
}

// A Docker or PaaS install configured from environment values.
$newInstall();
$configs->getValue(null)['sInstallSource']->setValue('docker');
putenv('CHURCHCRM_DB_HOST=db');
TelemetryService::captureSchemaInstalled(false);
putenv('CHURCHCRM_DB_HOST');
Assert::same(['setup_completed'], $events());
Assert::same('env', $GLOBALS['milestonePayloads'][0]['properties']['setup_method']);

// The wizard stays wizard even when the container also carries database environment values.
$newInstall();
putenv('CHURCHCRM_DB_HOST=db');
TelemetryService::captureSchemaInstalled(true);
putenv('CHURCHCRM_DB_HOST');
Assert::same(['setup_completed'], $events());
Assert::same('wizard', $GLOBALS['milestonePayloads'][0]['properties']['setup_method']);

// An install older than this event reports only the start fresh.
$newInstall();
TelemetryService::markStartFreshPending();
TelemetryService::captureSchemaInstalled(true);
Assert::same(['start_fresh_completed'], $events());

// Restore into a fresh install sends restore_completed (not start_fresh_completed), once per install.
$newInstall();
TelemetryService::captureRestoreCompleted(true);
TelemetryService::captureRestoreCompleted(true);
Assert::same(['restore_completed'], $events());
Assert::true($GLOBALS['milestonePayloads'][0]['properties']['into_fresh_install']);
Assert::same('wizard', $GLOBALS['milestonePayloads'][0]['properties']['install_source']);
Assert::true(isset($GLOBALS['milestonePayloads'][0]['properties']['crm_version']));
Assert::notContains('Private Church Name', json_encode($GLOBALS['milestonePayloads'], JSON_THROW_ON_ERROR));

// Restore into an existing install sends restore_completed with into_fresh_install = false, once per install.
$newInstall();
TelemetryService::captureRestoreCompleted(false);
TelemetryService::captureRestoreCompleted(false);
Assert::same(['restore_completed'], $events());
Assert::false($GLOBALS['milestonePayloads'][0]['properties']['into_fresh_install']);

// RestoreJob::execute() records restore_completed and never conflates a restore with start_fresh_completed.
$restoreJobSource = (string) file_get_contents(APP_ROOT . '/ChurchCRM/Backup/RestoreJob.php');
Assert::true(str_contains($restoreJobSource, 'TelemetryService::captureRestoreCompleted($intoFreshInstall)'));
Assert::false(str_contains($restoreJobSource, 'captureStartFreshCompleted'));

// Test systems send nothing and record nothing.
$newInstall('test');
TelemetryService::captureSchemaInstalled(true);
TelemetryService::markStartFreshPending();
TelemetryService::captureStartFreshCompleted();
TelemetryService::captureRestoreCompleted(true);
TelemetryService::captureRestoreCompleted(false);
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
    Assert::same(['setup_completed', 'data_choice', 'import_completed'], $events());
    Assert::same($choice, $GLOBALS['milestonePayloads'][1]['properties']['choice']);
    Assert::same('roster', $GLOBALS['milestonePayloads'][2]['properties']['import_type']);
}

// Unknown values are never sent.
$newInstall();
TelemetryService::captureSchemaInstalled(false);
TelemetryService::captureDataChoice('Grace Church members.csv');
TelemetryService::captureImportCompleted('Grace Church members.csv');
Assert::same(['setup_completed'], $events());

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
// Retrying the same failure on the same day is one failed install; another reason is a new event.
TelemetryService::captureInstallFailure('schema_import_failed');
TelemetryService::captureInstallFailure('schema_import_failed');
Assert::same(['setup_started', 'install_failed'], $events());
TelemetryService::captureInstallFailure('config_not_writable');
Assert::same(['setup_started', 'install_failed', 'install_failed'], $events());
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

// Failed sends leave milestones, upgrade-failure keys, and daily markers unclaimed so a later request retries.
$stateDir = new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory');
$stateDir->setValue(null, sys_get_temp_dir() . '/crm-telemetry-ack-' . bin2hex(random_bytes(6)));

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
TelemetryService::captureRestoreCompleted(true);
TelemetryService::captureUpgradeFailure('7.9.2', 'sql_error');
TelemetryService::captureRequirementsFailure(['cURL']);

Assert::false(str_contains((string) @file_get_contents($path->getValue()), "// setup_completed\n"));
Assert::false(str_contains((string) @file_get_contents($path->getValue()), "// restore_completed\n"));
Assert::same('', SystemConfig::getValue('sTelemetryUpgradeFailureKey'));

// Once PostHog acknowledges with HTTP 200, each event delivers and claims its marker once.
$GLOBALS['milestoneCurlResponse'] = 'Ok';
$GLOBALS['milestoneCurlStatus'] = 200;
$GLOBALS['milestonePayloads'] = [];

TelemetryService::captureSchemaInstalled(true);
TelemetryService::captureSchemaInstalled(true);
TelemetryService::captureRestoreCompleted(true);
TelemetryService::captureRestoreCompleted(false);
TelemetryService::captureUpgradeFailure('7.9.2', 'sql_error');
TelemetryService::captureUpgradeFailure('7.9.2', 'sql_error');
TelemetryService::captureRequirementsFailure(['cURL']);
TelemetryService::captureRequirementsFailure(['cURL']);

Assert::same(['setup_completed', 'restore_completed', 'upgrade_failed', 'requirements_failed'], $events());
Assert::true($GLOBALS['milestonePayloads'][1]['properties']['into_fresh_install']);
Assert::true(str_contains((string) @file_get_contents($path->getValue()), "// setup_completed\n"));
Assert::true(str_contains((string) @file_get_contents($path->getValue()), "// restore_completed\n"));
Assert::notSame('', SystemConfig::getValue('sTelemetryUpgradeFailureKey'));
