<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Remote\CentralServices;
use ChurchCRM\Utils\ChurchCRMReleaseManager;
use ChurchCRM\Utils\InstallCache;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$root = sys_get_temp_dir() . '/release-summary-' . bin2hex(random_bytes(8));
mkdir($root);
SystemURLs::init('', [], $root);
$feed = "$root/release-summary.json";
$fetch = new ReflectionMethod(ChurchCRMReleaseManager::class, 'fetchReleaseSummary');
$release = static fn (string $version, bool $security, array $headlines): array => [
    'version' => $version,
    'date' => '2026-12-13',
    'security' => $security,
    'headlines' => $headlines,
];
$installed = $release('7.8.2', true, ['Installed headline', 'Another installed headline']);
$older = $release('7.8.3', true, ['Safer staff sign-in', 'Clearer check-in']);
$newer = $release('7.8.10', false, ['Giving statements are easier to run', 'Faster family search']);

try {
    Assert::same([], $fetch->invoke(null, $feed));
    Assert::null(ChurchCRMReleaseManager::getCachedReleaseSummary('7.8.2'));

    file_put_contents($feed, '{"releases":');
    Assert::same([], $fetch->invoke(null, $feed));

    file_put_contents($feed, json_encode(['releases' => [$installed, $newer, $older]]));
    $releases = $fetch->invoke(null, $feed);
    InstallCache::put('release-summary', $releases, 0, CentralServices::RELEASE_SUMMARY_URL);

    Assert::same([
        'releasesBehind' => 2,
        'security' => true,
        'releases' => [$newer, $older],
    ], ChurchCRMReleaseManager::getCachedReleaseSummary('7.8.2'));
    Assert::same([
        'releasesBehind' => 1,
        'security' => false,
        'releases' => [$newer],
    ], ChurchCRMReleaseManager::getCachedReleaseSummary('7.8.3'));
    Assert::null(ChurchCRMReleaseManager::getCachedReleaseSummary('7.8.10'));
    Assert::same('2026-12-13', ChurchCRMReleaseManager::getCachedReleaseDate('7.8.2'));
    Assert::null(ChurchCRMReleaseManager::getCachedReleaseDate('7.8.1'));
} finally {
    InstallCache::forget('release-summary');
    unlink($feed);
    if (is_dir("$root/Include/cache")) {
        rmdir("$root/Include/cache");
        rmdir("$root/Include");
    }
    rmdir($root);
}
