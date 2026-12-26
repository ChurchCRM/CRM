<?php

declare(strict_types=1);

namespace ChurchCRM\Utils;

use ChurchCRM\dto\ChurchCRMRelease;
use ChurchCRM\dto\SystemURLs;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

// The release download reads the asset URL as a local file.
function curl_init(string $url): object
{
    return (object) ['url' => $url];
}
function curl_setopt_array(object $handle, array $options): bool
{
    $handle->file = $options[CURLOPT_FILE];
    return true;
}
function curl_exec(object $handle): bool
{
    return fwrite($handle->file, file_get_contents($handle->url)) !== false;
}
function curl_getinfo(object $handle, int $option): int
{
    return 200;
}

$root = sys_get_temp_dir() . '/crm-upgrade-verify-' . bin2hex(random_bytes(6));
mkdir($root . '/logs', 0700, true);
SystemURLs::init('', [], $root);
$installed = VersionUtils::getInstalledVersion();
[$major] = explode('.', $installed);
$next = ((int) $major + 1) . '.0.0';

$package = $root . '/ChurchCRM-' . $next . '.zip';
$zip = new \ZipArchive();
$zip->open($package, \ZipArchive::CREATE);
$zip->addFromString('churchcrm/upgraded.txt', $next);
$zip->close();
$publishedSha256 = hash_file('sha256', $package);

$release = static fn (string $version, ?string $digest): ChurchCRMRelease => new ChurchCRMRelease([
    'name' => $version,
    'tag_name' => $version,
    'assets' => [[
        'name' => 'ChurchCRM-' . $version . '.zip',
        'browser_download_url' => $package,
        'digest' => $digest,
    ]],
]);
$downloads = static fn (): array => glob(sys_get_temp_dir() . '/churchcrm-release-*') ?: [];

try {
    Assert::same($publishedSha256, $release($next, 'sha256:' . strtoupper($publishedSha256))->getPublishedSha256());
    Assert::null($release($next, null)->getPublishedSha256());
    Assert::null($release($next, 'sha1:' . sha1('x'))->getPublishedSha256());

    // The apply step trusts only what this session recorded at download.
    $_SESSION = [];
    $stray = $root . '/stray.zip';
    copy($package, $stray);
    Assert::exception(
        static fn () => ChurchCRMReleaseManager::doUpgrade($stray, $next),
        \RuntimeException::class,
        'No verified download is recorded for this archive in this session'
    );
    $_SESSION['upgrade_target_version'] = [$stray => $next];
    Assert::exception(
        static fn () => ChurchCRMReleaseManager::doUpgrade($stray, $next),
        \RuntimeException::class,
        'No verified download is recorded for this archive in this session'
    );
    Assert::true(is_file($stray));

    $_SESSION = [];
    $before = $downloads();
    Assert::exception(
        static fn (): array => ChurchCRMReleaseManager::downloadRelease($release($next, 'sha256:' . hash('sha256', 'another archive'))),
        \RuntimeException::class,
        'The downloaded release does not match its published checksum. Please try again.'
    );
    Assert::same($before, $downloads());
    Assert::exception(
        static fn (): array => ChurchCRMReleaseManager::downloadRelease($release($next, null)),
        \RuntimeException::class,
        'This release has no published checksum, so it cannot be verified. Download it from GitHub and upgrade manually.'
    );
    Assert::exception(
        static fn (): array => ChurchCRMReleaseManager::downloadRelease($release('1.0.0', 'sha256:' . $publishedSha256)),
        \RuntimeException::class,
        'This release is older than the installed version. Downgrades are not supported.'
    );
    Assert::same([], $_SESSION);

    $download = ChurchCRMReleaseManager::downloadRelease($release($next, 'sha256:' . $publishedSha256));
    $archive = $download['fullPath'];
    Assert::same($next, $download['version']);
    Assert::same($publishedSha256, $download['sha256']);

    Assert::exception(
        static fn () => ChurchCRMReleaseManager::doUpgrade($archive, '1.0.0'),
        \RuntimeException::class,
        'The archive was downloaded for version ' . $next . ', not 1.0.0'
    );
    $_SESSION['upgrade_target_version'][$archive] = '1.0.0';
    Assert::exception(
        static fn () => ChurchCRMReleaseManager::doUpgrade($archive, '1.0.0'),
        \RuntimeException::class,
        'This release is older than the installed version. Downgrades are not supported.'
    );
    $_SESSION['upgrade_target_version'][$archive] = $next;

    ChurchCRMReleaseManager::doUpgrade($archive, $next);
    Assert::same($next, file_get_contents($root . '/upgraded.txt'));
    Assert::false(file_exists($archive));
    Assert::same([], $_SESSION['upgrade_expected_sha256']);
    Assert::same([], $_SESSION['upgrade_target_version']);
    Assert::true($_SESSION['dbUpgradePending']);
} finally {
    if (isset($archive) && is_file($archive)) {
        unlink($archive);
    }
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($root);
}
