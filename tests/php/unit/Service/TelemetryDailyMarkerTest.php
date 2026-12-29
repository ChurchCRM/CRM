<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\SystemIdentity;
use ChurchCRM\Utils\VersionUtils;
use Monolog\Level;
use Monolog\LogRecord;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

function curl_init(string $url): object { return new \stdClass(); }
function curl_setopt_array(object $handle, array $options): bool
{
    $payload = json_decode($options[CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR);
    $GLOBALS['sentIds'][] = $payload['distinct_id'];
    $GLOBALS['sentUuid'] = $payload['uuid'];
    return true;
}
function curl_exec(object $handle): string { return 'body'; }
function curl_getinfo(object $handle, int $option): int { return $GLOBALS['status']; }

putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
putenv('PHP_TEST_DISPOSABLE_DB');
putenv('CI');
putenv('CONTINUOUS_INTEGRATION');
$set = static fn (string $property, mixed $value) => (new \ReflectionProperty(TelemetryService::class, $property))->setValue(null, $value);
$set('gitCheckoutOverride', false);
SystemURLs::init('', [], APP_ROOT);
$value = static fn (string $value): object => new class($value) {
    public function __construct(private string $value) {}
    public function getValue(): string { return $this->value; }
};
(new \ReflectionProperty(SystemConfig::class, 'configs'))->setValue(null, [
    'sLanguage' => $value('en_US'),
    'sTelemetryLevel' => $value('default'),
    'sSystemID' => $value('install-a'),
]);
$temp = sys_get_temp_dir() . '/crm-markers-' . bin2hex(random_bytes(6));
mkdir($temp);
(new \ReflectionProperty(SystemIdentity::class, 'path'))->setValue(null, $temp . '/SystemID.php');
$adopt = static function (string $id) use ($temp): void {
    SystemIdentity::ensure($id);
    SystemIdentity::adopt($id);
    Assert::same($id, SystemIdentity::read());
};
$adopt('install-a');

$events = [
    'heartbeat' => static fn () => TelemetryService::captureHeartbeat(),
    'upgrade_started' => static fn () => TelemetryService::captureUpgradeStarted('7.9.2', '7.9.3'),
    'upgrade_completed' => static fn () => TelemetryService::captureUpgradeCompleted('7.9.2', '7.9.3'),
    'setup_started' => static fn () => TelemetryService::captureSetupStarted('en_US'),
    'import_completed' => static fn () => TelemetryService::captureImportCompleted('people'),
    'install_failed' => static fn () => TelemetryService::captureInstallFailure('schema_import_failed'),
    'upgrade_failed' => static fn () => TelemetryService::captureUpgradeFailure('7.9.3', 'script_interrupted'),
    'requirements_failed' => static fn () => TelemetryService::captureRequirementsFailure(['cURL']),
    'version_mismatch' => static fn () => TelemetryService::captureVersionMismatch('7.8.0'),
    'log_error' => static fn () => TelemetryService::captureLogEvent(new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Same failure', [])),
    'fatal_error' => static fn () => TelemetryService::captureFatalError(['type' => E_ERROR, 'message' => 'Same fatal', 'file' => __FILE__, 'line' => 1]),
];
$sent = static function (callable $capture, int $status = 200): array {
    $GLOBALS['sentIds'] = [];
    $GLOBALS['status'] = $status;
    $capture();

    return $GLOBALS['sentIds'];
};

// A path below a file can never become a folder, whoever runs the test.
$unusable = $temp . '/SystemID.php/markers';
$fallback = $temp . '/fallback';
$set('logDedupeDirectory', $unusable);
$set('fallbackMarkerDirectory', $fallback);
mkdir($fallback);
touch($fallback . '/old', time() - 3 * 86400);
foreach ($events as $name => $capture) {
    Assert::same(['install-a'], $sent($capture, 500), "$name is attempted");
    Assert::same([], $sent($capture), "$name does not repeat on the next request");
    foreach (glob($fallback . '/*') as $marker) {
        touch($marker, time() - 3601);
    }
    Assert::same(['install-a'], $sent($capture), "$name is tried again an hour after a failed send");
    foreach (glob($fallback . '/*') as $marker) {
        touch($marker, time() - 3601);
    }
    Assert::same([], $sent($capture), "$name is done for the day once it was sent");
}
Assert::false(is_file($fallback . '/old'));
Assert::count(count($events), glob($fallback . '/*'));

// Markers written before the temp folder became read-only still count.
chmod($fallback, 0500);
$set('logDedupeDirectory', $fallback);
$set('fallbackMarkerDirectory', $temp . '/second');
foreach ($events as $capture) {
    Assert::same([], $sent($capture));
}
chmod($fallback, 0700);

// With nowhere to put a marker, nothing is sent.
$set('logDedupeDirectory', $unusable);
$set('fallbackMarkerDirectory', $unusable);
foreach ($events as $name => $capture) {
    Assert::same([], $sent($capture), $name);
}

// Two installs sharing one temp folder each send their own.
$set('logDedupeDirectory', $temp . '/shared');
foreach ($events as $name => $capture) {
    foreach (['install-a', 'install-b'] as $id) {
        $adopt($id);
        Assert::same([$id], $sent($capture), $name);
        Assert::same([], $sent($capture), $name);
    }
}

// A second container of one install, or a server that lost its temp folder, repeats the same uuid, so PostHog keeps one.
$uuids = [];
foreach (['container-1', 'container-2'] as $container) {
    $set('logDedupeDirectory', $temp . '/' . $container);
    foreach ($events as $name => $capture) {
        Assert::same(['install-b'], $sent($capture), $name);
        $uuids[$container][$name] = $GLOBALS['sentUuid'];
    }
}
Assert::same($uuids['container-1'], $uuids['container-2']);
Assert::count(count($events), array_unique($uuids['container-1']));
$adopt('install-a');
$sent($events['heartbeat']);
Assert::notSame($uuids['container-1']['heartbeat'], $GLOBALS['sentUuid'], 'another install has its own uuid');
$adopt('install-b');

// A new release reports an error the old one already reported today.
$log = $events['log_error'];
Assert::same([], $sent($log));
$release = $temp . '/release';
mkdir($release);
file_put_contents($release . '/composer.json', json_encode(['version' => '99.0.0'], JSON_THROW_ON_ERROR));
SystemURLs::init('', [], $release);
VersionUtils::resetCache();
Assert::same('99.0.0', VersionUtils::getInstalledVersion());
Assert::same(['install-b'], $sent($log));
Assert::same([], $sent($log));
