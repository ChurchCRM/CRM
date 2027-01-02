<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\SystemIdentity;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

// Records each PostHog request instead of sending it.
function curl_init(string $url): object { return new \stdClass(); }
function curl_setopt_array(object $handle, array $options): bool
{
    $GLOBALS['sentPayloads'][] = json_decode($options[CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR);

    return true;
}
function curl_exec(object $handle): string { return 'body'; }
function curl_getinfo(object $handle, int $option): int { return 200; }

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
$temp = sys_get_temp_dir() . '/crm-notfound-' . bin2hex(random_bytes(6));
mkdir($temp);
(new \ReflectionProperty(SystemIdentity::class, 'path'))->setValue(null, $temp . '/SystemID.php');
SystemIdentity::ensure('install-a');
SystemIdentity::adopt('install-a');
$set('logDedupeDirectory', $temp . '/markers');
$set('fallbackMarkerDirectory', $temp . '/fallback');
$_SERVER['HTTP_HOST'] = 'church.example.org';

$GLOBALS['sendsToday'] = 0;
$notFound = static function (string $path, string $referer = ''): array {
    $GLOBALS['sentPayloads'] = [];
    TelemetryService::captureNotFound($path, $referer);
    $GLOBALS['sendsToday'] += count($GLOBALS['sentPayloads']);

    return $GLOBALS['sentPayloads'];
};

// A sent event names the page, cleaned, and carries no query value, host or referrer.
$first = $notFound('/old-page?email=maria@example.com&id=9', 'https://evil.example.net/phish');
Assert::count(1, $first);
Assert::same('page_not_found', $first[0]['event']);
Assert::same('/{other}', $first[0]['properties']['path']);
Assert::false($first[0]['properties']['from_same_install']);
$serialized = json_encode($first, JSON_THROW_ON_ERROR);
Assert::notContains('maria', $serialized);
Assert::notContains('example.net', $serialized);
Assert::notContains('id=9', $serialized);

// Names of people and phone numbers in a path never reach telemetry: only the app's own route folders are kept.
Assert::same('/people/{other}/{other}', TelemetryService::cleanNotFoundPath('/people/smith/555-123-4567'));
Assert::same('/people/{id}', TelemetryService::cleanNotFoundPath('/people/12'));

// The same cleaned path with the same referrer flag is not sent again on the same day.
Assert::count(0, $notFound('/old-page?other=1', 'https://elsewhere.example.com/'));

// A referrer from this install's host is a different key: sent once, flagged.
$same = $notFound('/old-page', 'https://church.example.org/people/view/1');
Assert::count(1, $same);
Assert::true($same[0]['properties']['from_same_install']);

// The daily cap: 50 events per install and day, however many distinct paths are requested.
// Paths are only distinct when their folders are known ones, so pair them up: 100 distinct cleaned paths.
$folders = ['account', 'admin', 'api', 'cli', 'errors', 'event', 'external', 'finance', 'fundraiser', 'groups'];
foreach ($folders as $first) {
    foreach ($folders as $second) {
        $notFound('/' . $first . '/' . $second);
    }
}
Assert::same(50, $GLOBALS['sendsToday']);
Assert::count(0, $notFound('/kiosk/setup'));
