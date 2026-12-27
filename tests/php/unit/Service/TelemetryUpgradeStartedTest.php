<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\ChurchCRMReleaseManager;
use ChurchCRM\Utils\VersionUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

function curl_init(string $url): object { return new \stdClass(); }
function curl_setopt_array(object $handle, array $options): bool
{
    $GLOBALS['startedPayloads'][] = json_decode($options[CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR);
    return true;
}
function curl_exec(object $handle): string { return 'Ok'; }
function curl_getinfo(object $handle, int $option): int { return 200; }

putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
putenv('PHP_TEST_DISPOSABLE_DB');
(new \ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
SystemURLs::init('', [], APP_ROOT);
$value = static fn (string $value): object => new class($value) {
    public function __construct(private string $value) {}
    public function getValue(): string { return $this->value; }
};
$configs = new \ReflectionProperty(SystemConfig::class, 'configs');
$seed = static function (string $profile) use ($configs, $value): void {
    $configs->setValue(null, [
        'sLanguage' => $value('en_US'),
        'sTelemetryLevel' => $value('default'),
        'sSystemID' => $value('install-id'),
        'sInstallDataProfile' => $value($profile),
    ]);
    $GLOBALS['startedPayloads'] = [];
};
$installed = VersionUtils::getInstalledVersion();

$seed('production');
TelemetryService::captureUpgradeStarted('99.0.0');
Assert::same(['upgrade_started'], array_column($GLOBALS['startedPayloads'], 'event'));
$properties = $GLOBALS['startedPayloads'][0]['properties'];
Assert::same($installed, $properties['from_version']);
Assert::same('99.0.0', $properties['to_version']);
Assert::same(
    ['from_version', 'to_version', '$process_person_profile'],
    array_values(array_diff(array_keys($properties), array_keys(TelemetryService::baseProperties())))
);

$seed('production');
TelemetryService::captureUpgradeStarted($installed);
Assert::same([], $GLOBALS['startedPayloads']);

$seed('test');
TelemetryService::captureUpgradeStarted('99.0.0');
Assert::same([], $GLOBALS['startedPayloads']);

// A verified archive reports the start once. A tampered archive stops the run before telemetry.
$root = sys_get_temp_dir() . '/crm-upgrade-started-' . bin2hex(random_bytes(6));
mkdir($root . '/logs', 0700, true);
$archive = $root . '/release.zip';
file_put_contents($archive, 'not a release');
SystemURLs::init('', [], $root);
$seed('production');
$_SESSION['upgrade_target_version'] = [$archive => '99.0.0'];
$_SESSION['upgrade_expected_sha256'] = [$archive => hash('sha256', 'a different archive')];
Assert::exception(
    static fn () => ChurchCRMReleaseManager::doUpgrade($archive, '99.0.0'),
    \Exception::class,
    'hash validation failure'
);
Assert::notContains('upgrade_started', array_column($GLOBALS['startedPayloads'], 'event'));

$_SESSION['upgrade_expected_sha256'] = [$archive => hash_file('sha256', $archive)];
Assert::exception(
    static fn () => ChurchCRMReleaseManager::doUpgrade($archive, '99.0.0'),
    \Exception::class,
    'Failed to open upgrade archive. The downloaded file may be corrupted.'
);
$started = array_values(array_filter($GLOBALS['startedPayloads'], static fn (array $payload): bool => $payload['event'] === 'upgrade_started'));
Assert::count(1, $started);
Assert::same('99.0.0', $started[0]['properties']['to_version']);

// Bootstrap early-stop pending upgrade_started emits once and dedupes via session/config.
$seed('production');
$_SESSION['telemetryUpgradeStartedVersion'] = '';
$pendingCalls = [];
$sendPending = static function (string $event, array $properties) use (&$pendingCalls): bool {
    $pendingCalls[] = ['event' => $event, 'properties' => $properties];
    return true;
};
Assert::true(TelemetryService::capturePendingUpgradeStarted($installed, '99.0.0', $sendPending));
Assert::count(1, $pendingCalls);
Assert::same('upgrade_started', $pendingCalls[0]['event']);
Assert::same($installed, $pendingCalls[0]['properties']['from_version']);
Assert::same('99.0.0', $pendingCalls[0]['properties']['to_version']);

// Second call in the same session or same version is deduped.
$_SESSION['telemetryUpgradeStartedVersion'] = '99.0.0';
Assert::false(TelemetryService::capturePendingUpgradeStarted($installed, '99.0.0', $sendPending));
Assert::count(1, $pendingCalls);
Assert::false(TelemetryService::capturePendingUpgradeStarted('99.0.0', '99.0.0', $sendPending));

// Production path without an injected sender uses getLevel() + sendNow() (cURL stubs).
$seed('production');
$_SESSION['telemetryUpgradeStartedVersion'] = '';
Assert::true(TelemetryService::capturePendingUpgradeStarted($installed, '99.0.0'));
Assert::same(['upgrade_started'], array_column($GLOBALS['startedPayloads'], 'event'));
