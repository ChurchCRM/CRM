<?php

declare(strict_types=1);

use ChurchCRM\Utils\ChurchCRMReleaseManager;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$directory = sys_get_temp_dir() . '/release-download-test-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$cleanup = new ReflectionMethod(ChurchCRMReleaseManager::class, 'cleanUpReleaseDownloads');
$stale = $directory . '/churchcrm-release-stale';
$fresh = $directory . '/churchcrm-release-fresh';
$downloading = $directory . '/churchcrm-release-downloading';
$applying = $directory . '/churchcrm-release-applying';
$unrelated = $directory . '/other.zip';
$link = $directory . '/churchcrm-release-link';

foreach ([$stale, $fresh, $downloading, $applying, $unrelated] as $path) {
    file_put_contents($path, 'archive');
    if ($path !== $fresh) {
        touch($path, time() - 2 * 86400);
    }
}
symlink($unrelated, $link);
$downloadLock = fopen($downloading, 'r+b');
$applyLock = fopen($applying, 'rb');
flock($downloadLock, LOCK_EX);
flock($applyLock, LOCK_SH);
$_SESSION['upgrade_expected_sha256'] = [$stale => 'stale-hash', $fresh => 'fresh-hash'];

try {
    $cleanup->invoke(null, $directory);
    Assert::false(file_exists($stale));
    Assert::same([$fresh => 'fresh-hash'], $_SESSION['upgrade_expected_sha256']);
    foreach ([$fresh, $downloading, $applying, $unrelated] as $path) {
        Assert::true(file_exists($path));
    }
    Assert::true(is_link($link));

    flock($downloadLock, LOCK_UN);
    flock($applyLock, LOCK_UN);
    $cleanup->invoke(null, $directory);
    Assert::false(file_exists($downloading));
    Assert::false(file_exists($applying));
} finally {
    fclose($downloadLock);
    fclose($applyLock);
    foreach (glob($directory . '/*') as $path) {
        unlink($path);
    }
    rmdir($directory);
}
